<?php
/**
 * WooCommerce Subscriptions hook wiring.
 *
 * @package FED_Group_Klaviyo_Subscriptions
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers subscription lifecycle hooks and sends Klaviyo payloads.
 */
class FGKS_Subscription_Hooks {

	/**
	 * @var FGKS_Klaviyo_Client
	 */
	protected $klaviyo;

	/**
	 * @var FGKS_Order_Helpers
	 */
	protected $orders;

	/**
	 * @var FGKS_Stripe_Helpers
	 */
	protected $stripe;

	/**
	 * @param FGKS_Klaviyo_Client   $klaviyo Klaviyo client.
	 * @param FGKS_Order_Helpers    $orders  Order helpers.
	 * @param FGKS_Stripe_Helpers   $stripe  Stripe helpers.
	 */
	public function __construct( $klaviyo, $orders, $stripe ) {
		$this->klaviyo = $klaviyo;
		$this->orders  = $orders;
		$this->stripe  = $stripe;

		add_action( 'woocommerce_subscription_pre_update_status', array( $this, 'capture_pre_cancel_status' ), 10, 3 );

		add_action( 'woocommerce_subscription_payment_failed', array( $this, 'handle_payment_failed' ), 10, 2 );
		add_action( 'woocommerce_subscription_status_cancelled', array( $this, 'handle_subscription_cancelled' ), 10, 1 );
		add_action( 'woocommerce_subscription_status_updated', array( $this, 'handle_subscription_status_updated' ), 10, 3 );

		add_action( 'getfed_subscription_skipped', array( $this, 'handle_subscription_skipped' ), 10, 4 );
		add_action( 'fgks_send_delayed_subscription_skipped', array( $this, 'process_delayed_subscription_skipped' ), 10, 1 );
	}

	/**
	 * Stores the pre-cancel status so {@see handle_subscription_cancelled} can send `previous_status`
	 * (WCS fires `woocommerce_subscription_status_cancelled` before `woocommerce_subscription_status_updated`).
	 *
	 * @param string           $old_status   Old status slug.
	 * @param string           $new_status   New status slug.
	 * @param WC_Subscription|object $subscription Subscription.
	 */
	public function capture_pre_cancel_status( $old_status, $new_status, $subscription ) {
		if ( ! $subscription instanceof WC_Subscription ) {
			return;
		}

		if ( 'cancelled' === $new_status && $old_status !== $new_status ) {
			$subscription->update_meta_data( '_fgks_cancel_previous_status', $old_status );
		}
	}

	/**
	 * @param WC_Subscription $subscription Subscription.
	 * @param string          $new_status   Status after failed payment (e.g. on-hold).
	 */
	public function handle_payment_failed( $subscription, $new_status ) {
		if ( ! $subscription instanceof WC_Subscription ) {
			return;
		}

		$order = $subscription->get_last_order( 'all' );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$stripe  = $this->stripe->get_failure_details_from_order( $order );
		$mod_ts  = $order->get_date_modified() ? $order->get_date_modified()->getTimestamp() : time();
		$failure = $stripe['failure_code'] ? (string) $stripe['failure_code'] : '';
		$hash    = md5( (string) $subscription->get_id() . '|' . (string) $order->get_id() . '|' . $failure . '|' . (string) $mod_ts );

		if ( $order->get_meta( '_fgks_last_payment_failed_hash' ) === $hash ) {
			return;
		}

		$profile  = $this->orders->get_profile_from_order( $order );
		$currency = $order->get_currency();
		$value    = (float) $order->get_total();
		$norm     = $this->normalize_status( $new_status );

		$profile['properties'] = array( 'subscription_status' => $norm );

		$properties = array(
			'event_source'         => 'woocommerce',
			'store'                => apply_filters( 'fgks_klaviyo_store_name', 'Get Fed' ),
			'subscription_id'      => (string) $subscription->get_id(),
			'order_id'             => (string) $order->get_id(),
			'order_number'         => $order->get_order_number(),
			'amount'               => $value,
			'currency'             => $currency,
			'failure_reason'       => $stripe['failure_reason'],
			'failure_code'         => $stripe['failure_code'],
			'is_first_order'       => $this->orders->is_first_paid_order( $order ),
			'recovery_url'         => $this->orders->get_recovery_url( $order ),
			'subscription_status'  => $norm,
		);

		$ok = $this->klaviyo->send_event(
			'Payment Failed',
			$profile,
			$properties,
			current_time( 'timestamp', true ),
			$value,
			$currency
		);

		if ( $ok ) {
			$order->update_meta_data( '_fgks_last_payment_failed_hash', $hash );
			$order->save();
		}
	}

