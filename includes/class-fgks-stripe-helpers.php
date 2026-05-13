<?php
/**
 * Stripe decline / failure metadata helpers.
 *
 * @package FED_Group_Klaviyo_Subscriptions
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolves human-readable failure details from order meta (Stripe / WooCommerce Stripe).
 */
class FGKS_Stripe_Helpers {

	/**
	 * @param WC_Order $order Order linked to the failed payment.
	 * @return array{ failure_reason: string, failure_code: string|null }
	 */
	public function get_failure_details_from_order( WC_Order $order ) {
		$details = array(
			'failure_reason' => __( 'Payment failed', 'fed-group-klaviyo-subscriptions' ),
			'failure_code'   => null,
		);

		$codes = array(
			$order->get_meta( '_stripe_decline_code', true ),
			$order->get_meta( '_wc_stripe_decline_code', true ),
			$order->get_meta( '_payment_intent_last_payment_error_code', true ),
		);

		$messages = array(
			$order->get_meta( '_stripe_decline_message', true ),
			$order->get_meta( '_wc_stripe_decline_message', true ),
			$order->get_meta( '_payment_intent_last_payment_error_message', true ),
		);

		foreach ( $codes as $code ) {
			if ( $code ) {
				$details['failure_code']   = sanitize_text_field( (string) $code );
				$details['failure_reason'] = $this->map_decline_code( $code );
				return $details;
			}
		}

		foreach ( $messages as $msg ) {
			if ( $msg ) {
				$details['failure_reason'] = sanitize_text_field( (string) $msg );
				return $details;
			}
		}

		return $details;
	}

	/**
	 * @param string $code Decline / error code.
	 * @return string Human-readable reason.
	 */
	public function map_decline_code( $code ) {
		$map = array(
			'insufficient_funds'   => 'Insufficient Funds',
			'expired_card'         => 'Expired Card',
			'incorrect_cvc'        => 'Incorrect CVC',
			'incorrect_number'     => 'Incorrect Card Number',
			'incorrect_zip'        => 'Incorrect Billing Postcode',
			'processing_error'     => 'Processing Error',
			'generic_decline'      => 'Card Declined',
			'do_not_honor'         => 'Card Declined',
			'invalid_expiry_month' => 'Invalid Expiry Month',
			'invalid_expiry_year'  => 'Invalid Expiry Year',
			'invalid_number'       => 'Invalid Card Number',
		);

		if ( isset( $map[ $code ] ) ) {
			return $map[ $code ];
		}

		return ucwords( str_replace( '_', ' ', (string) $code ) );
	}
}
