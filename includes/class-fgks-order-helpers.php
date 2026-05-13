<?php
/**
 * Order and subscription profile helpers.
 *
 * @package FED_Group_Klaviyo_Subscriptions
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds Klaviyo profile payloads from WooCommerce data.
 */
class FGKS_Order_Helpers {

	/**
	 * @param WC_Order $order Order.
	 * @return array Klaviyo profile attributes.
	 */
	public function get_profile_from_order( WC_Order $order ) {
		$profile = array( 'email' => $order->get_billing_email() );

		if ( $order->get_billing_first_name() ) {
			$profile['first_name'] = $order->get_billing_first_name();
		}

		if ( $order->get_billing_last_name() ) {
			$profile['last_name'] = $order->get_billing_last_name();
		}

		if ( $order->get_billing_phone() ) {
			$profile['phone_number'] = $this->normalize_phone( $order->get_billing_phone() );
		}

		return $profile;
	}

	/**
	 * @param WC_Subscription|object $subscription Subscription object.
	 */
	public function get_profile_from_subscription( $subscription ) {
		if ( ! is_object( $subscription ) || ! method_exists( $subscription, 'get_last_order' ) ) {
			return array( 'email' => '' );
		}
		$order = $subscription->get_last_order( 'all' );
		if ( $order instanceof WC_Order ) {
			return $this->get_profile_from_order( $order );
		}

		$profile = array( 'email' => $subscription->get_billing_email() );

		if ( $subscription->get_billing_first_name() ) {
			$profile['first_name'] = $subscription->get_billing_first_name();
		}

		if ( $subscription->get_billing_last_name() ) {
			$profile['last_name'] = $subscription->get_billing_last_name();
		}

		if ( $subscription->get_billing_phone() ) {
			$profile['phone_number'] = $this->normalize_phone( $subscription->get_billing_phone() );
		}

		return $profile;
	}

	/**
	 * @param WC_Order $order Order.
	 * @return string Payment / recovery URL.
	 */
	public function get_recovery_url( WC_Order $order ) {
		return $order->get_checkout_payment_url();
	}

	/**
	 * True when the customer has no other processing or completed orders (excluding this order).
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public function is_first_paid_order( WC_Order $order ) {
		$email = $order->get_billing_email();
		if ( ! is_email( $email ) ) {
			return true;
		}

		$orders = wc_get_orders(
			array(
				'billing_email' => $email,
				'limit'         => 2,
				'exclude'       => array( $order->get_id() ),
				'status'        => array( 'wc-processing', 'wc-completed' ),
				'return'        => 'ids',
			)
		);

		return empty( $orders );
	}

	/**
	 * @param string $phone Raw phone.
	 * @return string
	 */
	public function normalize_phone( $phone ) {
		$phone = preg_replace( '/\s+/', '', (string) $phone );
		return $phone;
	}
}