	/**
	 * @param WC_Subscription $subscription Subscription.
	 */
	public function handle_subscription_cancelled( $subscription ) {
		if ( ! $subscription instanceof WC_Subscription ) {
			return;
		}

		if ( $subscription->get_meta( '_fgks_cancelled_sent' ) ) {
			return;
		}

		$profile = $this->orders->get_profile_from_subscription( $subscription );
		if ( empty( $profile['email'] ) || ! is_email( $profile['email'] ) ) {
			return;
		}

		$profile['properties'] = array( 'subscription_status' => 'cancelled' );

		$now_iso = gmdate( 'c' );

		$previous = (string) $subscription->get_meta( '_fgks_cancel_previous_status', true );

		$properties = array(
			'event_source'        => 'woocommerce',
			'store'               => apply_filters( 'fgks_klaviyo_store_name', 'Get Fed' ),
			'subscription_id'     => (string) $subscription->get_id(),
			'cancelled_at'        => $now_iso,
			'previous_status'     => '' !== $previous ? $previous : 'unknown',
			'subscription_status' => 'cancelled',
		);

		$ok = $this->klaviyo->send_event(
			'Subscription Cancelled',
			$profile,
			$properties,
			current_time( 'timestamp', true )
		);

		if ( $ok ) {
			$subscription->delete_meta_data( '_fgks_cancel_previous_status' );
			$subscription->update_meta_data( '_fgks_cancelled_sent', '1' );
			$subscription->save();
		}
	}

	/**
	 * @param WC_Subscription $subscription Subscription.
	 * @param string          $new_status   New status slug.
	 * @param string          $old_status   Old status slug.
	 */
	public function handle_subscription_status_updated( $subscription, $new_status, $old_status ) {
		if ( ! $subscription instanceof WC_Subscription ) {
			return;
		}

		$profile = $this->orders->get_profile_from_subscription( $subscription );
		if ( empty( $profile['email'] ) || ! is_email( $profile['email'] ) ) {
			return;
		}

		$profile['properties'] = array(
			'subscription_status' => $this->normalize_status( $new_status ),
		);

		$this->klaviyo->upsert_profile( $profile );
	}

	/**
	 * Schedules a delayed Klaviyo skip event so the skipping-reason modal can be submitted first.
	 *
	 * @param int|string $subscription_id           Subscription ID.
	 * @param string     $customer_email            Customer email.
	 * @param string     $skip_reason               Optional reason already known at skip time.
	 * @param string     $meal_delivery_unique_id   Delivery row ID (for skipping-reason CPT lookup).
	 */
	public function handle_subscription_skipped( $subscription_id, $customer_email, $skip_reason = '', $meal_delivery_unique_id = '' ) {
		$subscription_id = (int) $subscription_id;
		if ( ! is_email( $customer_email ) ) {
			return;
		}

		$skip_date   = wp_date( 'Y-m-d' );
		$dedup_key   = md5( (string) $subscription_id . '|' . $skip_date );
		$subscription = wcs_get_subscription( $subscription_id );

		if ( $this->is_skip_dedupe_enabled() && $subscription instanceof WC_Subscription && $subscription->get_meta( '_fgks_last_skip_dedup_key' ) === $dedup_key ) {
			return;
		}

		$this->schedule_subscription_skipped_send(
			$subscription_id,
			$customer_email,
			$meal_delivery_unique_id,
			$skip_reason
		);
	}

