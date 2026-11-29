<?php
// Use the cart fixture's read-only SQL, mail and HTTP guards with native Woo objects.
add_filter( 'pre_option_woocommerce_enable_coupons', static fn() => 'yes' );
require __DIR__ . '/verify.php';

$query = new WP_Query();
$query->is_page = true;
$query->queried_object = get_post( \Artnovo\HomeOrderUI\Wizard\PAGE_ID );
$query->queried_object_id = \Artnovo\HomeOrderUI\Wizard\PAGE_ID;
$GLOBALS['wp_query'] = $query;
$GLOBALS['wp']->query_vars = [];
$_GET = [ 'artnovo_plan' => '25' ];

$fixture_user = static function ( int $id, string $login, string $email ): void {
	wp_cache_set( $id, (object) [
		'ID' => $id, 'user_login' => $login, 'user_email' => $email,
		'display_name' => 'In-memory order contact', 'user_nicename' => 'fixture-contact',
	], 'users' );
	$GLOBALS['current_user'] = new WP_User( $id );
};
$save_in_memory = static function ( WC_Order $order ): void {
	// WC_Order::save first fills an absent email and then calls this data hook.
	( new ReflectionMethod( WC_Order::class, 'maybe_set_user_billing_email' ) )->invoke( $order );
	do_action( 'woocommerce_before_order_object_save', $order, $order->get_data_store() );
	$order->apply_changes();
	do_action( 'woocommerce_after_order_object_save', $order, $order->get_data_store() );
};
$checkout = static function ( WC_Order $order )use ( $save_in_memory ): void {
	$_POST = [
		'artnovo_wizard_cart' => '25:1',
		'woocommerce-process-checkout-nonce' => wp_create_nonce( 'woocommerce-process_checkout' ),
		'payment_method' => 'bacs',
		'billing_email' => 'untrusted@example.invalid',
		'billing_phone' => '09129999999',
	];
	$data = WC()->checkout()->get_posted_data();
	foreach ( [ 'billing_email', 'billing_phone' ] as $field ) {
		if ( isset( $data[ $field ] ) ) {
			$order->{"set_$field"}( $data[ $field ] );
		}
	}
	$order->set_created_via( 'checkout' );
	do_action( 'woocommerce_checkout_create_order', $order, $data );

	$save_in_memory( $order );
};
$contact_matches = static function ( WC_Order $order, string $email, string $phone ): bool {
	$value = $order->get_billing_phone( 'edit' );
	$number = '' === $value ? null : new \Pinova\Objects\Mobile( $value );
	$normalized = $number?->is_valid() ? $number->get_formatted() : '';
	return ( '' === $phone ? '' === $value : $phone === $normalized )
		&& $email === $order->get_billing_email( 'edit' );
};

$cases = [
	[ 'mobile-only', 2147000001, '989120000001', '', '+989120000001' ],
	[ 'email-only', 2147000002, 'fixture-email-contact', 'email-contact@example.invalid', '' ],
	[ 'both contacts', 2147000003, '989120000003', 'both-contact@example.invalid', '+989120000003' ],
];
foreach ( $cases as [ $name, $id, $login, $email, $phone ] ) {
	if ( get_user_by( 'id', $id ) ) {
		WP_CLI::error( 'The synthetic user identity is allocated.' );
	}
	$fixture_user( $id, $login, $email );
	$seed( 25 );
	$check( "$name opens the synthetic plan", ! is_wp_error( $prepare( 25 ) ) );
	WC()->session->set( \Artnovo\PlanCheckout\WIZARD_DRAFT, [
		'product' => 25, 'quantity' => 1, 'expires' => time() + 600,
		'revision' => hash( 'sha256', 'fixture-contact-selection' ),
	] );
	$order = new WC_Order();
	$order->set_customer_id( $id );
	$checkout( $order );
	$check( "$name keeps the authenticated owner and snapshots their order contacts", $id === $order->get_customer_id()
		&& $contact_matches( $order, $email, $phone ) );

	$order->set_id( $id );
	$fixture_user( $id, '989120000090', 'changed-contact@example.invalid' );
	$save_in_memory( $order );
	$check( "$name keeps purchase contacts on an ordinary save after a profile edit", $contact_matches( $order, $email, $phone ) );
	$checkout( $order );
	$check( "$name keeps the original contact values on checkout reuse", $contact_matches( $order, $email, $phone ) );
}

WC()->session->set( \Artnovo\PlanCheckout\WIZARD_DRAFT, null );
$_POST = [];
$other = new WC_Order();
$other->set_customer_id( get_current_user_id() );
do_action( 'woocommerce_checkout_create_order', $other, [] );
$check( 'non-wizard checkout gets no Core contact snapshot', '' === $other->get_billing_phone( 'edit' ) );

$old = new WC_Order();
$old->set_id( 2147000003 );
$old->set_customer_id( 2147000003 );
$old->update_meta_data( '_wpvpn_snapshot', [ 'fixture' => true ] );
$old->apply_changes();
$render = static function ( WC_Order $order ): string {
	ob_start();
	try {
		do_action( 'woocommerce_admin_order_data_after_order_details', $order );
		return (string) ob_get_contents();
	} finally {
		ob_end_clean();
	}
};
require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
require_once ABSPATH . 'wp-admin/includes/screen.php';
$GLOBALS['current_screen'] = WP_Screen::get( 'woocommerce_page_wc-orders' );
$may_edit = false;
$authorize = static function ( array $caps, string $cap ) use ( &$may_edit ): array {
	return in_array( $cap, [ 'edit_post', 'edit_shop_order', 'edit_user' ], true ) ? [ $may_edit ? 'exist' : 'do_not_allow' ] : $caps;
};
add_filter( 'map_meta_cap', $authorize, PHP_INT_MAX, 2 );
try {
	$check( 'unauthorized admin view does not render buyer contacts', '' === $render( $old ) );
	$may_edit = true;
	$markup = $render( $old );
	$check( 'authorized admin sees the linked username, profile and clearly marked current contacts', str_contains( $markup, '989120000090' )
		&& str_contains( $markup, 'پروفایل خریدار' ) && str_contains( $markup, 'اطلاعات فعلی حساب' )
		&& str_contains( $markup, 'changed-contact@example.invalid' ) );
	$check( 'rendering current contacts does not write to the order', [] === $old->get_changes() && $contact_matches( $old, '', '' ) );
	$order->update_meta_data( '_wpvpn_snapshot', [ 'fixture' => true ] );
	$saved_markup = $render( $order );
	$check( 'saved contacts keep priority when the profile has since changed', str_contains( $saved_markup, 'both-contact@example.invalid' )
		&& ! str_contains( $saved_markup, 'changed-contact@example.invalid' ) && ! str_contains( $saved_markup, 'اطلاعات فعلی حساب' ) );
	unset( $GLOBALS['current_screen'] );
	$check( 'admin contact block never renders on a storefront request', '' === $render( $old ) );
} finally {
	remove_filter( 'map_meta_cap', $authorize, PHP_INT_MAX );
}

if ( $failures ) {
	WP_CLI::error( $failures . ' isolated order-contact checks failed.' );
}
WP_CLI::success( 'Native order-contact creation, reuse and admin display verified.' );
