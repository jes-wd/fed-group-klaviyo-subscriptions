<?php
/**
 * Meals Predicted event (theme getfed_meals_predicted → Klaviyo).
 *
 * @package FED_Group_Klaviyo_Subscriptions
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds a Placed Order–like Items payload and sends Meals Predicted.
 */
class FGKS_Meals_Predicted_Hooks {

	/**
	 * @var FGKS_Klaviyo_Client
	 */
	protected $klaviyo;

	/**
	 * @var FGKS_Order_Helpers
	 */
	protected $orders;

	/**
	 * @param FGKS_Klaviyo_Client $klaviyo Klaviyo client.
	 * @param FGKS_Order_Helpers  $orders  Profile helpers.
	 */
	public function __construct( $klaviyo, $orders ) {
		$this->klaviyo = $klaviyo;
		$this->orders  = $orders;

		add_action( 'getfed_meals_predicted', array( $this, 'handle_meals_predicted' ), 10, 1 );
	}

	/**
	 * @param array $payload Theme prediction payload.
	 */
	public function handle_meals_predicted( $payload ) {
		if ( function_exists( 'fed_meals_predicted_klaviyo_enabled' ) && ! fed_meals_predicted_klaviyo_enabled() ) {
			return;
		}

		if ( ! is_array( $payload ) ) {
			return;
		}

		$subscription_id = isset( $payload['subscription_id'] ) ? (int) $payload['subscription_id'] : 0;
		$meals           = isset( $payload['meals'] ) && is_array( $payload['meals'] ) ? $payload['meals'] : array();
		$week            = isset( $payload['week'] ) ? (string) $payload['week'] : '';
		$year            = isset( $payload['year'] ) ? (int) $payload['year'] : 0;
		$meal_delivery_id = isset( $payload['meal_delivery_id'] ) ? (int) $payload['meal_delivery_id'] : 0;

		if ( $subscription_id <= 0 || empty( $meals ) || '' === $week || $year <= 0 ) {
			return;
		}

		$subscription = wcs_get_subscription( $subscription_id );
		if ( ! $subscription instanceof WC_Subscription ) {
			return;
		}

		$dedup_key = md5( $subscription_id . '|' . $meal_delivery_id . '|' . $week . '|' . $year );

		if ( $this->is_dedupe_enabled() && $subscription->get_meta( '_fgks_last_meals_predicted_key' ) === $dedup_key ) {
			do_action( 'fgks_meals_predicted_sent', $payload );
			return;
		}

		$profile = $this->orders->get_profile_from_subscription( $subscription );
		if ( empty( $profile['email'] ) || ! is_email( $profile['email'] ) ) {
			return;
		}

		$status_norm = $this->normalize_status( $subscription->get_status() );
		$profile['properties'] = array( 'subscription_status' => $status_norm );

		$built      = $this->build_items_payload( $meals );
		$currency   = $subscription->get_currency();
		$value      = (float) $subscription->get_total();
		$delivery_ymd = isset( $payload['delivery_date'] ) ? (string) $payload['delivery_date'] : '';
		$delivery_iso = $this->format_delivery_date( $delivery_ymd );

		$properties = array(
			'event_source'            => 'woocommerce',
			'store'                   => apply_filters( 'fgks_klaviyo_store_name', 'Get Fed' ),
			'subscription_id'         => (string) $subscription_id,
			'meal_delivery_id'        => (string) $meal_delivery_id,
			'meal_delivery_unique_id' => isset( $payload['meal_delivery_unique_id'] ) ? (string) $payload['meal_delivery_unique_id'] : '',
			'week'                    => $week,
			'year'                    => $year,
			'delivery_date'           => $delivery_iso,
			'delivery_date_ymd'       => $delivery_ymd,
			'payment_date'            => isset( $payload['payment_date'] ) ? (string) $payload['payment_date'] : '',
			'bogo_free_meals_qty'     => isset( $payload['bogo_free_meals_qty'] ) ? (int) $payload['bogo_free_meals_qty'] : 0,
			'subscription_status'     => $status_norm,
			'Currency'                => $currency,
			'CurrencySymbol'          => get_woocommerce_currency_symbol( $currency ),
			'$value'                  => $value,
			'ItemNames'               => $built['ItemNames'],
			'ItemCategories'          => $built['ItemCategories'],
			'Categories'              => $built['ItemCategories'],
			'Quantity'                => $built['Quantity'],
			'extra'                   => array(
				'Items'         => $built['Items'],
				'SubTotal'      => $value,
				'ShippingTotal' => 0,
				'TaxTotal'      => 0,
				'GrandTotal'    => $value,
			),
			// Alias for templates that mirror Started Checkout / cart rebuild ($extra).
			'$extra'                  => array(
				'Items'         => $built['Items'],
				'SubTotal'      => $value,
				'ShippingTotal' => 0,
				'TaxTotal'      => 0,
				'GrandTotal'    => $value,
			),
			'Items'                   => $built['Items'],
		);

		/**
		 * Filter Meals Predicted event properties before send.
		 *
		 * @param array           $properties   Event properties.
		 * @param array           $payload      Theme payload.
		 * @param WC_Subscription $subscription Subscription.
		 */
		$properties = apply_filters( 'fgks_meals_predicted_properties', $properties, $payload, $subscription );

		$ok = $this->klaviyo->send_event(
			'Meals Predicted',
			$profile,
			$properties,
			current_time( 'timestamp', true ),
			$value,
			$currency
		);

		if ( $ok ) {
			if ( $this->is_dedupe_enabled() ) {
				$subscription->update_meta_data( '_fgks_last_meals_predicted_key', $dedup_key );
				$subscription->save();
			}

			do_action( 'fgks_meals_predicted_sent', $payload );
		}
	}