	/**
	 * Sends the Subscription Skipped event after the delay (Action Scheduler or WP-Cron).
	 *
	 * @param int $subscription_id Subscription ID.
	 */
	public function process_delayed_subscription_skipped( $subscription_id ) {
		$subscription_id = (int) $subscription_id;
		$subscription    = wcs_get_subscription( $subscription_id );

		if ( ! $subscription instanceof WC_Subscription ) {
			return;
		}

		$skip_date = wp_date( 'Y-m-d' );
		$dedup_key = md5( (string) $subscription_id . '|' . $skip_date );

		if ( $this->is_skip_dedupe_enabled() && $subscription->get_meta( '_fgks_last_skip_dedup_key' ) === $dedup_key ) {
			$this->clear_pending_skip_meta( $subscription );
			$subscription->save();
			return;
		}

		$profile = $this->orders->get_profile_from_subscription( $subscription );
		if ( empty( $profile['email'] ) || ! is_email( $profile['email'] ) ) {
			return;
		}

		$delivery_id = (string) $subscription->get_meta( '_fgks_pending_skip_delivery_id', true );
		$hint        = (string) $subscription->get_meta( '_fgks_pending_skip_reason_hint', true );
		$this->clear_pending_skip_meta( $subscription );

		$skip_reason = $this->resolve_skip_reason( $hint, $subscription_id, $delivery_id );
		$status_norm = $this->normalize_status( $subscription->get_status() );

		$profile['properties'] = array( 'subscription_status' => $status_norm );

		$properties = array(
			'event_source'           => 'woocommerce',
			'store'                  => apply_filters( 'fgks_klaviyo_store_name', 'Get Fed' ),
			'subscription_id'        => (string) $subscription_id,
			'skip_date'              => $skip_date,
			'skip_reason'            => $skip_reason,
			'skip_reason_normalized' => $this->normalize_skip_reason( $skip_reason ),
			'subscription_status'    => $status_norm,
		);

		$ok = $this->klaviyo->send_event(
			'Subscription Skipped',
			$profile,
			$properties,
			current_time( 'timestamp', true )
		);

		if ( $ok && $this->is_skip_dedupe_enabled() ) {
			$subscription->update_meta_data( '_fgks_last_skip_dedup_key', $dedup_key );
			$subscription->save();
		}
	}

	/**
	 * Whether to limit Subscription Skipped to one successful send per subscription per day.
	 *
	 * @return bool
	 */
	protected function is_skip_dedupe_enabled() {
		/**
		 * Enable once-per-day skip deduplication per subscription.
		 *
		 * @param bool $enabled Default true.
		 */
		return (bool) apply_filters( 'fgks_skip_dedupe_enabled', true );
	}

	/**
	 * @param int    $subscription_id           Subscription ID.
	 * @param string $customer_email            Customer email (unused; kept for call-site compatibility).
	 * @param string $meal_delivery_unique_id   Delivery row ID.
	 * @param string $skip_reason_hint          Reason if already known when skip was saved.
	 */
	protected function schedule_subscription_skipped_send( $subscription_id, $customer_email, $meal_delivery_unique_id, $skip_reason_hint = '' ) {
		unset( $customer_email );

		$subscription_id = (int) $subscription_id;
		$delay           = max( 0, (int) apply_filters( 'fgks_skip_klaviyo_delay_seconds', 60 ) );

		$this->cancel_pending_skip_send( $subscription_id );

		$subscription = wcs_get_subscription( $subscription_id );
		if ( $subscription instanceof WC_Subscription ) {
			$subscription->update_meta_data( '_fgks_pending_skip_delivery_id', (string) $meal_delivery_unique_id );
			if ( '' !== trim( (string) $skip_reason_hint ) ) {
				$subscription->update_meta_data( '_fgks_pending_skip_reason_hint', (string) $skip_reason_hint );
			} else {
				$subscription->delete_meta_data( '_fgks_pending_skip_reason_hint' );
			}
			$subscription->save();
		}

		if ( 0 === $delay ) {
			$this->process_delayed_subscription_skipped( $subscription_id );
			return;
		}

		$when = time() + $delay;
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( $when, 'fgks_send_delayed_subscription_skipped', array( $subscription_id ), 'fgks' );
			return;
		}

