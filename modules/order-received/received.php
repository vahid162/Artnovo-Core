<?php

namespace Artnovo\AccountUI;

use Artnovo\WalletUI;
use WPVPNBridge\Commerce\Account;
use WPVPNBridge\Commerce\Orders;
use WPVPNBridge\Commerce\Receipts;
use WPVPNBridge\Payment\NativeWallet;
use WPVPNBridge\Persistence\Store;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/received-receipt.php';

const BANK_CANCELLED_TITLE = 'پرداخت انلاین در سان پی لغو شد';
const WALLET_RETRY_BLOCKED = 'تا تعیین تکلیف سفارش دیگر، پرداخت این سفارش با سهم کیف پول آغاز نمی‌شود.';

function received_page(): bool {
	return function_exists( 'is_order_received_page' ) && is_order_received_page();
}

function received_order_url( \WC_Order $order ): string {
	return add_query_arg( 'key', $order->get_order_key(),
		wc_get_endpoint_url( 'order-received', (string) $order->get_id(), wc_get_page_permalink( 'checkout' ) ) );
}

function received_tracking_url( \WC_Order $order ): string {
	return add_query_arg( 'artnovo_status', '1', received_order_url( $order ) );
}

// A valid key identifies a route; private Core output additionally requires its owner below.
function received_keyed_order(): \WC_Order|false {
	return received_page() ? find_received_keyed_order( get_query_var( 'order-received' ), $_GET['key'] ?? null ) : false;
}

function find_received_keyed_order( mixed $id, mixed $key ): \WC_Order|false {
	if ( ! is_scalar( $id ) || ! ctype_digit( (string) $id ) || (int) $id < 1 || ! is_string( $key ) || '' === $key ) {
		return false;
	}
	$order = class_exists( Orders::class ) ? Orders::fresh_order( (int) $id ) : wc_get_order( (int) $id );
	return $order instanceof \WC_Order && hash_equals( $order->get_order_key(), wp_unslash( $key ) ) ? $order : false;
}

function received_order(): \WC_Order|false {
	if ( get_current_user_id() < 1 ) {
		return false;
	}
	$order = received_keyed_order();
	return $order && get_current_user_id() === $order->get_customer_id() ? $order : false;
}

add_filter( 'woocommerce_should_clear_cart_after_payment', static function ( bool $clear ): bool {
	if ( ! $clear ) {
		return $clear;
	}
	$order = received_order();
	return ! $order || ! ( received_keeps_wizard_cart( $order ) || isset( $_GET['artnovo_status'] ) && \Artnovo\Core\is_service_order( $order ) );
}, PHP_INT_MAX );

function received_keeps_wizard_cart( \WC_Order $order ): bool {
	if ( 'artnovo_gpante' !== $order->get_payment_method( 'edit' ) || ! function_exists( '\\Artnovo\\PlanCheckout\\wizard_purchase_intent' )
		|| ! WC()->session || ! WC()->cart ) {
		return false;
	}
	$result = \Artnovo\PlanCheckout\wizard_selection_locked( static function () use ( $order ): bool {
		if ( ! \Artnovo\PlanCheckout\wizard_refresh_selection_session() ) {
			return true;
		}
		$intent = \Artnovo\PlanCheckout\wizard_purchase_intent( (array) WC()->session->get( \Artnovo\PlanCheckout\WIZARD_DRAFT ) );
		return '' !== $intent && ! hash_equals( $intent, (string) $order->get_meta( \Artnovo\PlanCheckout\PURCHASE_META, true ) );
	}, true );
	// A competing selection owns the current cart until its session update is saved.
	return false !== $result;
}

function received_payment_order(): \WC_Order|false {
	if ( ! \Artnovo\Core\bridge_available() || ! function_exists( 'is_wc_endpoint_url' ) || ! is_wc_endpoint_url( 'order-pay' ) || get_current_user_id() < 1 ) {
		return false;
	}
	$id = get_query_var( 'order-pay' );
	$key = $_GET['key'] ?? null;
	if ( ! is_scalar( $id ) || ! ctype_digit( (string) $id ) || (int) $id < 1 || ! is_string( $key ) || '' === $key ) {
		return false;
	}
	$order = Orders::fresh_order( (int) $id );
	$snapshot = $order instanceof \WC_Order ? $order->get_meta( '_wpvpn_snapshot', true ) : null;
	return $order instanceof \WC_Order && get_current_user_id() === $order->get_customer_id()
		&& hash_equals( $order->get_order_key(), wp_unslash( $key ) ) && \Artnovo\Core\is_service_order( $order )
		&& is_array( $snapshot ) && Orders::matches_purchase( $order, $snapshot ) && $order->needs_payment() ? $order : false;
}

add_action( 'template_redirect', static function (): void {
	if ( received_page() || received_payment_order() ) {
		nocache_headers();
		header( 'Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0' );
	}
}, 5 );

function received_bank_payment( \WC_Order $order ): ?array {
	if ( 'artnovo_gpante' !== $order->get_payment_method( 'edit' ) ) {
		return null;
	}
	$payment = is_callable( [ \ArtNovo\PayBridge\Payments::class, 'customer_status' ] )
		? \ArtNovo\PayBridge\Payments::customer_status( $order )
		: [];
	return in_array( $payment['phase'] ?? '', [ 'none', 'open', 'review', 'failed_final', 'paid' ], true ) ? $payment : [];
}

function received_bank_cancelled( array $payment ): bool {
	return 'failed_final' === ( $payment['phase'] ?? '' ) && 'cancelled_by_user' === ( $payment['reason'] ?? '' );
}

function received_bank_retry( \WC_Order $order, array $payment ): bool {
	return 'failed_final' === ( $payment['phase'] ?? '' ) && true === ( $payment['can_retry'] ?? false )
		&& ! $order->is_paid() && $order->needs_payment() && null === received_wallet_retry_blocker( $order, $payment );
}

function received_bank_resume_url( \WC_Order $order, ?array $payment ): ?string {
	return ! $order->is_paid() && 'open' === ( $payment['phase'] ?? '' ) && is_callable( [ \ArtNovo\PayBridge\Payments::class, 'checkout_resume_url' ] )
		? \ArtNovo\PayBridge\Payments::checkout_resume_url( $order ) : null;
}

/** Read the Bridge's owner-scoped checkout decision when available. */
function checkout_wallet_blocking_order(): ?\WC_Order {
	$owner = get_current_user_id();
	if ( $owner < 1 || ! is_callable( [ NativeWallet::class, 'blocking_checkout_order' ] ) ) {
		return null;
	}
	$order = NativeWallet::blocking_checkout_order();
	return $order instanceof \WC_Order && $owner === $order->get_customer_id() ? $order : null;
}

function received_wallet_retry_blocker( \WC_Order $order, ?array $bank_payment ): ?\WC_Order {
	$phase = $bank_payment['phase'] ?? '';
	if ( ! in_array( $phase, [ 'none', 'failed_final' ], true ) ) {
		return null;
	}
	if ( get_current_user_id() !== $order->get_customer_id() || ! $order->needs_payment()
		|| ! is_callable( [ NativeWallet::class, 'deferred' ] ) ) {
		return null;
	}
	$snapshot = $order->get_meta( '_wpvpn_snapshot', true );
	if ( ! is_array( $snapshot ) || ! NativeWallet::deferred( $snapshot ) ) {
		return null;
	}
	$blocking = checkout_wallet_blocking_order();
	return $blocking && $blocking->get_id() !== $order->get_id() ? $blocking : null;
}