	/**
	 * Aggregate meal product IDs into a Placed Order–style Items list.
	 *
	 * @param int[] $meal_ids Flat list of meal product IDs (one entry per unit).
	 * @return array{Items: array, ItemNames: array, ItemCategories: array, Quantity: int}
	 */
	protected function build_items_payload( array $meal_ids ) {
		$counts = array();
		foreach ( $meal_ids as $meal_id ) {
			$meal_id = (int) $meal_id;
			if ( $meal_id <= 0 ) {
				continue;
			}
			if ( ! isset( $counts[ $meal_id ] ) ) {
				$counts[ $meal_id ] = 0;
			}
			++$counts[ $meal_id ];
		}

		$items       = array();
		$item_names  = array();
		$categories  = array();
		$quantity    = 0;

		foreach ( $counts as $product_id => $qty ) {
			$product = wc_get_product( $product_id );
			if ( ! $product ) {
				continue;
			}

			$parent_id = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
			$cats      = array();
			$terms     = get_the_terms( $parent_id, 'product_cat' );
			if ( $terms && ! is_wp_error( $terms ) ) {
				$cats = wp_list_pluck( $terms, 'name' );
				foreach ( $cats as $cat ) {
					$categories[] = $cat;
				}
			}

			$image = wp_get_attachment_url( $product->get_image_id() );
			if ( ! $image ) {
				$image = wp_get_attachment_url( get_post_thumbnail_id( $parent_id ) );
			}

			$line_total = (float) $product->get_price() * (int) $qty;
			$name       = $product->get_name();

			$item = array(
				'Quantity'    => (int) $qty,
				'ProductID'   => (int) $parent_id,
				'VariantID'   => (int) $product->get_id(),
				'Name'        => $name,
				'URL'         => $product->get_permalink(),
				'Images'      => array(
					array(
						'URL' => $image ? $image : '',
					),
				),
				'Categories'  => $cats,
				'Variation'   => array(),
				'SubTotal'    => $line_total,
				'Total'       => 0,
				'LineTotal'   => $line_total,
				'Tax'         => 0,
				'TotalWithTax'=> $line_total,
			);

			if ( function_exists( 'fed_get_meal_data_array' ) ) {
				$meal_data = fed_get_meal_data_array( $product_id );
				$item['Subtitle']             = isset( $meal_data['subtitle'] ) ? $meal_data['subtitle'] : '';
				$item['Calories']             = isset( $meal_data['calories'] ) ? $meal_data['calories'] : '';
				$item['Protein']              = isset( $meal_data['protein'] ) ? $meal_data['protein'] : '';
				$item['Carbohydrates']        = isset( $meal_data['carbohydrates'] ) ? $meal_data['carbohydrates'] : '';
				$item['Fats']                 = isset( $meal_data['fats'] ) ? $meal_data['fats'] : '';
				$item['Ingredients']          = isset( $meal_data['ingredients'] ) ? $meal_data['ingredients'] : '';
				$item['Allergens']            = isset( $meal_data['allergens'] ) ? $meal_data['allergens'] : '';
				$item['DietaryConsiderations'] = isset( $meal_data['dietary_considerations'] ) ? $meal_data['dietary_considerations'] : array();
			}

			$items[]      = $item;
			$item_names[] = $name;
			$quantity    += (int) $qty;
		}

		return array(
			'Items'          => $items,
			'ItemNames'      => $item_names,
			'ItemCategories' => array_values( array_unique( $categories ) ),
			'Quantity'       => $quantity,
		);
	}

	/**
	 * @param string $ymd Delivery date as Ymd.
	 * @return string Y-m-d or empty.
	 */
	protected function format_delivery_date( $ymd ) {
		$ymd = preg_replace( '/\D/', '', (string) $ymd );
		if ( strlen( $ymd ) !== 8 ) {
			return '';
		}

		return substr( $ymd, 0, 4 ) . '-' . substr( $ymd, 4, 2 ) . '-' . substr( $ymd, 6, 2 );
	}

	/**
	 * @return bool
	 */
	protected function is_dedupe_enabled() {
		/**
		 * Enable once-per-week Meals Predicted deduplication per subscription/delivery.
		 *
		 * @param bool $enabled Default true.
		 */
		return (bool) apply_filters( 'fgks_meals_predicted_dedupe_enabled', true );
	}

	/**
	 * @param string $status WooCommerce subscription status slug.
	 * @return string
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
}