		wp_schedule_single_event( $when, 'fgks_send_delayed_subscription_skipped', array( $subscription_id ) );
	}

	/**
	 * @param int $subscription_id Subscription ID.
	 */
	protected function cancel_pending_skip_send( $subscription_id ) {
		$subscription_id = (int) $subscription_id;
		$args            = array( $subscription_id );

		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'fgks_send_delayed_subscription_skipped', $args, 'fgks' );
			return;
		}

		while ( wp_next_scheduled( 'fgks_send_delayed_subscription_skipped', $args ) ) {
			wp_unschedule_event( wp_next_scheduled( 'fgks_send_delayed_subscription_skipped', $args ), 'fgks_send_delayed_subscription_skipped', $args );
		}
	}

	/**
	 * @param WC_Subscription $subscription Subscription.
	 */
	protected function clear_pending_skip_meta( WC_Subscription $subscription ) {
		$subscription->delete_meta_data( '_fgks_pending_skip_delivery_id' );
		$subscription->delete_meta_data( '_fgks_pending_skip_reason_hint' );
	}

	/**
	 * @param string $hint                      Reason passed at skip time, if any.
	 * @param int    $subscription_id           Subscription ID.
	 * @param string $meal_delivery_unique_id   Delivery row ID.
	 * @return string
	 */
	protected function resolve_skip_reason( $hint, $subscription_id, $meal_delivery_unique_id ) {
		$reason = trim( (string) $hint );
		if ( '' === $reason ) {
			$reason = $this->lookup_skip_reason_from_cpt( $subscription_id, $meal_delivery_unique_id );
		}

		/**
		 * Filter skip reason text before it is sent to Klaviyo.
		 *
		 * @param string $reason                    Resolved reason.
		 * @param int    $subscription_id           Subscription ID.
		 * @param string $meal_delivery_unique_id   Delivery row ID.
		 */
		return (string) apply_filters( 'fgks_skip_reason_text', $reason, $subscription_id, $meal_delivery_unique_id );
	}

	/**
	 * Reads the skipping-reason CPT saved by the checkout modal REST route.
	 *
	 * @param int    $subscription_id           Subscription ID.
	 * @param string $meal_delivery_unique_id   Delivery row ID.
	 * @return string
	 */
	protected function lookup_skip_reason_from_cpt( $subscription_id, $meal_delivery_unique_id ) {
		$subscription_id           = (int) $subscription_id;
		$meal_delivery_unique_id = is_scalar( $meal_delivery_unique_id ) ? (string) $meal_delivery_unique_id : '';

		if ( '' === $meal_delivery_unique_id ) {
			return '';
		}

		$query = new WP_Query(
			array(
				'post_type'              => 'skipping-reason',
				'posts_per_page'         => 1,
				'orderby'                => 'date',
				'order'                  => 'DESC',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				'meta_query'             => array(
					'relation' => 'AND',
					array(
						'key'   => 'sub_id',
						'value' => (string) $subscription_id,
					),
					array(
						'key'   => 'meal_delivery_unique_id',
						'value' => $meal_delivery_unique_id,
					),
				),
			)
		);

		if ( ! $query->have_posts() ) {
			return '';
		}

		$post_id = (int) $query->posts[0]->ID;
		$reason  = (string) get_post_meta( $post_id, 'reason', true );
		$details = (string) get_post_meta( $post_id, 'details', true );

		if ( '' !== $details ) {
			$reason = '' !== trim( $reason ) ? $reason . ': ' . $details : $details;
		}

		return $reason;
	}

	/**
	 * @param string $status WooCommerce subscription status slug.
	 * @return string Normalised Klaviyo status: active, on_hold, pending_cancel, cancelled.
	 */
	protected function normalize_status( $status ) {
		$status = str_replace( 'wc-', '', (string) $status );

		$map = array(
			'active'         => 'active',
			'on-hold'        => 'on_hold',
			'cancelled'      => 'cancelled',
			'pending-cancel' => 'pending_cancel',
			'pending'        => 'active',
		);

		return isset( $map[ $status ] ) ? $map[ $status ] : 'active';
	}

	/**
	 * @param string $reason Raw skip reason.
	 * @return string Normalised bucket.
	 */
	protected function normalize_skip_reason( $reason ) {
		$r = strtolower( trim( (string) $reason ) );

		if ( false !== strpos( $r, 'travel' ) || false !== strpos( $r, 'away' ) ) {
			return 'travel';
		}

		if ( false !== strpos( $r, 'money' ) || false !== strpos( $r, 'budget' ) ) {
			return 'budget';
		}

		if ( false !== strpos( $r, 'food' ) || false !== strpos( $r, 'enough' ) ) {
			return 'inventory';
		}

		return 'other';
	}
}
