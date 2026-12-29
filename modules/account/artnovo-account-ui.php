<?php

namespace Artnovo\AccountUI;

defined( 'ABSPATH' ) || exit;

require_once dirname( __DIR__ ) . '/auth/account-auth.php';
require_once dirname( __DIR__ ) . '/auth/standalone-login.php';
require_once __DIR__ . '/account-views.php';
require_once dirname( __DIR__ ) . '/order-received/received.php';

function account_view(): string {
	$endpoint = WC()->query->get_current_endpoint();
	if ( ! in_array( $endpoint, [ '', 'dashboard', 'vpn-subscriptions' ], true ) ) {
		return match ( $endpoint ) {
			'view-order' => 'orders', 'edit-account' => 'profile', default => $endpoint,
		};
	}
	$view = $_GET['artnovo_view'] ?? '';
	return is_string( $view ) && in_array( $view, [ 'help', 'support', 'profile' ], true ) ? $view : 'subscriptions';
}

function account_url( string $view = 'subscriptions' ): string {
	return 'subscriptions' === $view ? ( \Artnovo\Core\bridge_available() ? wc_get_account_endpoint_url( 'vpn-subscriptions' ) : wc_get_page_permalink( 'myaccount' ) )
		: add_query_arg( 'artnovo_view', $view, wc_get_page_permalink( 'myaccount' ) );
}

function custom_account_page(): bool {
	if ( standalone_login_page() || native_recovery_page() ) {
		return true;
	}
	if ( ! function_exists( 'is_account_page' ) || ! is_account_page() ) {
		return false;
	}
	$endpoint = WC()->query->get_current_endpoint();
	// Core supplies the frame; registered endpoints keep their native content/handlers.
	if ( ! in_array( $endpoint, [ '', 'dashboard', 'vpn-subscriptions' ], true ) ) {
		return is_user_logged_in() && \Artnovo\Core\bridge_available()
			&& isset( WC()->query->get_query_vars()[ $endpoint ] )
			&& ! in_array( $endpoint, [ 'customer-logout', 'lost-password', 'edit-address' ], true );
	}
	return ! is_user_logged_in() || \Artnovo\Core\bridge_available()
		|| ( '' === $endpoint && isset( $_GET['artnovo_view'] ) && 'subscriptions' !== account_view() );
}

function guest_topup_return(): bool {
	if ( ! is_callable( [ \ArtNovo\PayBridge\Topup::class, 'is_rest' ] ) ) {
		return false;
	}
	$id = get_query_var( is_wc_endpoint_url( 'order-pay' ) ? 'order-pay' : 'order-received' );
	$order = find_received_keyed_order( $id, $_GET['key'] ?? null );
	return $order && $order->get_customer_id() > 0 && \ArtNovo\PayBridge\Topup::is_rest( $order )
		&& \Artnovo\WalletUI\uses_pay_bridge( $order );
}

