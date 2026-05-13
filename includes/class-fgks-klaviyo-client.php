<?php
/**
 * Outbound Klaviyo API client.
 *
 * @package FED_Group_Klaviyo_Subscriptions
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles all Klaviyo HTTP requests.
 */
class FGKS_Klaviyo_Client {

	/**
	 * @var string
	 */
	private $api_key;

	/**
	 * @param string $api_key Private Klaviyo API key.
	 */
	public function __construct( $api_key ) {
		$this->api_key = (string) $api_key;
	}

	/**
	 * @param string $endpoint Path beginning with /api/.
	 * @param array  $body     JSON-encodable body.
	 * @return array{ success: bool, response: array|WP_Error|null }
	 */
	private function request( $endpoint, $body ) {
		$response = wp_remote_post(
			'https://a.klaviyo.com' . $endpoint,
			array(
				'timeout' => 20,
				'headers' => array(
					'Authorization'   => 'Klaviyo-API-Key ' . $this->api_key,
					'Accept'          => 'application/vnd.api+json',
					'Content-Type'    => 'application/vnd.api+json',
					'revision'        => FGKS_KLAVIYO_REVISION,
				),
				'body'    => wp_json_encode( $body ),
			)
		);

		if ( is_wp_error( $response ) ) {
			$this->log_error( $response->get_error_message(), array( 'endpoint' => $endpoint ) );
			return array( 'success' => false, 'response' => $response );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body_raw = wp_remote_retrieve_body( $response );

		if ( $code < 200 || $code >= 300 ) {
			$this->log_error(
				'Klaviyo HTTP error',
				array(
					'endpoint' => $endpoint,
					'status'   => $code,
					'body'     => $body_raw,
				)
			);
			return array( 'success' => false, 'response' => $response );
		}

		return array( 'success' => true, 'response' => $response );
	}

	/**
	 * @param string               $metric_name Metric display name.
	 * @param array                $profile     Profile attributes (may include nested properties).
	 * @param array                $properties  Event properties.
	 * @param int|string|null      $time        Unix timestamp or strtotime-compatible string (UTC handled by gmdate).
	 * @param float|string|null    $value       Event value.
	 * @param string|null          $currency    ISO currency for value_currency.
	 * @return bool True on HTTP success.
	 */
	public function send_event( $metric_name, $profile, $properties = array(), $time = null, $value = null, $currency = null ) {
		$attributes = array(
			'properties' => $properties,
			'metric'     => array(
				'data' => array(
					'type'       => 'metric',
					'attributes' => array( 'name' => $metric_name ),
				),
			),
			'profile'    => array(
				'data' => array(
					'type'       => 'profile',
					'attributes' => $profile,
				),
			),
		);

		if ( null !== $time ) {
			$attributes['time'] = gmdate( 'c', is_numeric( $time ) ? (int) $time : strtotime( (string) $time ) );
		}

		if ( null !== $value && '' !== $value ) {
			$attributes['value'] = (float) $value;
		}

		if ( null !== $currency && '' !== $currency ) {
			$attributes['value_currency'] = $currency;
		}

		$result = $this->request(
			'/api/events',
			array(
				'data' => array(
					'type'       => 'event',
					'attributes' => $attributes,
				),
			)
		);

		return $result['success'];
	}

	/**
	 * @param array $profile_attributes Top-level profile attributes for profile-import.
	 * @return bool True on HTTP success.
	 */
	public function upsert_profile( $profile_attributes ) {
		$result = $this->request(
			'/api/profile-import',
			array(
				'data' => array(
					'type'       => 'profile',
					'attributes' => $profile_attributes,
				),
			)
		);

		return $result['success'];
	}

	/**
	 * @param string $message Log message.
	 * @param array  $context Extra context.
	 */
	private function log_error( $message, $context = array() ) {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->error(
				$message,
				array_merge( array( 'source' => 'fed-group-klaviyo-subscriptions' ), $context )
			);
			return;
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log( '[fed-group-klaviyo-subscriptions] ' . $message . ' ' . wp_json_encode( $context ) );
	}
}
