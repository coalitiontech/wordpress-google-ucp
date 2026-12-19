<?php
/**
 * Builds UCP business-error responses (HTTP 200 + messages[]).
 *
 * Google requires business errors (items, payments, ...) to be returned with HTTP 200 and a
 * messages[] array that uses Google's canonical error codes. Protocol errors (auth, malformed
 * requests) keep using 4xx/5xx.
 * https://developers.google.com/merchant/ucp/guides/overview/error-codes
 *
 * @package Coalition\GoogleUCP
 */

namespace Coalition\GoogleUCP;

defined( 'ABSPATH' ) || exit;

/**
 * Shared builder for UCP error messages and responses.
 */
final class UcpMessages {

	public const SEVERITY_RECOVERABLE   = 'recoverable';
	public const SEVERITY_UNRECOVERABLE = 'unrecoverable';

	/**
	 * WP_Error code used to carry UCP business errors from the domain classes to the REST layer.
	 */
	public const WP_ERROR_CODE = 'cucp_ucp_business_error';

	/**
	 * Build one error message for the messages[] array.
	 *
	 * @param string      $code     Google canonical error code (e.g. out_of_stock, payment_failed).
	 * @param string      $content  Human-readable text. Must not contain PII or internal details.
	 * @param string      $severity recoverable | unrecoverable.
	 * @param string|null $path     JSONPath of the offending field, or null to omit it.
	 * @return array
	 */
	public static function error( string $code, string $content, string $severity, ?string $path = null ): array {
		$message = [
			'type' => 'error',
			'code' => $code,
		];
		if ( null !== $path ) {
			$message['path'] = $path;
		}
		$message['content']  = $content;
		$message['severity'] = $severity;

		return $message;
	}

	/**
	 * Build the full error response body: { ucp: { version, status: "error" }, messages: [...] }.
	 *
	 * @param array $messages Messages built with error().
	 * @return array
	 */
	public static function error_response( array $messages ): array {
		return [
			'ucp'      => Checkout::envelope( 'error' ),
			'messages' => array_values( $messages ),
		];
	}

	/**
	 * Wrap messages in a WP_Error so domain methods can keep their array|WP_Error contract.
	 *
	 * @param array $messages Messages built with error().
	 * @return \WP_Error
	 */
	public static function to_wp_error( array $messages ): \WP_Error {
		return new \WP_Error(
			self::WP_ERROR_CODE,
			__( 'The request could not be completed.', 'coalition-google-ucp' ),
			[
				'status'       => 200,
				'ucp_messages' => array_values( $messages ),
			]
		);
	}

	/**
	 * If the WP_Error carries UCP messages, return the HTTP 200 response body; otherwise null.
	 *
	 * @param \WP_Error $error Error returned by a domain method.
	 * @return array|null
	 */
	public static function response_from_wp_error( \WP_Error $error ): ?array {
		if ( self::WP_ERROR_CODE !== $error->get_error_code() ) {
			return null;
		}
		$data = $error->get_error_data();
		if ( ! is_array( $data ) || empty( $data['ucp_messages'] ) || ! is_array( $data['ucp_messages'] ) ) {
			return null;
		}
		$response = self::error_response( $data['ucp_messages'] );
		if ( in_array( self::SEVERITY_UNRECOVERABLE, array_column( $data['ucp_messages'], 'severity' ), true ) ) {
			// Nothing the agent can fix here: send the buyer to the store instead.
			$continue_url = Checkout::continue_url();
			if ( '' !== $continue_url ) {
				$response['continue_url'] = $continue_url;
			}
		}
		return $response;
	}
}