function received_deferred_wallet_state( \WC_Order $order ): ?array {
	if ( get_current_user_id() < 1 || get_current_user_id() !== $order->get_customer_id() ) {
		return null;
	}
	$status = is_callable( [ NativeWallet::class, 'checkout_customer_status' ] )
		? NativeWallet::checkout_customer_status( $order )
		: ( is_callable( [ NativeWallet::class, 'checkout_status' ] ) ? NativeWallet::checkout_status( $order ) : null );
	return match ( $status ) {
		'wallet_insufficient' => [ 'state' => 'wallet_insufficient', 'title' => 'سهم بانکی تأیید شد. موجودی کیف پول کافی نیست.',
			'message' => 'پس از تأمین موجودی، وضعیت همین سفارش را بررسی کنید.', 'step' => 2 ],
		'wallet_pending' => [ 'state' => 'wallet_pending', 'title' => 'سهم بانکی تأیید شد. در انتظار تکمیل پرداخت',
			'message' => 'پس از ثبت سهم کیف پول، آماده‌سازی اکانت ادامه پیدا می‌کند.', 'step' => 2 ],
		'wallet_review' => [ 'state' => 'wallet_review', 'title' => 'سهم کیف پول نیاز به بررسی دارد',
			'message' => 'سهم بانکی تأیید شده است. برای پیگیری سهم کیف پول، شمارهٔ سفارش را به پشتیبانی بفرستید.', 'step' => 2 ],
		default => null,
	};
}

function received_wallet_topup_action(): ?array {
	return function_exists( '\\Artnovo\\WalletUI\\direct_topup_available' ) && WalletUI\direct_topup_available()
		? [ 'url' => WalletUI\wallet_url( 'add' ), 'name' => 'شارژ کیف پول' ]
		: null;
}

/** Compare effective links without returning a payment URL or subscription secret to the poller. */
function received_status_projection( \WC_Order $order, string $state, array $delivery, ?string $resume ): array {
	$links = in_array( $state, [ 'partial', 'ready' ], true ) ? $delivery['links'] : [];
	return [
		'state' => $state,
		'ready_count' => count( $links ),
		'can_resume' => null !== $resume,
		'revision' => hash_hmac( 'sha256', serialize( [ $order->get_id(), $resume, $links ] ), wp_salt( 'nonce' ) ),
	];
}

add_action( 'wc_ajax_artnovo_received_payment_status', static function (): void {
	header( 'Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0' );
	header( 'Referrer-Policy: no-referrer' );
	$id = $_POST['order'] ?? null;
	$nonce = $_POST['_ajax_nonce'] ?? null;
	if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! get_current_user_id() || ! is_string( $id )
		|| ! ctype_digit( $id ) || ! is_string( $nonce )
		|| ! wp_verify_nonce( wp_unslash( $nonce ), 'artnovo_received_payment_status_' . (int) $id ) ) {
		wp_send_json_error( null, 403 );
	}
	$order = find_received_keyed_order( $id, $_POST['key'] ?? null );
	$method = $order ? $order->get_payment_method( 'edit' ) : '';
	if ( ! $order || get_current_user_id() !== $order->get_customer_id() || ! \Artnovo\Core\is_service_order( $order )
		|| ( 'artnovo_gpante' !== $method && ! ( 'bacs' === $method && is_callable( [ NativeWallet::class, 'checkout_status' ] ) ) ) ) {
		wp_send_json_error( null, 403 );
	}
	$delivery = received_services( $order );
	$bank = received_bank_payment( $order );
	$state = received_state( $order, $delivery, $bank )['state'];
	$resume = 'pending' === $state ? received_bank_resume_url( $order, $bank ) : null;
	wp_send_json_success( received_status_projection( $order, $state, $delivery, $resume ) );
} );

add_action( 'wp_enqueue_scripts', static function (): void {
	if ( ! received_payment_order() ) {
		return;
	}
	wp_enqueue_style( 'artnovo-account-ui', plugins_url( '../account/artnovo-account.css', __FILE__ ), [], (string) filemtime( dirname( __DIR__ ) . '/account/artnovo-account.css' ) );
	wp_enqueue_style( 'artnovo-received-ui', plugins_url( 'received.css', __FILE__ ), [ 'artnovo-account-ui' ], (string) filemtime( __DIR__ . '/received.css' ) );
	wp_enqueue_script( 'artnovo-received-ui', plugins_url( 'received.js', __FILE__ ), [], (string) filemtime( __DIR__ . '/received.js' ), true );
}, 20 );

function received_pay_amount( \WC_Order $order ): string {
	$price = wc_price( $order->get_total(), [
		'currency' => $order->get_currency(),
		'price_format' => '%2$s&nbsp;%1$s',
	] );
	$allowed_html = wp_kses_allowed_html( 'post' ) + [ 'bdi' => [ 'dir' => true ] ];
	return \Artnovo\Core\display_number_html( wp_kses( $price, $allowed_html ), true );
}

