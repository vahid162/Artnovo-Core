<?php

namespace Artnovo\OrderContact;

use Artnovo\PlanCheckout;
use Pinova\Services\UserService;

defined( 'ABSPATH' ) || exit;

const EMPTY_EMAIL_META = '_artnovo_order_empty_email';

/** Use the account's actual email and Pinova's normalized mobile. */
function profile_contact( int $customer_id ): array {
	$user = $customer_id > 0 ? get_userdata( $customer_id ) : false;
	if ( ! $user ) {
		return [ 'phone' => '', 'email' => '' ];
	}
	$phone = is_callable( [ UserService::class, 'get_mobile' ] ) ? UserService::get_mobile( $customer_id ) : null;
	return [
		'phone' => $phone ?? '',
		'email' => is_email( $user->user_email ) ? sanitize_email( $user->user_email ) : '',
	];
}

/** Keep the order's own billing fields through all saves in the same payment retry. */
function keep_contact_on_retry( \WC_Order $order ): void {
	$order_id = $order->get_id();
	$owner = (int) $order->get_base_data()['customer_id'];
	if ( ! $order_id || $owner < 1 || get_current_user_id() !== $owner ) {
		return;
	}

	$restore = static function ( \WC_Order $saving ) use ( $order_id, $owner ): void {
		if ( $order_id !== $saving->get_id() ) {
			return;
		}
		$stored = $saving->get_base_data();
		if ( $owner === (int) $stored['customer_id'] ) {
			// WooCommerce imports request data and can fill a blank email before this save hook.
			$saving->set_billing_phone( $stored['billing']['phone'] );
			$saving->set_billing_email( $stored['billing']['email'] );
		}
	};
	add_action( 'woocommerce_before_order_object_save', $restore, PHP_INT_MAX );
}

add_action( 'woocommerce_checkout_create_order', static function ( \WC_Order $order ): void {
	$customer_id = $order->get_customer_id( 'edit' );
	if ( $customer_id < 1 || get_current_user_id() !== $customer_id || ! PlanCheckout\wizard_email_checkout() ) {
		return;
	}
	if ( $order->get_id() ) {
		keep_contact_on_retry( $order );
		return;
	}

	$contact = profile_contact( $customer_id );
	if ( '' === $order->get_billing_phone( 'edit' ) ) {
		$order->set_billing_phone( $contact['phone'] );
	}
	if ( '' === $order->get_billing_email( 'edit' ) ) {
		$order->set_billing_email( $contact['email'] );
	}
	if ( '' === $order->get_billing_email( 'edit' ) ) {
		$order->update_meta_data( EMPTY_EMAIL_META, '1' );
	}
}, 20 );

add_action( 'woocommerce_before_pay_action', static function ( \WC_Order $order ): void {
	if ( \Artnovo\Core\is_service_order( $order ) ) {
		keep_contact_on_retry( $order );
	}
}, 20 );

// The native Store API requires an explicitly submitted billing address before paying an existing order.
add_action( 'woocommerce_store_api_checkout_update_customer_from_request', static function ( \WC_Customer $customer, \WP_REST_Request $request ): void {
	$order_id = PlanCheckout\store_order_payment_id( $request );
	$billing = $request->get_param( 'billing_address' );
	$email = $billing['email'] ?? '';
	if ( ! $order_id || ! is_string( $email ) || ! is_email( $email ) ) {
		return;
	}
	$allow = static function ( \WC_Order $order ) use ( $order_id, $email ): void {
		if ( $order_id === $order->get_id() && $order->get_customer_id( 'edit' ) === get_current_user_id()
			&& get_current_user_id() > 0 && sanitize_email( $email ) === $order->get_billing_email( 'edit' ) ) {
			$order->delete_meta_data( EMPTY_EMAIL_META );
		}
	};
	$clear = static function ( $response, array $handler, \WP_REST_Request $finished ) use ( $request, $allow, &$clear ) {
		if ( $finished === $request ) {
			remove_action( 'woocommerce_before_order_object_save', $allow, 5 );
			remove_filter( 'rest_request_after_callbacks', $clear, 10 );
		}
		return $response;
	};
	add_action( 'woocommerce_before_order_object_save', $allow, 5 );
	add_filter( 'rest_request_after_callbacks', $clear, 10, 3 );
}, 20, 2 );

// Keep a blank purchase-time email on later status saves, when WooCommerce would copy today's profile email.
add_action( 'woocommerce_before_order_object_save', static function ( \WC_Order $order ): void {
	$email = $order->get_changes()['billing_email'] ?? '';
	if ( ! $order->get_id() || '' === $email || '1' !== $order->get_meta( EMPTY_EMAIL_META, true, 'edit' )
		|| '' !== $order->get_base_data()['billing']['email'] ) {
		return;
	}
	// Accept an explicit email entered through the native order editor.
	$edited = $_POST['_billing_email'] ?? null;
	if ( doing_action( 'woocommerce_process_shop_order_meta' ) && is_string( $edited )
		&& $email === sanitize_email( wp_unslash( $edited ) ) && current_user_can( 'edit_shop_order', $order->get_id() ) ) {
		$order->delete_meta_data( EMPTY_EMAIL_META );
		return;
	}
	$user = $order->get_user();
	if ( $user && $email === sanitize_email( $user->user_email ) ) {
		$order->set_billing_email( '' );
	}
} );

add_filter( 'woocommerce_rest_pre_insert_shop_order_object', static function ( \WC_Order $order, \WP_REST_Request $request ): \WC_Order {
	$billing = $request->get_param( 'billing' );
	if ( is_array( $billing ) && ! empty( $billing['email'] ) && '' !== $order->get_billing_email( 'edit' )
		&& $order->get_id() && current_user_can( 'edit_shop_order', $order->get_id() ) ) {
		$order->delete_meta_data( EMPTY_EMAIL_META );
	}
	return $order;
}, 10, 2 );