add_action( 'template_redirect', static function (): void {
	global $wp;
	if ( function_exists( 'is_checkout' ) && is_checkout() && ! is_user_logged_in()
		&& ( is_wc_endpoint_url( 'order-pay' ) || is_wc_endpoint_url( 'order-received' ) )
		&& ( \Artnovo\Core\bridge_available() || guest_topup_return() ) ) {
		nocache_headers();
		$request = is_string( $_SERVER['REQUEST_URI'] ?? null ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		$return = account_auth_destination( home_url( $request ) );
		wp_safe_redirect( add_query_arg( 'artnovo_redirect', rawurlencode( $return ), wc_get_page_permalink( 'myaccount' ) ) );
		exit;
	}
	if ( ! function_exists( 'is_account_page' ) || ! is_account_page() ) {
		return;
	}
	if ( ! is_user_logged_in() && ( is_wc_endpoint_url( 'view-order' )
		|| ( is_wc_endpoint_url( 'woo-wallet' ) && isset( $_GET['artnovo_topup'] ) ) ) ) {
		$request = is_string( $_SERVER['REQUEST_URI'] ?? null ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		$return = account_auth_destination( home_url( $request ) );
		wp_safe_redirect( add_query_arg( 'artnovo_redirect', rawurlencode( $return ), wc_get_page_permalink( 'myaccount' ) ) );
		exit;
	}
	nocache_headers();
	header( 'Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0' );
	if ( custom_account_page() && class_exists( '\Pinova\Pinova' ) ) {
		remove_action( 'template_redirect', [ \Pinova\Pinova::instance(), 'handle_urls' ] );
	}
	if ( is_wc_endpoint_url( 'customer-logout' ) ) {
		return;
	}
	$endpoint = WC()->query->get_current_endpoint();
	if ( is_user_logged_in() && ! is_wc_endpoint_url() && '1' === ( $_GET['artnovo_resume'] ?? null )
		&& '' !== ( $return = account_wizard_return() ) ) {
		wp_safe_redirect( $return );
		exit;
	}
	if ( \Artnovo\Core\bridge_available() && is_user_logged_in() && ! isset( $_POST['artnovo_account_action'] ) && 'subscriptions' === account_view()
		&& in_array( $endpoint, [ '', 'dashboard' ], true ) ) {
		wp_safe_redirect( account_url() );
		exit;
	}
}, 4 );

add_filter( 'template_include', static function ( string $template ): string {
	return custom_account_page() ? __DIR__ . '/account-page.php' : $template;
}, 99 );

add_filter( 'body_class', static function ( array $classes ): array {
	if ( custom_account_page() || received_page() ) {
		$classes[] = 'artnovo-account-page';
	}
	return $classes;
} );

add_filter( 'wp_robots', static function ( array $robots ): array {
	if ( function_exists( 'is_account_page' ) && ( is_account_page() || received_page() ) ) {
		$robots['noindex'] = true;
		$robots['nofollow'] = true;
	}
	return $robots;
} );

add_action( 'wp_enqueue_scripts', static function (): void {
	$account = custom_account_page();
	if ( ! $account && ! received_page() ) {
		return;
	}
	wp_enqueue_style( 'artnovo-account-ui', plugins_url( 'artnovo-account.css', __FILE__ ), [], (string) filemtime( __DIR__ . '/artnovo-account.css' ) );
	$signed_in_account = $account && is_user_logged_in() && is_account_page();
	$layout = $signed_in_account ? account_endpoint_layout( (string) WC()->query->get_current_endpoint() ) : null;
	if ( $layout && is_readable( __DIR__ . '/' . $layout['file'] . '.css' ) ) {
		$file = $layout['file'];
		wp_enqueue_style( 'artnovo-' . $file, plugins_url( $file . '.css', __FILE__ ), [ 'artnovo-account-ui' ], (string) filemtime( __DIR__ . '/' . $file . '.css' ) );
		if ( 'account-profile' === $file ) {
			wp_enqueue_script( 'artnovo-account-profile', plugins_url( 'account-profile.js', __FILE__ ), [], (string) filemtime( __DIR__ . '/account-profile.js' ), true );
		}
	}
	if ( $signed_in_account ) {
		wp_enqueue_style( 'artnovo-account-shell', plugins_url( 'account-shell.css', __FILE__ ), [ 'artnovo-account-ui' ], (string) filemtime( __DIR__ . '/account-shell.css' ) );
		wp_enqueue_style( 'artnovo-account-sections', plugins_url( 'account-sections.css', __FILE__ ), [ 'artnovo-account-shell' ], (string) filemtime( __DIR__ . '/account-sections.css' ) );
		wp_enqueue_script( 'artnovo-account-shell', plugins_url( 'account-shell.js', __FILE__ ), [], (string) filemtime( __DIR__ . '/account-shell.js' ), true );
		if ( 'subscriptions' === account_view() ) {
			wp_enqueue_style( 'artnovo-account-subscriptions', plugins_url( 'account-subscriptions.css', __FILE__ ), [ 'artnovo-account-shell' ], (string) filemtime( __DIR__ . '/account-subscriptions.css' ) );
		}
	}
	$dependencies = [ 'jquery' ];
	if ( \Artnovo\Core\bridge_available() && wp_script_is( 'wpvpn-subscriptions', 'enqueued' ) ) {
		$dependencies[] = 'wpvpn-subscriptions';
	}
	if ( received_page() ) {
		wp_enqueue_style( 'artnovo-received-ui', plugins_url( 'modules/order-received/received.css', \Artnovo\Core\FILE ), [ 'artnovo-account-ui' ], (string) filemtime( dirname( __DIR__ ) . '/order-received/received.css' ) );
		wp_enqueue_script( 'artnovo-received-ui', plugins_url( 'modules/order-received/received.js', \Artnovo\Core\FILE ), [], (string) filemtime( dirname( __DIR__ ) . '/order-received/received.js' ), true );
		$copy = WP_PLUGIN_DIR . '/wp-vpn-bridge/assets/subscriptions.js';
		if ( file_exists( $copy ) ) {
			wp_enqueue_script( 'wpvpn-subscriptions', plugins_url( 'wp-vpn-bridge/assets/subscriptions.js' ), [ 'artnovo-received-ui' ], (string) hash_file( 'sha256', $copy ), true );
			$dependencies[] = 'wpvpn-subscriptions';
		}
	}
	$connection_tools = \Artnovo\Core\bridge_available() && ( received_page() || ( $signed_in_account && 'subscriptions' === account_view() ) );
	if ( $connection_tools && is_user_logged_in() && file_exists( __DIR__ . '/jquery.qrcode.min.js' ) ) {
		wp_enqueue_script( 'artnovo-account-qr', plugins_url( 'jquery.qrcode.min.js', __FILE__ ), [ 'jquery' ], (string) filemtime( __DIR__ . '/jquery.qrcode.min.js' ), true );
		$dependencies[] = 'artnovo-account-qr';
	}
	wp_enqueue_script( 'artnovo-account-ui', plugins_url( 'artnovo-account.js', __FILE__ ), $dependencies, (string) filemtime( __DIR__ . '/artnovo-account.js' ), true );
} );

/** Localize only the known human fields in native cards, never private connection data. */
function localize_subscription_display( string $html, bool $native_orders = false ): string {
	$tags = new \WP_HTML_Tag_Processor( $html );
	$parents = [];
	$void = [ 'AREA', 'BASE', 'BR', 'COL', 'EMBED', 'HR', 'IMG', 'INPUT', 'LINK', 'META', 'PARAM', 'SOURCE', 'TRACK', 'WBR' ];
	while ( $tags->next_token() ) {
		$tag = $tags->get_tag();
		if ( $tag ) {
			if ( $tags->is_tag_closer() ) {
				while ( $parents ) {
					$closed = array_pop( $parents );
					if ( $closed['tag'] === $tag ) { break; }
				}
			} elseif ( ! in_array( $tag, $void, true ) ) {
				$parent = end( $parents );
				$protected = ! empty( $parent['protected'] ) || in_array( $tag, [ 'SCRIPT', 'STYLE', 'TEXTAREA', 'CODE', 'PRE', 'KBD', 'SAMP', 'SVG' ], true );
				$order_field = $native_orders && (
					( in_array( $tag, [ 'TD', 'TH' ], true ) && ( $tags->has_class( 'woocommerce-orders-table__cell-order-number' )
						|| $tags->has_class( 'woocommerce-orders-table__cell-order-date' ) || $tags->has_class( 'woocommerce-orders-table__cell-order-total' ) ) )
					|| ( 'MARK' === $tag && ( $tags->has_class( 'order-number' ) || $tags->has_class( 'order-date' ) ) )
					|| ( 'P' === $tag && $tags->has_class( 'woocommerce-OrderUpdate-meta' ) ) );
				$parents[] = [
					'tag' => $tag,
					'card' => 'SECTION' === $tag && ( $tags->has_class( 'wpvpn-subscription' ) || $tags->has_class( 'wpvpn-service' ) ),
					'field' => ! empty( $parent['card'] ) && in_array( $tag, [ 'H3', 'P' ], true ) ? $tag : '',
					'protected' => $protected,
					'human' => ! $protected && ( $order_field || ! empty( $parent['human'] ) ),
				];
			}
			continue;
		}
		if ( '#text' !== $tags->get_token_name() ) { continue; }
		$parent = end( $parents );
		$text = $tags->get_modifiable_text();
		if ( ! empty( $parent['protected'] ) || preg_match( '~(?:https?://|www\.|\S+@\S+)~u', $text ) ) { continue; }
		if ( ! empty( $parent['human'] ) || 'H3' === ( $parent['field'] ?? '' ) || ( 'P' === ( $parent['field'] ?? '' )
			&& preg_match( '/^(?:حجم |پایان اعتبار |Expires |[0-9٠-٩۰-۹]+(?:[.,٫][0-9٠-٩۰-۹]+)? GiB)/u', ltrim( $text ) ) ) ) {
			$tags->set_modifiable_text( \Artnovo\Core\display_digits( $text ) );
		}
	}
	return $tags->get_updated_html();
}

foreach ( [ 'woocommerce_order_item_name', 'woocommerce_order_item_quantity_html' ] as $display_hook ) {
	add_filter( $display_hook, static function ( string $html ): string {
		return is_user_logged_in() && is_account_page() && custom_account_page()
			? \Artnovo\Core\display_number_html( $html ) : $html;
	}, 30 );
}

/** Describe the existing purchase without changing how it can be paid or fulfilled. */
function subscription_payment_presentation( \WC_Order $order, ?array $operation = null, ?array $bank_payment = null ): ?array {
	$bank_payment ??= received_bank_payment( $order );
	// Only the native per-unit controls can establish readiness on a subscription card.
	$view = received_purchase_state( $order, [ 'links' => [] ], $bank_payment ) ?? received_waiting_fulfillment( $bank_payment, $operation );
	if ( ! $view ) {
		return null;
	}
	$track = received_tracking_url( $order );
	$state = $view['state'];
	if ( 'closed' === $state ) {
		return [ 'state' => 'closed', 'label' => 'خرید بسته شده است', 'action_url' => $order->get_view_order_url(), 'action_label' => 'مشاهدهٔ جزئیات خرید' ];
	}
	if ( in_array( $state, [ 'review', 'unavailable', 'wallet_review' ], true ) ) {
		return [ 'state' => 'unavailable' === $state ? 'review' : $state, 'label' => $view['title'],
			'action_url' => add_query_arg( 'order', $order->get_id(), account_url( 'support' ) ), 'action_label' => 'پیگیری با پشتیبانی' ];
	}
	if ( 'paid_waiting_fulfillment' === $state ) {
		return [ 'state' => 'issuing', 'label' => $view['title'], 'action_url' => $track, 'action_label' => 'پیگیری آماده‌سازی' ];
	}
	if ( in_array( $state, [ 'wallet_pending', 'wallet_insufficient' ], true ) ) {
		$topup = 'wallet_insufficient' === $state ? received_wallet_topup_action() : null;
		return [ 'state' => $state, 'label' => $view['title'],
			'action_url' => $topup['url'] ?? $track . '#artnovo-received-status', 'action_label' => $topup['name'] ?? 'بررسی وضعیت پرداخت' ];
	}
	$wallet_retry_blocker = received_wallet_retry_blocker( $order, $bank_payment );
	if ( $wallet_retry_blocker ) {
		return [ 'state' => 'pending', 'label' => 'سهم کیف پول سفارش دیگر در انتظار تسویه است',
			'action_url' => $wallet_retry_blocker->get_view_order_url(), 'action_label' => 'پیگیری سفارش در انتظار' ];
	}
	if ( 'failed' === $state && 'failed_final' === ( $bank_payment['phase'] ?? '' ) ) {
		$retry = received_bank_retry( $order, $bank_payment );
		return [ 'state' => 'pending', 'label' => $view['title'],
			'action_url' => $retry ? $order->get_checkout_payment_url() : add_query_arg( 'order', $order->get_id(), account_url( 'support' ) ),
			'action_label' => $retry ? 'پرداخت مجدد همین سفارش' : 'پیگیری با پشتیبانی' ];
	}
	if ( 'receipt' === $state ) {
		return [ 'state' => 'receipt', 'label' => 'رسید در حال بررسی', 'action_url' => $track . '#artnovo-received-status', 'action_label' => 'بررسی وضعیت پرداخت' ];
	}
	if ( ! empty( $view['transfer'] ) ) {
		return [ 'state' => 'transfer', 'label' => 'رسید ارسال نشده', 'action_url' => $track, 'action_label' => 'واریز و ارسال رسید' ];
	}
	return [ 'state' => 'pending', 'label' => $view['title'], 'action_url' => $track, 'action_label' => 'بررسی وضعیت پرداخت' ];
}

function subscription_delivery_presentation( \WC_Order $order, ?array $stage, int $expiry, string $buy_url, string $buy_label, string $support ): array {
	$status = $stage['status'] ?? '';
	if ( 'awaiting_payment' === $status ) {
		return [ 'state' => 'pending', 'label' => 'در انتظار تأیید پرداخت', 'action_url' => received_tracking_url( $order ), 'action_label' => 'بررسی وضعیت پرداخت' ];
	}
	if ( 'succeeded' === $status && $expiry > 0 && $expiry <= time() ) {
		return [ 'state' => 'expired', 'label' => 'پایان اعتبار', 'action_url' => $buy_url, 'action_label' => $buy_label ];
	}
	if ( in_array( $status, [ 'pending', 'running', 'retry_wait', 'reconcile' ], true ) ) {
		return [ 'state' => 'issuing', 'label' => 'در حال آماده‌سازی اکانت', 'action_url' => received_tracking_url( $order ), 'action_label' => 'پیگیری آماده‌سازی' ];
	}
	// Only the native connection controls can establish that an account is ready.
	return [ 'state' => 'review', 'label' => $stage ? 'اکانت نیاز به بررسی دارد' : 'پرداخت در انتظار بررسی است',
		'action_url' => $stage ? $support : received_tracking_url( $order ), 'action_label' => $stage ? 'پیگیری با پشتیبانی' : 'بررسی وضعیت پرداخت' ];
}

function decorate_subscriptions( string $html ): string {
	$tags = new \WP_HTML_Tag_Processor( $html );
	$base = trailingslashit( wc_get_account_endpoint_url( 'view-order' ) );
	$store = class_exists( '\WPVPNBridge\Persistence\Store' ) ? new \WPVPNBridge\Persistence\Store() : null;
	$contexts = [];
	$unit_numbers = [];
	$has_card = false;
	while ( $tags->next_tag() ) {
		if ( 'SECTION' === $tags->get_tag() && $tags->has_class( 'wpvpn-subscription' ) ) {
			$tags->set_bookmark( 'artnovo-card' );
			$has_card = true;
		}
		$href = $tags->get_attribute( 'href' );
		if ( ! $has_card || 'A' !== $tags->get_tag() || ! is_string( $href ) || ! str_starts_with( $href, $base ) ) {
			continue;
		}
		$id = trim( substr( $href, strlen( $base ) ), '/' );
		if ( ! ctype_digit( $id ) ) {
			continue;
		}
		$id = (int) $id;
		$order = wc_get_order( $id );
		if ( ! $order instanceof \WC_Order || get_current_user_id() !== $order->get_customer_id() ) {
			continue;
		}
		$snapshot = $order->get_meta( '_wpvpn_snapshot', true );
		if ( ! is_array( $snapshot ) ) {
			continue;
		}
		if ( ! isset( $contexts[ $id ] ) ) {
			$operation = $store?->get_by_order( $id );
			$contexts[ $id ] = [
				$operation,
				$store?->get_units( $id ) ?? [],
				subscription_payment_presentation( $order, $operation ),
			];
		}
		$number = ( $unit_numbers[ $id ] ?? 0 ) + 1;
		$unit_numbers[ $id ] = $number;
		[ $operation, $units, $payment ] = $contexts[ $id ];
		$stage = $units ? ( $units[ $number - 1 ] ?? null ) : $operation;
		$expiry = (int) ( $stage['expires_at'] ?? 0 );
		$product = wc_get_product( $snapshot['product_id'] ?? 0 );
		$can_buy = $product && $product->is_in_stock() && $product->is_purchasable()
			&& function_exists( '\Artnovo\PlanCheckout\wizard_choice_url' ) && \Artnovo\PlanCheckout\is_plan( $product );
		$usage = apply_filters( 'artnovo_account_subscription_usage', null, $order, $number );
		if ( ! is_array( $usage ) || ! is_int( $usage['used_bytes'] ?? null ) || ! is_int( $usage['remaining_bytes'] ?? null )
			|| $usage['used_bytes'] < 0 || $usage['remaining_bytes'] < 0 ) {
			$usage = null;
		} else {
			$usage = [ 'used_bytes' => $usage['used_bytes'], 'remaining_bytes' => $usage['remaining_bytes'] ];
		}
		$renew = apply_filters( 'artnovo_account_subscription_renewal_url', '', $order, $number );
		$buy = $can_buy ? \Artnovo\PlanCheckout\wizard_choice_url( $product->get_id() ) : home_url( '/#artnovo-categories' );
		$buy_label = $can_buy ? 'خرید دوبارهٔ این پلن' : 'انتخاب پلن جدید';
		$support = add_query_arg( 'order', $id, account_url( 'support' ) );
		$data = [
			'presentation' => $payment ?? subscription_delivery_presentation( $order, $stage, $expiry, $buy, $buy_label, $support ),
			'buy_url' => $buy,
			'buy_label' => $buy_label,
			'help_url' => account_url( 'help' ),
			'support_url' => $support,
			'days_left' => $expiry > 0 ? max( 0, (int) ceil( ( $expiry - time() ) / DAY_IN_SECONDS ) ) : null,
			'usage' => $usage,
			'renew_url' => is_string( $renew ) && $renew ? wp_validate_redirect( $renew, '' ) : '',
			'purchase' => [
				'number' => (string) $order->get_order_number(),
				'date' => $order->get_date_created() ? wc_format_datetime( $order->get_date_created() ) : '',
				'amount' => html_entity_decode( wp_strip_all_tags( $order->get_formatted_order_total() ), ENT_QUOTES, 'UTF-8' ),
				'view_url' => $order->get_view_order_url(),
			],
		];
		$tags->set_bookmark( 'artnovo-link' );
		$tags->seek( 'artnovo-card' );
		$tags->set_attribute( 'data-artnovo-card', wp_json_encode( $data ) );
		$tags->seek( 'artnovo-link' );
		$has_card = false;
	}
	return $tags->get_updated_html();
}

add_filter( 'gettext_wp-vpn-bridge', static function ( string $translated, string $text ): string {
	if ( ! function_exists( 'is_account_page' ) || ( ! is_account_page() && ! received_page() ) ) {
		return $translated;
	}
	$labels = [
		'My subscriptions' => 'اکانت‌های من',
		'VPN subscription' => 'اشتراک VPN',
		'%1$s · Subscription %2$d' => '%1$s · اشتراک %2$d',
		'Subscription %d' => 'اشتراک %d',
		'Subscriptions could not be loaded.' => 'دریافت اشتراک‌ها انجام نشد. کمی بعد دوباره تلاش کنید.',
		'No subscriptions on this page.' => 'در این صفحه اشتراکی پیدا نشد.',
		'%s GiB' => 'حجم خریداری‌شده %s گیگابایت',
		'Expires %s' => 'پایان اعتبار %s',
		'View order' => 'جزئیات خرید و رسید',
		'Open subscription link' => 'باز کردن لینک اتصال',
		'Subscription URL' => 'لینک خصوصی اشتراک',
		'Copy subscription link' => 'کپی لینک اتصال',
		'Subscription link copied.' => 'لینک اتصال کپی شد.',
		'Link selected. Copy it using your device.' => 'لینک انتخاب شد. آن را با دستگاه خود کپی کنید.',
		'Ready' => 'آمادهٔ دریافت',
		'Expired' => 'پایان اعتبار',
		'Access held' => 'نیازمند بررسی پشتیبانی',
		'Awaiting verified wallet payment' => 'در انتظار تأیید پرداخت',
		'Awaiting verified payment confirmation' => 'در انتظار تأیید پرداخت',
		'Payment needs administrator verification' => 'در انتظار بررسی پرداخت',
		'Awaiting bank transfer confirmation' => 'در انتظار تأیید پرداخت کارت‌به‌کارت',
		'Queued for issuance' => 'در صف آماده‌سازی اشتراک',
		'Issuing service' => 'در حال آماده‌سازی اشتراک',
		'Waiting to retry safely' => 'در انتظار ادامهٔ آماده‌سازی',
		'Checking the previous result' => 'در حال بررسی نتیجهٔ آماده‌سازی',
		'Administrator review required' => 'نیازمند بررسی پشتیبانی',
		'Subscription pages' => 'صفحه‌های اشتراک',
		'First page' => 'صفحهٔ اول',
		'Previous page' => 'صفحهٔ قبل',
		'Next page' => 'صفحهٔ بعد',
		'Private payment receipt' => 'رسید پرداخت',
		'Download your receipt' => 'دریافت رسید ثبت‌شده',
		'Receipt image' => 'تصویر رسید',
		'Submit receipt for review' => 'ارسال رسید برای بررسی',
		'Upload a JPEG or PNG up to 2 MiB. Uploading a receipt does not confirm payment.' => 'تصویر رسید را با فرمت JPG یا PNG و حجم حداکثر ۲ مگابایت بفرستید. پس از بررسی پرداخت، اشتراک آماده می‌شود.',
		'Your VPN service' => 'وضعیت اشتراک',
		'Awaiting actual payment confirmation by the store administrator.' => 'رسید پرداخت در انتظار تأیید فروشگاه است.',
		'Service issued' => 'اشتراک آماده شده است',
		'Service reference:' => 'شناسهٔ اشتراک',
		'Open your private subscription link' => 'باز کردن لینک خصوصی اتصال',
		'The service has expired.' => 'اعتبار این اشتراک به پایان رسیده است.',
		'The service is not available.' => 'دریافت لینک این اشتراک نیاز به بررسی دارد.',
		'%1$s GiB; expires %2$s.' => 'حجم %1$s گیگابایت، پایان اعتبار %2$s',
	];
	return $labels[ $text ] ?? $translated;
}, 10, 2 );