add_filter( 'woocommerce_pay_order_button_text', static function ( string $label ): string {
	if ( __( 'Pay for order', 'woocommerce' ) !== $label ) {
		return $label;
	}
	$order = received_payment_order();
	return $order ? 'پرداخت ' . html_entity_decode( wp_strip_all_tags( received_pay_amount( $order ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : $label;
} );

add_filter( 'woocommerce_pay_order_button_html', static function ( string $html ): string {
	$order = received_payment_order();
	$blocking = $order ? received_wallet_retry_blocker( $order, received_bank_payment( $order ) ) : null;
	return $blocking
		? sprintf( '<p>%s <a href="%s">پیگیری سفارش در انتظار</a></p>', esc_html( WALLET_RETRY_BLOCKED ), esc_url( $blocking->get_view_order_url() ) )
		: $html;
} );

$received_payment_skin = false;
add_action( 'woocommerce_before_template_part', static function ( string $name, string $path, string $located, array $args ) use ( &$received_payment_skin ): void {
	if ( 'checkout/form-pay.php' !== $name || ! ( ( $args['order'] ?? null ) instanceof \WC_Order ) ) {
		return;
	}
	$order = received_payment_order();
	if ( ! $order || $order->get_id() !== $args['order']->get_id() ) {
		return;
	}
	$received_payment_skin = true;
	?>
	<section class="artnovo-account artnovo-received artnovo-order-pay" dir="rtl" data-artnovo-native-order-pay aria-labelledby="artnovo-order-pay-title">
		<div class="artnovo-account-card artnovo-order-pay-card">
			<header class="artnovo-order-pay-heading">
				<h2 id="artnovo-order-pay-title">ادامهٔ پرداخت سفارش</h2>
				<p class="artnovo-order-pay-status"><?php echo $order->has_status( 'failed' ) ? 'پرداخت ناموفق' : 'پرداخت تکمیل نشده'; ?></p>
			</header>
			<div class="artnovo-order-pay-amount"><span>مبلغ قابل پرداخت</span><strong><?php echo received_pay_amount( $order ); ?></strong></div>
			<div class="artnovo-order-pay-plans">
				<?php foreach ( $order->get_items() as $item ) : ?>
					<?php if ( ! apply_filters( 'woocommerce_order_item_visible', true, $item ) ) { continue; } ?>
					<div>
						<strong><?php echo esc_html( \Artnovo\Core\display_digits( $item->get_name() ) ); ?></strong>
						<span><?php echo esc_html( \Artnovo\Core\display_digits( (string) $item->get_quantity() ) ); ?> اکانت</span>
					</div>
				<?php endforeach; ?>
			</div>
			<p class="artnovo-order-pay-reference">سفارش <bdi><?php echo esc_html( \Artnovo\Core\display_digits( $order->get_order_number() ) ); ?></bdi></p>
	<?php
}, 10, 4 );
add_action( 'woocommerce_pay_order_before_payment', static function () use ( &$received_payment_skin ): void {
	if ( $received_payment_skin ) {
		echo '<h3 class="artnovo-order-pay-method-heading">روش پرداخت</h3>';
	}
} );
add_action( 'woocommerce_after_template_part', static function ( string $name ) use ( &$received_payment_skin ): void {
	if ( 'checkout/form-pay.php' === $name && $received_payment_skin ) {
		$received_payment_skin = false;
		echo '<div role="status" data-artnovo-bank-connecting></div></div></section>';
	}
}, 10 );

add_filter( 'template_include', static function ( string $template ): string {
	if ( ! received_page() ) {
		return $template;
	}
	$order = received_order();
	if ( ! $order && ! \Artnovo\Core\bridge_available() ) {
		$guest = received_keyed_order();
		// Native WooCommerce owns guest email/key verification; Core never renders its private data.
		if ( $guest && 0 === $guest->get_customer_id() ) {
			$order = $guest;
		}
	}
	if ( $order && ! \Artnovo\Core\is_service_order( $order ) ) {
		return $template;
	}
	return __DIR__ . '/received-page.php';
}, 99 );

add_filter( 'body_class', static function ( array $classes ): array {
	if ( received_page() ) {
		$classes[] = 'artnovo-received-page';
	}
	return $classes;
} );

add_filter( 'document_title_parts', static function ( array $parts ): array {
	if ( received_page() ) {
		$parts['title'] = 'پیگیری خرید و دریافت اشتراک';
	}
	return $parts;
} );

function received_services( \WC_Order $order ): array {
	if ( get_current_user_id() !== $order->get_customer_id() || ! class_exists( Account::class ) || ! class_exists( Store::class ) ) {
		return [ 'html' => '', 'links' => [] ];
	}
	ob_start();
	( new Account( new Store() ) )->render( $order );
	$html = ob_get_clean();
	$links = [];
	$tags = new \WP_HTML_Tag_Processor( $html );
	while ( $tags->next_tag( [ 'tag_name' => 'A' ] ) ) {
		$url = $tags->get_attribute( 'href' );
		$rel = $tags->get_attribute( 'rel' );
		if ( is_string( $url ) && is_string( $rel ) && in_array( 'noreferrer', explode( ' ', $rel ), true )
			&& 'https' === wp_parse_url( $url, PHP_URL_SCHEME ) ) {
			$links[] = $url;
		}
	}
	return [ 'html' => localize_subscription_display( $html ), 'links' => $links ];
}

/** A null result leaves presentation to the individual fulfillment stages. */
function received_purchase_state( \WC_Order $order, ?array $delivery, ?array $bank_payment ): ?array {
	if ( ! \Artnovo\Core\bridge_available() ) {
		return [ 'state' => 'unavailable', 'title' => 'پیگیری سرویس موقتاً در دسترس نیست', 'message' => 'برای بررسی این خرید با شمارهٔ پیگیری به پشتیبانی پیام بدهید. تا فعال‌شدن سرویس، پرداخت تازه انجام ندهید.', 'step' => 1 ];
	}
	if ( $order->has_status( [ 'cancelled', 'refunded', 'trash' ] ) || (float) $order->get_total_refunded() > 0 ) {
		return [ 'state' => 'closed', 'title' => 'این خرید قابل دریافت نیست', 'message' => 'وضعیت خرید را در جزئیات ببینید و برای پیگیری با شمارهٔ خرید به پشتیبانی پیام بدهید.', 'step' => 1 ];
	}
	$wallet_state = received_deferred_wallet_state( $order );
	if ( null !== $wallet_state ) {
		return $wallet_state;
	}
	if ( null === $bank_payment && $order->has_status( 'failed' ) ) {
		return [ 'state' => 'failed', 'title' => 'پرداخت کامل نشده است', 'message' => 'وضعیت پرداخت این خرید را بررسی کنید. در صورت امکان می‌توانید پرداخت همین خرید را ادامه دهید.', 'step' => 2 ];
	}
	$snapshot = $order->get_meta( '_wpvpn_snapshot', true );
	if ( ! is_array( $snapshot ) || ! class_exists( Orders::class ) || ! Orders::matches_purchase( $order, $snapshot ) ) {
		return [ 'state' => 'review', 'title' => 'اطلاعات خرید نیاز به بررسی دارد', 'message' => 'برای ادامه، شمارهٔ پیگیری این خرید را به پشتیبانی بفرستید.', 'step' => 1 ];
	}
	$bank_phase = $bank_payment['phase'] ?? '';
	if ( 'review' === $bank_phase ) {
		return [ 'state' => 'review', 'title' => 'پرداخت بانکی نیاز به بررسی دارد', 'message' => 'لطفاً دوباره پرداخت نکنید. برای پیگیری، شمارهٔ سفارش را به پشتیبانی بفرستید.', 'step' => 2 ];
	}
	if ( 'open' === $bank_phase ) {
		return [ 'state' => 'pending', 'title' => 'در حال بررسی پرداخت بانکی', 'message' => 'لطفاً دوباره پرداخت نکنید. نتیجهٔ پرداخت در همین صفحه نمایش داده می‌شود.', 'step' => 2 ];
	}
	if ( 'failed_final' === $bank_phase && ! $order->is_paid() ) {
		if ( received_wallet_retry_blocker( $order, $bank_payment ) ) {
			return [ 'state' => 'failed', 'title' => received_bank_cancelled( $bank_payment ) ? BANK_CANCELLED_TITLE : 'پرداخت بانکی کامل نشد',
				'message' => WALLET_RETRY_BLOCKED, 'step' => 2 ];
		}
		if ( received_bank_cancelled( $bank_payment ) ) {
			return [ 'state' => 'failed', 'title' => BANK_CANCELLED_TITLE,
				'message' => received_bank_retry( $order, $bank_payment )
					? 'برای دریافت اکانت، پرداخت همین سفارش را دوباره انجام دهید.'
					: 'پرداخت این سفارش انجام نشده است. برای پیگیری با پشتیبانی تماس بگیرید.', 'step' => 2 ];
		}
		return [ 'state' => 'failed', 'title' => 'پرداخت بانکی کامل نشد', 'message' => 'این تلاش بانکی پایان یافته است. وضعیت و اقدام بعدی همین سفارش را در این صفحه ببینید.', 'step' => 2 ];
	}
	$delivery ??= received_services( $order );
	$expected = Orders::snapshot_quantity( $snapshot );
	if ( $order->is_paid() && count( $delivery['links'] ) === $expected ) {
		return [ 'state' => 'ready', 'title' => $expected > 1 ? 'اکانت‌های شما آماده‌اند' : 'اکانت شما آماده است', 'message' => 'لینک اتصال را کپی کنید و در برنامهٔ خود اضافه کنید. اکانت در «اکانت‌های من» هم در دسترس است.', 'step' => 4 ];
	}
	if ( $order->is_paid() && count( $delivery['links'] ) > 0 && count( $delivery['links'] ) < $expected ) {
		return [ 'state' => 'partial', 'title' => sprintf( '%s از %s اکانت آماده است', number_format_i18n( count( $delivery['links'] ) ), number_format_i18n( $expected ) ),
			'message' => 'از اکانت‌های آماده استفاده کنید. وضعیت باقی اکانت‌های همین سفارش را از این صفحه پیگیری کنید.', 'step' => 3 ];
	}
	if ( null !== $bank_payment && ( '' === $bank_phase || $order->is_paid() !== ( 'paid' === $bank_phase ) ) ) {
		return [ 'state' => 'unavailable', 'title' => 'وضعیت پرداخت بانکی در دسترس نیست', 'message' => 'برای پیگیری، شمارهٔ همین خرید را به پشتیبانی بفرستید و منتظر پاسخ بمانید.', 'step' => 2 ];
	}
	if ( ! $order->is_paid() ) {
		if ( received_receipt_exists( $order ) ) {
			return [ 'state' => 'receipt', 'title' => 'رسید ثبت شد؛ منتظر تأیید پرداخت', 'message' => 'رسید شما برای بررسی دریافت شد. پس از تأیید پرداخت، آماده‌سازی اکانت انجام می‌شود.', 'step' => 2 ];
		}
		if ( received_wallet_retry_blocker( $order, $bank_payment ) ) {
			return [ 'state' => 'pending', 'title' => 'پرداخت این سفارش هنوز آغاز نشده است', 'message' => WALLET_RETRY_BLOCKED, 'step' => 2 ];
		}
		if ( 'bacs' === $order->get_payment_method() ) {
			if ( ! received_receipt_can_upload( $order ) ) {
				return [ 'state' => 'review', 'title' => 'ارسال رسید در دسترس نیست', 'message' => 'فعلاً مبلغی واریز نکنید. برای پیگیری، شمارهٔ این سفارش را به پشتیبانی بفرستید.', 'step' => 2 ];
			}
			return [ 'state' => 'pending', 'title' => 'واریز کنید و رسید را بفرستید', 'message' => 'سفارش ثبت شده است. پس از واریز مبلغ خرید، تصویر رسید را ارسال کنید.', 'step' => 2, 'transfer' => true ];
		}
		return [ 'state' => 'pending', 'title' => 'تأیید پرداخت هنوز دریافت نشده است', 'message' => 'پرداخت این سفارش هنوز تأیید نشده است. وضعیت را تازه کنید یا در صورت امکان، پرداخت همین سفارش را ادامه دهید.', 'step' => 2 ];
	}
	return null;
}

function received_waiting_fulfillment( ?array $bank_payment, ?array $operation ): ?array {
	// The bank's paid projection has already verified settlement for the operation on this order.
	if ( 'paid' === ( $bank_payment['phase'] ?? '' ) && 'awaiting_payment' === ( $operation['status'] ?? '' ) ) {
		return [ 'state' => 'paid_waiting_fulfillment', 'title' => 'پرداخت تأیید شد؛ آماده‌سازی اکانت در انتظار شروع است', 'message' => 'نتیجهٔ آماده‌سازی همین خرید در این صفحه به‌روزرسانی می‌شود.', 'step' => 3 ];
	}
	return null;
}

function received_state( \WC_Order $order, ?array $delivery = null, ?array $bank_payment = null ): array {
	$bank_payment ??= received_bank_payment( $order );
	$state = received_purchase_state( $order, $delivery, $bank_payment );
	if ( $state ) {
		return $state;
	}
	$store = new Store();
	$operation = $store->get_by_order( $order->get_id() );
	$waiting = received_waiting_fulfillment( $bank_payment, $operation );
	if ( $waiting ) {
		return $waiting;
	}
	$units = $store->get_units( $order->get_id() );
	if ( ! $operation && ! $units ) {
		return [ 'state' => 'review', 'title' => 'پرداخت در انتظار بررسی است', 'message' => 'برای آغاز آماده‌سازی اشتراک، تأیید نهایی پرداخت توسط فروشگاه لازم است.', 'step' => 2 ];
	}
	$stages = $units ?: ( $operation ? [ $operation ] : [] );
	$issuing = false;
	$awaiting_payment = false;
	$expired = [] !== $stages;
	foreach ( $stages as $stage ) {
		$awaiting_payment = $awaiting_payment || 'awaiting_payment' === ( $stage['status'] ?? '' );
		if ( in_array( $stage['status'] ?? '', [ 'pending', 'running', 'retry_wait', 'reconcile' ], true ) ) {
			$issuing = true;
		}
		if ( 'succeeded' !== ( $stage['status'] ?? '' ) || ( $stage['expires_at'] ?? 0 ) <= 0 || $stage['expires_at'] > time() ) {
			$expired = false;
		}
	}
	if ( $expired ) {
		return [ 'state' => 'closed', 'title' => 'اعتبار این اشتراک به پایان رسیده است', 'message' => 'می‌توانید اشتراک تازه‌ای از صفحهٔ خرید انتخاب کنید یا خریدهای دیگر را در پنل ببینید.', 'step' => 4 ];
	}
	if ( $issuing ) {
		return [ 'state' => 'issuing', 'title' => 'اکانت در حال آماده‌سازی است', 'message' => 'پرداخت تأیید شده است. لینک اتصال پس از آماده‌شدن در همین بخش نمایش داده می‌شود.', 'step' => 3 ];
	}
	if ( $awaiting_payment ) {
		return [ 'state' => 'pending', 'title' => 'در انتظار تأیید پرداخت', 'message' => 'تأیید پرداخت هنوز دریافت نشده است. وضعیت همین سفارش را دوباره بررسی کنید.', 'step' => 2 ];
	}
	return [ 'state' => 'review', 'title' => 'آماده‌سازی نیاز به بررسی دارد', 'message' => 'برای پیگیری وضعیت پرداخت یا تحویل اشتراک، شمارهٔ خرید را به پشتیبانی بفرست.', 'step' => 3 ];
}

function received_account_actions( \WC_Order $order, ?array $bank_payment, string $state, callable $render, bool $separate_pay = false ): mixed {
	$wallet_settlement = in_array( $state, [ 'wallet_insufficient', 'wallet_pending', 'wallet_review' ], true );
	$blocked_transfer = 'review' === $state && 'bacs' === $order->get_payment_method( 'edit' ) && \Artnovo\Core\is_service_order( $order );
	if ( null === $bank_payment && ! $wallet_settlement && ! $blocked_transfer ) {
		return $render();
	}
	$filter = static function ( mixed $actions, \WC_Order $action_order ) use ( $order, $bank_payment, $state, $separate_pay, $wallet_settlement, $blocked_transfer ): mixed {
		if ( is_array( $actions ) && $order->get_id() === $action_order->get_id() ) {
			if ( $blocked_transfer ) {
				unset( $actions['pay'] );
				return $actions;
			}
			if ( $wallet_settlement ) {
				unset( $actions['pay'], $actions['cancel'] );
				return $actions;
			}
			$phase = $bank_payment['phase'] ?? '';
			if ( $separate_pay || ( 'failed_final' === $phase && true !== ( $bank_payment['can_retry'] ?? false ) )
				|| received_wallet_retry_blocker( $order, $bank_payment ) ) {
				unset( $actions['pay'] );
			}
			if ( isset( $actions['pay'] ) && 'failed' === $state && 'failed_final' === $phase ) {
				$actions['pay']['name'] = 'پرداخت مجدد همین سفارش';
				unset( $actions['pay']['aria-label'] );
			}
			if ( in_array( $phase, [ '', 'open', 'review', 'paid' ], true ) || in_array( $state, [ 'unavailable', 'review' ], true ) ) {
				unset( $actions['pay'], $actions['cancel'] );
			}
		}
		return $actions;
	};
	add_filter( 'woocommerce_my_account_my_orders_actions', $filter, PHP_INT_MAX, 2 );
	try {
		return $render();
	} finally {
		remove_filter( 'woocommerce_my_account_my_orders_actions', $filter, PHP_INT_MAX );
	}
}

function received_integrations( \WC_Order $order, ?array $bank_payment = null, string $state = '' ): void {
	global $wp_filter;
	$removed = [];
	foreach ( $wp_filter['woocommerce_order_details_after_order_table']->callbacks ?? [] as $priority => $rows ) {
		foreach ( $rows as $row ) {
			$callback = $row['function'];
			if ( is_array( $callback ) && ( $callback[0] instanceof Account || $callback[0] instanceof Receipts )
				&& 'render' === $callback[1] ) {
				remove_action( 'woocommerce_order_details_after_order_table', $callback, $priority );
				$removed[] = [ $callback, $priority, $row['accepted_args'] ];
			}
		}
	}
	$again = remove_action( 'woocommerce_order_details_after_order_table', 'woocommerce_order_again_button' );
	$gateways = WC()->payment_gateways()->payment_gateways();
	$bacs = $gateways['bacs'] ?? null;
	$bank_priority = $bacs ? has_action( 'woocommerce_thankyou_bacs', [ $bacs, 'thankyou_page' ] ) : false;
	if ( false !== $bank_priority ) {
		remove_action( 'woocommerce_thankyou_bacs', [ $bacs, 'thankyou_page' ], $bank_priority );
	}
	try {
		received_account_actions( $order, $bank_payment, $state, static function () use ( $order ): void {
			if ( isset( $_GET['artnovo_status'] ) ) {
				woocommerce_order_details_table( $order->get_id() );
			} else {
				do_action( 'woocommerce_thankyou_' . $order->get_payment_method(), $order->get_id() );
				do_action( 'woocommerce_thankyou', $order->get_id() );
			}
		}, separate_pay: true );
	} finally {
		foreach ( $removed as [ $callback, $priority, $args ] ) {
			add_action( 'woocommerce_order_details_after_order_table', $callback, $priority, $args );
		}
		if ( $again ) {
			add_action( 'woocommerce_order_details_after_order_table', 'woocommerce_order_again_button' );
		}
		if ( false !== $bank_priority ) {
			add_action( 'woocommerce_thankyou_bacs', [ $bacs, 'thankyou_page' ], $bank_priority );
		}
	}
}

function render_received_summary( \WC_Order $order, bool $quick_transfer = false ): void {
	?>
	<section class="artnovo-received-summary" aria-label="خلاصهٔ خرید">
		<div class="artnovo-received-plans"><?php foreach ( $order->get_items() as $item ) : ?>
			<p><strong><?php echo esc_html( \Artnovo\Core\display_digits( $item->get_name() ) ); ?></strong><span><?php echo esc_html( \Artnovo\Core\display_digits( 'تعداد ' . number_format_i18n( $item->get_quantity() ) ) ); ?></span></p>
		<?php endforeach; ?></div>
		<?php if ( $quick_transfer ) : ?>
			<div class="artnovo-transfer-reference">
				<span class="artnovo-transfer-state">در انتظار پرداخت</span>
				<span>شمارهٔ پیگیری <bdi><?php echo esc_html( \Artnovo\Core\display_digits( $order->get_order_number() ) ); ?></bdi></span>
			</div>
		<?php else : ?>
			<div class="artnovo-received-total"><span>مبلغ خرید</span><strong class="artnovo-received-amount"><?php echo \Artnovo\Core\display_number_html( wp_kses_post( $order->get_formatted_order_total() ), true ); ?></strong></div>
		<?php endif; ?>
	</section>
	<?php
}

function render_received_transfer_amount( \WC_Order $order, bool $has_destination ): void {
	$formatted = \Artnovo\Core\display_number_html( wp_kses_post( $order->get_formatted_order_total() ), true );
	$total = (string) $order->get_total( 'edit' );
	$normalize = static function ( string $html ): string {
		$text = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return preg_replace( '/[\s\p{Z}\p{Cf}٬]+/u', '', $text ) ?? '';
	};
	$currency_symbol = get_woocommerce_currency_symbol( $order->get_currency() );
	$unit = $normalize( $currency_symbol );
	$can_copy = false;
	// Copy the exact order value only when the displayed amount still uses its original number and unit.
	if ( $has_destination && '' !== $unit && preg_match( '/\A[0-9]+(?:\.[0-9]+)?\z/', $total ) ) {
		[ $whole, $fraction ] = array_pad( explode( '.', $total, 2 ), 2, '' );
		$number = \Artnovo\Core\display_digits( $whole );
		$fraction = \Artnovo\Core\display_digits( rtrim( $fraction, '0' ) );
		$number .= '' === $fraction ? '(?:٫۰+)?' : '٫' . $fraction . '۰*';
		$symbol = preg_quote( $unit, '/' );
		$can_copy = (bool) preg_match( '/\A(?:' . $number . $symbol . '|' . $symbol . $number . ')\z/u', $normalize( $formatted ) );
	}
	?>
	<div class="artnovo-transfer-amount">
		<div>
			<p class="artnovo-transfer-label">مبلغ قابل پرداخت</p>
			<strong class="artnovo-received-amount"><?php echo $formatted; ?></strong>
		</div>
		<?php if ( $can_copy ) : ?>
			<button type="button" class="artnovo-account-button-secondary" data-artnovo-copy="artnovo-transfer-amount-value" hidden>کپی مبلغ</button>
			<span data-artnovo-copy-status role="status" hidden></span>
			<div class="artnovo-transfer-copy-fallback" data-artnovo-copy-fallback hidden>
				<label for="artnovo-transfer-amount-value">مبلغ قابل کپی (<?php echo esc_html( html_entity_decode( wp_strip_all_tags( $currency_symbol ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ); ?>)</label>
				<input id="artnovo-transfer-amount-value" value="<?php echo esc_attr( $total ); ?>" dir="ltr" readonly>
			</div>
		<?php endif; ?>
	</div>
	<?php
}

function received_card_holder_headings( string $bank_details ): string {
	// WooCommerce renders each account name with a colon followed by that account's fields.
	return preg_replace_callback(
		'~(<h3 class="wc-bacs-bank-details-account-name">)([^<]*):</h3>(\s*<ul class="wc-bacs-bank-details [^"]*">.*?</ul>)~s',
		static function ( array $account ): string {
			if ( ! preg_match( '~<li class="account_number">[^<]*<strong>([^<]*)</strong>~', $account[3], $number ) ) {
				return $account[0];
			}
			$digits = preg_replace( '/[\s\p{Z}-]+/u', '', html_entity_decode( $number[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			if ( ! preg_match( '/\A[0-9۰-۹٠-٩]{16}\z/u', $digits ?? '' ) ) {
				return $account[0];
			}
			$name = trim( html_entity_decode( $account[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			$name = preg_replace( '/\A(?:شماره کارت )?به[\s\p{Z}‌]+نام[\s\p{Z}‌:]+/u', '', $name );
			return null !== $name && '' !== $name
				? $account[1] . 'شماره کارت به نام: ' . esc_html( $name ) . '</h3>' . $account[3]
				: $account[0];
		},
		$bank_details
	) ?? $bank_details;
}

function render_received_quick_transfer( \WC_Order $order, string $support ): void {
	$gateways = WC()->payment_gateways()->payment_gateways();
	ob_start();
	try {
		if ( isset( $gateways['bacs'] ) ) {
			$gateways['bacs']->thankyou_page( $order->get_id() );
		}
	} finally {
		$bank_details = ob_get_clean();
	}
	// The owner may have sent a receipt or lost upload permission in another tab.
	// Never render the deposit instructions unless the guarded upload form is present.
	ob_start();
	try {
		render_received_receipt( $order, true );
	} finally {
		$receipt = ob_get_clean();
	}
	if ( '' === $receipt ) {
		wc_print_notices();
		?>
		<div class="artnovo-transfer-intro" id="artnovo-received-status">
			<h1>وضعیت ارسال رسید تغییر کرده است</h1>
			<p>فعلاً مبلغی واریز نکنید. وضعیت همین خرید را به‌روزرسانی کنید.</p>
			<a class="artnovo-account-button" data-artnovo-received-primary href="<?php echo esc_url( $support ); ?>">پشتیبانی این خرید</a>
		</div>
		<?php
		return;
	}
	$bank_fields = new \WP_HTML_Tag_Processor( $bank_details );
	$has_destination = false;
	while ( $bank_fields->next_tag( 'LI' ) ) {
		if ( $bank_fields->has_class( 'account_number' ) || $bank_fields->has_class( 'iban' ) ) {
			$has_destination = true;
			break;
		}
	}
	?>
	<div class="artnovo-transfer-intro" id="artnovo-received-status" data-state="pending">
		<h1><?php echo $has_destination ? 'واریز کنید، رسید را بفرستید' : 'پیگیری پرداخت کارت‌به‌کارت'; ?></h1>
		<p>پس از تأیید پرداخت، اکانت در حساب شما قرار می‌گیرد.</p>
		<?php if ( $has_destination ) : ?>
			<p class="artnovo-transfer-wait">پس از ارسال رسید، نتیجهٔ بررسی را در همین صفحه پیگیری کنید.</p>
		<?php endif; ?>
	</div>
	<?php render_received_summary( $order, true ); ?>
	<?php wc_print_notices(); ?>
	<div class="artnovo-account-card artnovo-received-focus artnovo-received-payment">
		<section class="artnovo-received-bank" aria-labelledby="artnovo-transfer-bank-heading">
			<h2 id="artnovo-transfer-bank-heading">اطلاعات واریز</h2>
			<?php render_received_transfer_amount( $order, $has_destination ); ?>
			<?php if ( $has_destination ) : ?>
				<div class="artnovo-transfer-destination"><?php echo received_card_holder_headings( $bank_details ); ?></div>
			<?php else : ?>
				<p class="artnovo-transfer-label">اطلاعات واریز در دسترس نیست. اگر هنوز واریز نکرده‌اید، برای دریافت اطلاعات با پشتیبانی تماس بگیرید.</p>
				<a class="artnovo-account-button artnovo-account-button-secondary" href="<?php echo esc_url( $support ); ?>">پشتیبانی این خرید</a>
			<?php endif; ?>
		</section>
		<?php echo $receipt; ?>
	</div>
	<?php
}

function render_received_steps( int $current, bool $ready = false ): void {
	?>
	<ol class="artnovo-received-progress" aria-label="مراحل خرید">
		<?php foreach ( [ 1 => 'ورود', 2 => 'پرداخت', 3 => 'دریافت اکانت' ] as $number => $label ) : ?>
			<li <?php if ( $number < $current || $ready ) : ?>data-complete="true"<?php endif; ?> <?php if ( $number === $current ) : ?>aria-current="step"<?php endif; ?>><?php echo esc_html( $label ); ?></li>
		<?php endforeach; ?>
	</ol>
	<?php
}

function render_received_receipt_review( \WC_Order $order, string $title, string $refresh, string $support, bool $show_receipt_tools ): void {
	?>
	<section class="artnovo-account-card artnovo-received-focus artnovo-receipt-review" aria-labelledby="artnovo-receipt-review-title">
		<div class="artnovo-transfer-intro" id="artnovo-received-status" data-state="receipt">
			<span class="artnovo-received-state-mark" aria-hidden="true">◷</span>
			<h1 id="artnovo-receipt-review-title"><?php echo esc_html( $title ); ?></h1>
			<p>پس از تأیید پرداخت، اکانت در بخش «اکانت‌های من» در دسترس خواهد بود.</p>
		</div>
		<?php wc_print_notices(); ?>
		<dl class="artnovo-receipt-review-reference">
			<dt>شمارهٔ پیگیری</dt>
			<dd><bdi><?php echo esc_html( \Artnovo\Core\display_digits( $order->get_order_number() ) ); ?></bdi></dd>
		</dl>
		<div class="artnovo-received-primary"><a class="artnovo-account-button" data-artnovo-received-primary href="<?php echo esc_url( $refresh ); ?>">بررسی وضعیت پرداخت</a></div>
	</section>
	<nav class="artnovo-received-links" aria-label="پیگیری پرداخت">
		<a href="<?php echo esc_url( $support ); ?>">پشتیبانی این خرید</a>
	</nav>
	<details class="artnovo-received-details woocommerce" <?php if ( $show_receipt_tools ) : ?>open<?php endif; ?>>
		<summary>رسید و جزئیات خرید</summary>
		<?php render_received_receipt( $order, review: true ); ?>
		<?php received_integrations( $order ); ?>
	</details>
	<?php
}

function received_before_thankyou( int $order_id ): void {
	$hook = 'woocommerce_before_thankyou';
	$detached = [];
	// The order ID is truthy for wc_print_notices($return), so a direct callback can clear notices without printing them.
	foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks ?? [] as $priority => $callbacks ) {
		$renderer = $callbacks['wc_print_notices'] ?? null;
		if ( $renderer && $renderer['accepted_args'] > 0 && remove_action( $hook, 'wc_print_notices', $priority ) ) {
			$detached[ $priority ] = $renderer['accepted_args'];
		}
	}
	try {
		do_action( $hook, $order_id );
	} finally {
		foreach ( $detached as $priority => $accepted_args ) {
			add_action( $hook, 'wc_print_notices', $priority, $accepted_args );
		}
	}
}

function render_received_page(): void {
	$order = received_order();
	if ( ! $order ) {
		?>
		<main id="content" class="artnovo-account artnovo-received" dir="rtl">
			<section class="artnovo-account-card"><h1>این پیوند خرید قابل مشاهده نیست</h1><p>با حساب صاحب خرید وارد شوید و این خرید را از بخش خریدهای حساب کاربری باز کنید.</p><a class="artnovo-account-button" href="<?php echo esc_url( wc_get_page_permalink( 'myaccount' ) ); ?>">رفتن به حساب کاربری</a></section>
		</main>
		<?php
		return;
	}
	// A gateway can print and clear queued errors before Core renders the receipt tools.
	$show_receipt_tools = WC()->session && array_filter( wc_get_notices( 'error' ),
		static fn( $notice ): bool => $order->get_id() === ( $notice['data']['artnovo_receipt_order'] ?? null ) );
	// Tracking a previous order must not clear a new selection with the same cart hash.
	if ( ! isset( $_GET['artnovo_status'] ) ) {
		$keep_cart = received_keeps_wizard_cart( $order );
		received_before_thankyou( $order->get_id() );
		if ( ! $keep_cart && WC()->session && (int) WC()->session->get( 'order_awaiting_payment' ) === $order->get_id() ) {
			WC()->session->__unset( 'order_awaiting_payment' );
		}
		if ( ! $keep_cart && WC()->cart && ! WC()->cart->is_empty() && $order->has_cart_hash( WC()->cart->get_cart_hash() ) ) {
			wc_empty_cart();
		}
	}
	$delivery = received_services( $order );
	$billing_email = $order->get_billing_email();
	$bank_payment = received_bank_payment( $order );
	$state = received_state( $order, $delivery, $bank_payment );
	$receipt_review = 'receipt' === $state['state'] && 'bacs' === $order->get_payment_method();
	$quick_transfer = ! empty( $state['transfer'] );
	$has_receipt = received_receipt_exists( $order );
	$snapshot = $order->get_meta( '_wpvpn_snapshot', true );
	$expected = is_array( $snapshot ) && class_exists( Orders::class ) ? Orders::snapshot_quantity( $snapshot ) : 1;
	$bank_resume = 'pending' === $state['state'] ? received_bank_resume_url( $order, $bank_payment ) : null;
	$projection = received_status_projection( $order, $state['state'], $delivery, $bank_resume );
	$ready_count = $projection['ready_count'];
	$has_services = $order->is_paid() && '' !== $delivery['html'] && ( null === $bank_payment || $ready_count > 0 )
		&& ! in_array( $state['state'], [ 'wallet_insufficient', 'wallet_pending', 'wallet_review' ], true );
	$multi = $expected > 1;
	$journey_step = $state['step'] >= 3 ? 3 : 2;
	$refresh = add_query_arg( 'artnovo_status', wp_generate_uuid4(), received_order_url( $order ) ) . '#artnovo-received-status';
	$support = add_query_arg( 'order', $order->get_id(), account_url( 'support' ) );
	$bank_phase = $bank_payment['phase'] ?? '';
	if ( null !== $bank_resume ) {
		$state['title'] = 'در انتظار انتقال به SanPay';
		$state['message'] = 'اگر صفحهٔ پرداخت باز نشد، پرداخت همین سفارش را ادامه دهید.';
	}
	$bank_retry = received_bank_retry( $order, $bank_payment ?? [] );
	$wallet_retry_blocker = received_wallet_retry_blocker( $order, $bank_payment );
	$poll_payment = in_array( $state['state'], [ 'wallet_insufficient', 'wallet_pending' ], true ) || ( 'open' === $bank_phase && 'pending' === $state['state'] )
		|| ( 'review' === $bank_phase && 'review' === $state['state'] )
		|| ( 'paid' === $bank_phase && in_array( $state['state'], [ 'paid_waiting_fulfillment', 'issuing', 'partial' ], true ) );
	$topup = 'wallet_insufficient' === $state['state'] ? received_wallet_topup_action() : null;
	$primary = $wallet_retry_blocker ? [ $wallet_retry_blocker->get_view_order_url(), 'پیگیری سفارش در انتظار' ] : match ( $state['state'] ) {
		'pending' => null !== $bank_resume || ( ( null === $bank_payment || 'none' === $bank_phase ) && $order->needs_payment() && ! in_array( $order->get_payment_method(), [ 'bacs', 'wpvpn_wallet' ], true ) )
			? [ $bank_resume ?? $order->get_checkout_payment_url(), 'ادامهٔ پرداخت همین سفارش' ] : [ $refresh, 'به‌روزرسانی وضعیت' ],
		'receipt', 'wallet_pending', 'paid_waiting_fulfillment', 'issuing', 'partial' => [ $refresh, 'به‌روزرسانی وضعیت' ],
		'wallet_insufficient' => $topup ? [ $topup['url'], $topup['name'] ] : [ $refresh, 'به‌روزرسانی وضعیت' ],
		'ready' => [ '#artnovo-received-services', 'دریافت لینک اتصال' ],
		'failed' => ( null === $bank_payment || $bank_retry ) && $order->needs_payment() && 'wpvpn_wallet' !== $order->get_payment_method()
			? [ $order->get_checkout_payment_url(), $bank_retry ? 'پرداخت مجدد همین سفارش' : 'ادامهٔ پرداخت همین خرید' ] : [ $support, 'پیگیری پرداخت با پشتیبانی' ],
		default => [ $support, 'پشتیبانی این خرید' ],
	};
	?>
		<main id="content" class="artnovo-account artnovo-received" dir="rtl" data-state="<?php echo esc_attr( $state['state'] ); ?>" data-artnovo-received-multi="<?php echo $multi ? '1' : '0'; ?>" <?php if ( $quick_transfer ) : ?>data-artnovo-quick-transfer<?php endif; ?>
			<?php if ( $poll_payment ) : ?>
				data-artnovo-payment-status-url="<?php echo esc_url( \WC_AJAX::get_endpoint( 'artnovo_received_payment_status' ) ); ?>"
				data-artnovo-payment-track-url="<?php echo esc_url( $refresh ); ?>"
				data-artnovo-payment-status-order="<?php echo esc_attr( (string) $order->get_id() ); ?>"
				data-artnovo-payment-status-key="<?php echo esc_attr( $order->get_order_key() ); ?>"
				data-artnovo-payment-status-nonce="<?php echo esc_attr( wp_create_nonce( 'artnovo_received_payment_status_' . $order->get_id() ) ); ?>"
				data-artnovo-payment-ready-count="<?php echo esc_attr( (string) $ready_count ); ?>"
				data-artnovo-payment-can-resume="<?php echo $projection['can_resume'] ? '1' : '0'; ?>"
				data-artnovo-payment-revision="<?php echo esc_attr( $projection['revision'] ); ?>"
			<?php endif; ?>>
		<header class="artnovo-received-header">
			<p class="artnovo-account-muted"><?php if ( $quick_transfer || $receipt_review ) : ?>پرداخت کارت‌به‌کارت<?php else : ?>خرید <bdi><?php echo esc_html( \Artnovo\Core\display_digits( $order->get_order_number() ) ); ?></bdi><?php endif; ?></p>
			<a href="<?php echo esc_url( account_url() ); ?>">اکانت‌های من</a>
		</header>
			<div class="artnovo-received-layout">
				<div class="artnovo-received-main">
					<?php if ( $receipt_review ) : ?>
						<?php render_received_receipt_review( $order, $state['title'], $refresh, $support, $show_receipt_tools ); ?>
					<?php elseif ( $quick_transfer ) : ?>
						<?php render_received_quick_transfer( $order, $support ); ?>
					<?php else : ?>
					<section class="artnovo-account-card artnovo-received-focus">
						<?php render_received_summary( $order ); ?>
						<?php render_received_steps( $journey_step, 'ready' === $state['state'] ); ?>
					<div class="artnovo-received-status" id="artnovo-received-status" data-state="<?php echo esc_attr( $state['state'] ); ?>">
						<span class="artnovo-received-state-mark" aria-hidden="true"><?php echo 'ready' === $state['state'] ? '✓' : '•'; ?></span>
						<div><h1><?php echo esc_html( \Artnovo\Core\display_digits( $state['title'] ) ); ?></h1><p><?php echo esc_html( $state['message'] ); ?></p></div>
					</div>
						<?php if ( $poll_payment ) : ?>
							<p data-artnovo-payment-poll-expired role="status" hidden>بررسی خودکار متوقف شد. برای دیدن نتیجهٔ تازه، وضعیت همین سفارش را دوباره بررسی کنید.</p>
							<p data-artnovo-payment-poll-denied role="alert" hidden>دسترسی به این سفارش نیاز به تأیید دوباره دارد. <a href="<?php echo esc_url( $refresh ); ?>">ورود دوباره و پیگیری همین خرید</a></p>
						<?php endif; ?>
						<?php if ( 'paid_waiting_fulfillment' !== $state['state'] ) : ?>
							<p class="artnovo-received-fact" data-artnovo-notice-permanent><?php echo esc_html( \Artnovo\Core\display_digits( in_array( $state['state'], [ 'issuing', 'partial', 'ready' ], true ) ? 'پرداخت تأیید شده است.' : ( 'receipt' === $state['state'] ? 'پرداخت در انتظار بررسی است.' : 'شمارهٔ پیگیری: ' . $order->get_order_number() ) ) ); ?></p>
						<?php endif; ?>
					<?php wc_print_notices(); ?>
						<?php if ( 0 === $ready_count ) : ?>
						<div class="artnovo-received-primary"><a class="artnovo-account-button" data-artnovo-received-primary <?php if ( $primary[0] === $bank_resume ) : ?>referrerpolicy="origin" <?php endif; ?>href="<?php echo esc_url( $primary[0] ); ?>"><?php echo esc_html( $primary[1] ); ?></a></div>
					<?php endif; ?>
					<?php if ( $has_services ) : ?>
							<?php if ( $multi && $ready_count > 0 ) : ?>
								<div class="artnovo-received-batch">
									<button type="button" class="artnovo-account-button" data-artnovo-copy-ready data-artnovo-received-primary hidden>کپی لینک‌های آماده · <?php echo esc_html( \Artnovo\Core\display_digits( number_format_i18n( $ready_count ) . ' از ' . number_format_i18n( $expected ) ) ); ?></button>
									<div data-artnovo-ready-fallback hidden><label for="artnovo-received-ready-links">لینک اکانت‌های آماده</label><textarea id="artnovo-received-ready-links" dir="ltr" readonly><?php echo esc_textarea( implode( "\n", $delivery['links'] ) ); ?></textarea></div>
									<p data-artnovo-copy-status role="status" hidden></p>
								</div>
							<?php endif; ?>
						<section id="artnovo-received-services" class="artnovo-received-services" aria-label="اکانت‌های این خرید"><?php echo $delivery['html']; ?></section>
					<?php endif; ?>
				</section>
				<?php endif; ?>
				<?php if ( ! $receipt_review ) : ?>
				<nav class="artnovo-received-links" aria-label="پیگیری و راهنمای خرید">
						<?php if ( $quick_transfer || $primary[0] !== $refresh || $ready_count > 0 ) : ?><a href="<?php echo esc_url( $refresh ); ?>"><?php echo 'partial' === $state['state'] ? 'بررسی باقی اکانت‌ها' : 'به‌روزرسانی وضعیت'; ?></a><?php endif; ?>
					<?php if ( ! $quick_transfer ) : ?><a href="<?php echo esc_url( account_url( 'help' ) ); ?>">راهنمای اتصال</a><?php endif; ?>
					<?php if ( $primary[0] !== $support ) : ?><a href="<?php echo esc_url( $support ); ?>">پشتیبانی این خرید</a><?php endif; ?>
				</nav>
				<?php if ( ! $order->is_paid() && in_array( $bank_phase, [ 'open', 'review', 'failed_final' ], true )
					&& in_array( $state['state'], [ 'pending', 'review', 'failed' ], true ) ) : ?>
					<a href="<?php echo esc_url( home_url( '/#artnovo-categories' ) ); ?>">مشاهدهٔ پلن‌ها</a>
				<?php endif; ?>
				<details class="artnovo-received-details woocommerce"><summary>جزئیات خرید و فاکتور</summary>
					<dl><dt>شمارهٔ پیگیری</dt><dd><bdi><?php echo esc_html( \Artnovo\Core\display_digits( $order->get_order_number() ) ); ?></bdi></dd>
						<dt>روش پرداخت</dt><dd><?php echo esc_html( \Artnovo\Core\display_digits( $order->get_payment_method_title() ) ); ?></dd>
						<?php if ( is_email( $billing_email ) ) : ?><dt>ایمیل خرید</dt><dd dir="ltr"><?php echo esc_html( $billing_email ); ?></dd><?php endif; ?>
						<?php if ( $order->get_date_created() ) : ?><dt>تاریخ خرید</dt><dd><?php echo esc_html( \Artnovo\Core\display_digits( wc_format_datetime( $order->get_date_created() ) ) ); ?></dd><?php endif; ?>
					</dl>
					<?php if ( $has_receipt && 'pending' !== $state['state'] ) : ?><?php render_received_receipt( $order ); ?><?php endif; ?>
					<?php received_integrations( $order, $bank_payment, $state['state'] ); ?>
				</details>
					<?php endif; ?>
			</div>
		</div>
	</main>
	<?php
}
