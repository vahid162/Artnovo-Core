<?php

namespace Artnovo\OrderContact;

use Artnovo\Core;

defined( 'ABSPATH' ) || exit;

add_action( 'woocommerce_admin_order_data_after_order_details', __NAMESPACE__ . '\\render_admin_order_contact' );

function render_admin_order_contact( \WC_Order $order ): void {
	$order_id = $order->get_id();
	$customer_id = $order->get_customer_id( 'edit' );
	if ( ! $order_id || ! $customer_id || ! is_admin() || ! current_user_can( 'edit_shop_order', $order_id )
		|| ! Core\is_service_order( $order ) ) {
		return;
	}
	$customer = get_userdata( $customer_id );
	if ( ! $customer || ( is_multisite() && ! is_user_member_of_blog( $customer_id ) ) ) {
		return;
	}

	$profile_url = get_edit_user_link( $customer_id );
	$phone = $order->get_billing_phone( 'edit' );
	$email = $order->get_billing_email( 'edit' );
	$current = '' === $phone || '' === $email ? profile_contact( $customer_id ) : [ 'phone' => '', 'email' => '' ];
	$current_phone = '' === $phone ? $current['phone'] : '';
	$current_email = '' === $email ? $current['email'] : '';
	?>
	<div class="artnovo-order-customer">
		<p>
			<strong>نام کاربری فعلی حساب</strong> <bdi><?php echo esc_html( $customer->user_login ); ?></bdi>
			<?php if ( $profile_url ) : ?>
				<a href="<?php echo esc_url( $profile_url ); ?>">پروفایل خریدار</a>
			<?php endif; ?>
		</p>
		<h4>اطلاعات ثبت‌شده روی سفارش</h4>
		<p><strong>موبایل</strong> <bdi><?php echo esc_html( '' !== $phone ? $phone : '—' ); ?></bdi></p>
		<p><strong>ایمیل</strong> <bdi><?php echo esc_html( '' !== $email ? $email : '—' ); ?></bdi></p>
		<?php if ( '' !== $current_phone || '' !== $current_email ) : ?>
			<h4>اطلاعات فعلی حساب</h4>
			<?php if ( '' !== $current_phone ) : ?>
				<p><strong>موبایل</strong> <bdi><?php echo esc_html( $current_phone ); ?></bdi></p>
			<?php endif; ?>
			<?php if ( '' !== $current_email ) : ?>
				<p><strong>ایمیل</strong> <bdi><?php echo esc_html( $current_email ); ?></bdi></p>
			<?php endif; ?>
		<?php endif; ?>
	</div>
	<?php
}
