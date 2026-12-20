<?php
/**
 * UCP Native Checkout REST API Controller.
 *
 * @package Coalition\GoogleUCP
 */

namespace Coalition\GoogleUCP;

defined( 'ABSPATH' ) || exit;

class RestApi {

	/**
	 * REST namespace.
	 */
	public const REST_NAMESPACE = 'ucp/v1';

	/**
	 * Dependencies.
	 */
	private SessionManager $session_manager;
	private PaymentHandler $payment_handler;
	private Auth $auth;
	private Logger $logger;

	/**
	 * Constructor.
	 *
	 * @param SessionManager $session_manager
	 * @param PaymentHandler $payment_handler
	 * @param Auth           $auth
	 * @param Logger         $logger
	 */
	public function __construct(
		SessionManager $session_manager,
		PaymentHandler $payment_handler,
		Auth $auth,
		Logger $logger
	) {
		$this->session_manager = $session_manager;
		$this->payment_handler = $payment_handler;
		$this->auth            = $auth;
		$this->logger          = $logger;

		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
		add_filter( 'rest_post_dispatch', [ $this, 'format_protocol_error' ], 10, 3 );
		// HTTP Basic on the OAuth token endpoint carries the OAuth client, not a WordPress user.
		add_filter( 'rest_authentication_errors', [ OAuth::class, 'allow_client_basic_auth' ], 200 );
	}

	/**
	 * Register REST routes.
	 */
	public function register_routes(): void {
		// 1. Create checkout session.
		register_rest_route(
			self::REST_NAMESPACE,
			'/checkout-sessions',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => Idempotency::wrap( $this->guarded( [ $this, 'create_session' ], 'create' ) ),
				'permission_callback' => [ $this->auth, 'validate_rest_request' ],
			]
		);

		// 2. Get checkout session.
		register_rest_route(
			self::REST_NAMESPACE,
			'/checkout-sessions/(?P<id>[a-zA-Z0-9_\-]+)',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => $this->guarded( [ $this, 'get_session' ], 'get' ),
				'permission_callback' => [ $this->auth, 'validate_rest_request' ],
			]
		);

		// 3. Update checkout session (PUT, full replacement).
		register_rest_route(
			self::REST_NAMESPACE,
			'/checkout-sessions/(?P<id>[a-zA-Z0-9_\-]+)',
			[
				'methods'             => 'PUT',
				'callback'            => Idempotency::wrap( $this->guarded( [ $this, 'update_session' ], 'update' ) ),
				'permission_callback' => [ $this->auth, 'validate_rest_request' ],
			]
		);

		// 4. Complete checkout session.
		register_rest_route(
			self::REST_NAMESPACE,
			'/checkout-sessions/(?P<id>[a-zA-Z0-9_\-]+)/complete',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => Idempotency::wrap( $this->guarded( [ $this, 'complete_session' ], 'complete' ) ),
				'permission_callback' => [ $this->auth, 'validate_rest_request' ],
			]
		);

		// 5. Cancel checkout session.
		register_rest_route(
			self::REST_NAMESPACE,
			'/checkout-sessions/(?P<id>[a-zA-Z0-9_\-]+)/cancel',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => Idempotency::wrap( $this->guarded( [ $this, 'cancel_session' ], 'cancel' ) ),
				'permission_callback' => [ $this->auth, 'validate_rest_request' ],
			]
		);

		// 6. Get order (UCP 2026-04-08 REST binding: GET /orders/{id}, operation get_order).
		register_rest_route(
			self::REST_NAMESPACE,
			'/orders/(?P<id>[0-9]+)',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => $this->guarded( [ $this, 'get_order' ], 'get_order' ),
				'permission_callback' => [ $this->auth, 'validate_rest_request' ],
			]
		);

		// 7. OAuth 2.0 token endpoint (client_credentials). Clients authenticate in the request.
		register_rest_route(
			self::REST_NAMESPACE,
			OAuth::ROUTE,
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => $this->guarded( [ OAuth::class, 'token_endpoint' ], 'oauth_token' ),
				'permission_callback' => '__return_true',
			]
		);
	}

	/**
	 * Run a route callback so that an error thrown inside it, usually by another plugin's
	 * WooCommerce hook, never becomes an HTTP 500 page:
	 * - It is logged with its source plugin, theme or file and kept for the Overview health check.
	 * - The answer is the UCP protocol error 503 (temporary unavailability), which is not stored
	 *   under the Idempotency-Key, so a retry runs again.
	 * - /complete handles errors after its claim itself (complete_session): the payment is
	 *   reconciled at once and the answer is HTTP 200, as Google requires for payments. An error
	 *   that reaches this guard from /complete happened before the claim: nothing was charged.
	 * Other plugins also call WC()->session during these hooks (it is null on REST requests), so
	 * an in-memory session is in place for the request: nothing is saved, no cookie is set.
	 * https://developers.google.com/merchant/ucp/guides/overview/error-codes
	 *
	 * @param callable $handler   Route callback.
	 * @param string   $operation Operation name for the log.
	 * @return callable
	 */
	private function guarded( callable $handler, string $operation ): callable {
		return static function ( \WP_REST_Request $request ) use ( $handler, $operation ) {
			$wc       = function_exists( 'WC' ) ? WC() : null;
			$previous = null !== $wc ? $wc->session : null;
			$session  = null;
			if ( null !== $wc && null === $previous ) {
				$session     = new MemorySession();
				$wc->session = $session;
			}
			try {
				return $handler( $request );
			} catch ( \Throwable $e ) {
				ThirdPartyErrors::record( $e, $operation );
				return new \WP_Error( 'service_unavailable', __( 'The store could not handle this request right now. Try again later.', 'coalition-google-ucp' ), [ 'status' => 503 ] );
			} finally {
				if ( null !== $session && $wc->session === $session ) {
					$wc->session = $previous; // Null again, as WooCommerce leaves it on REST requests.
				}
			}
		};
	}

	/**
	 * GET /orders/{id}: the full order entity (same as the order webhooks), for orders placed
	 * through UCP only. Any other order is "not found", so store orders cannot be read here.
	 * https://ucp.dev/2026-04-08/specification/order/
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_order( \WP_REST_Request $request ) {
		$order = wc_get_order( (int) $request->get_param( 'id' ) );
		if ( ! Options::enabled( 'cap_order' ) || ! $order instanceof \WC_Order || '' === (string) $order->get_meta( '_cucp_session_id' ) ) {
			return new \WP_Error( 'cucp_order_not_found', __( 'Order not found.', 'coalition-google-ucp' ), [ 'status' => 404 ] );
		}
		return new \WP_REST_Response( OrderEntity::build( $order ), 200 );
	}

	/**
	 * Business errors (UCP messages) become HTTP 200 + messages[]; anything else stays a WP_Error
	 * (protocol error, 4xx/5xx).
	 *
	 * @param \WP_Error $error Error from a domain method.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function error_response( \WP_Error $error ) {
		$payload = UcpMessages::response_from_wp_error( $error );
		return null === $payload ? $error : new \WP_REST_Response( $payload, 200 );
	}

	/**
	 * Protocol errors on UCP routes use the UCP body { code, content } instead of WordPress's
	 * { code, message, data }. https://ucp.dev/2026-04-08/specification/checkout-rest/
	 *
	 * @param \WP_HTTP_Response $response Response.
	 * @param \WP_REST_Server   $server   Server.
	 * @param \WP_REST_Request  $request  Request.
	 * @return \WP_HTTP_Response
	 */
	public function format_protocol_error( $response, $server, $request ) {
		if ( $response->get_status() < 400 ) {
			return $response;
		}
		if ( ! str_starts_with( (string) $request->get_route(), '/' . self::REST_NAMESPACE . '/' ) ) {
			return $response;
		}
		$this->add_www_authenticate( $response, $request );
		$data = $response->get_data();
		if ( is_array( $data ) && isset( $data['code'], $data['message'] ) ) {
			$response->set_data(
				[
					'code'    => (string) $data['code'],
					'content' => (string) $data['message'],
				]
			);
		}
		return $response;
	}

	/**
	 * WWW-Authenticate on a 401 from a UCP route (RFC 6750 section 3): `Bearer realm="ucp"`, with
	 * `error="invalid_token"` when the request carried a bearer token (invalid or expired). A
	 * header already set is kept (the token endpoint answers `Basic realm="ucp"` itself).
	 * https://www.rfc-editor.org/rfc/rfc6750#section-3
	 *
	 * @param \WP_HTTP_Response $response Response (status 400 or more).
	 * @param \WP_REST_Request  $request  Request.
	 */
	private function add_www_authenticate( $response, \WP_REST_Request $request ): void {
		if ( 401 !== $response->get_status() ) {
			return;
		}
		foreach ( array_keys( $response->get_headers() ) as $name ) {
			if ( 'www-authenticate' === strtolower( (string) $name ) ) {
				return;
			}
		}
		$value = 'Bearer realm="ucp"';
		if ( '' !== OAuth::bearer_token( $request ) ) {
			$value .= ', error="invalid_token"';
		}
		$response->header( 'WWW-Authenticate', $value );
	}

	/**
	 * Request body as an array (JSON).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|null Null when the body is not a JSON object.
	 */
	private function json_body( \WP_REST_Request $request ): ?array {
		$body = $request->get_json_params();
		return is_array( $body ) ? $body : null;
	}

	/**
	 * POST /checkout-sessions handler.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_session( \WP_REST_Request $request ) {
		$body = $this->json_body( $request );
		if ( empty( $body ) ) {
			return new \WP_Error( 'cucp_invalid_json', __( 'Invalid or empty JSON body.', 'coalition-google-ucp' ), [ 'status' => 400 ] );
		}

		$result = $this->session_manager->create_session( $body );
		if ( is_wp_error( $result ) ) {
			return $this->error_response( $result );
		}

		return new \WP_REST_Response( Checkout::to_response( $result ), 201 );
	}

	/**
	 * GET /checkout-sessions/{id} handler.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_session( \WP_REST_Request $request ) {
		$session = $this->session_manager->get_session( sanitize_text_field( $request->get_param( 'id' ) ) );
		if ( is_wp_error( $session ) ) {
			return $session;
		}

		return new \WP_REST_Response( Checkout::to_response( $session ), 200 );
	}

	/**
	 * PUT /checkout-sessions/{id} handler (full replacement).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_session( \WP_REST_Request $request ) {
		$body = $this->json_body( $request );
		if ( empty( $body ) ) {
			return new \WP_Error( 'cucp_invalid_json', __( 'Invalid or empty JSON body.', 'coalition-google-ucp' ), [ 'status' => 400 ] );
		}

		$updated = $this->session_manager->update_session( sanitize_text_field( $request->get_param( 'id' ) ), $body );
		if ( is_wp_error( $updated ) ) {
			return $this->error_response( $updated );
		}

		return new \WP_REST_Response( Checkout::to_response( $updated ), 200 );
	}

	/**
	 * POST /checkout-sessions/{id}/complete handler.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function complete_session( \WP_REST_Request $request ) {
		$session_id = sanitize_text_field( $request->get_param( 'id' ) );
		$body       = $this->json_body( $request ) ?? [];

		$session = $this->session_manager->get_session( $session_id );
		if ( is_wp_error( $session ) ) {
			return $session;
		}

		// A claim older than the lock timeout is stuck (crash, timeout or unknown payment outcome):
		// reconcile it with the payment gateway before anything else.
		if ( SessionManager::STATUS_COMPLETE_IN_PROGRESS === $session['status']
			&& ! in_array( $this->session_manager->recover_stuck_session( $session_id ), [ 'too_recent', 'unknown' ], true ) ) {
			$session = $this->session_manager->get_session( $session_id );
			if ( is_wp_error( $session ) ) {
				return $session;
			}
		}

		// Already completed: return the completed checkout again (safe retry, no second charge).
		if ( SessionManager::STATUS_COMPLETED === $session['status'] ) {
			return new \WP_REST_Response( Checkout::to_response( $session ), 200 );
		}
		if ( SessionManager::STATUS_CANCELED === $session['status'] ) {
			return new \WP_Error( 'cucp_session_closed', __( 'This session has been canceled or has expired.', 'coalition-google-ucp' ), [ 'status' => 409 ] );
		}
		// Not ready (e.g. missing address or buyer email): return the checkout as it is.
		if ( SessionManager::STATUS_READY_FOR_COMPLETE !== $session['status'] && SessionManager::STATUS_COMPLETE_IN_PROGRESS !== $session['status'] ) {
			return new \WP_REST_Response( Checkout::to_response( $session ), 200 );
		}

		// Re-check stock and prices with WooCommerce before taking money.
		if ( SessionManager::STATUS_READY_FOR_COMPLETE === $session['status'] ) {
			$checked = $this->session_manager->revalidate_for_completion( $session );
			if ( is_wp_error( $checked ) ) {
				return $this->error_response( $checked );
			}
			if ( ! empty( $checked['changed'] ) ) {
				return new \WP_REST_Response( Checkout::to_response( $checked ), 200 );
			}
		}

		// Atomic claim: only one request may run payment + order creation for a session, and only
		// for the session version read above (a PUT in between makes the claim fail).
		$previous_status = (string) $session['status'];
		if ( SessionManager::STATUS_COMPLETE_IN_PROGRESS === $previous_status ) {
			$this->logger->warning( 'Concurrent or repeated /complete rejected', [ 'session_id' => $session_id ] );
			return new \WP_Error( 'cucp_complete_in_progress', __( 'This session is already being completed.', 'coalition-google-ucp' ), [ 'status' => 409 ] );
		}
		$read_version = (int) ( $session['row_version'] ?? 0 );
		if ( ! $this->session_manager->claim_for_completion( $session_id, $previous_status, $read_version ) ) {
			return $this->claim_lost_response( $session_id );
		}
		// The claim moved the row to the next version: that is the claim this request holds. The
		// payment handler re-checks it before charging and before marking the order paid.
		$claim_version            = $read_version + 1;
		$session['row_version']   = $claim_version;
		$session['claim_version'] = $claim_version;

		try {
			return $this->complete_claimed( $session_id, $session, $body, $previous_status, $claim_version );
		} catch ( \Throwable $e ) {
			return $this->after_complete_error( $session_id, $e );
		}
	}

	/**
	 * The part of /complete that runs under the claim: payment, order, and the answer.
	 *
	 * @param string $session_id      Session id.
	 * @param array  $session         Session, with the claim version.
	 * @param array  $body            Request body.
	 * @param string $previous_status Status before the claim.
	 * @param int    $claim_version   Row version this request's claim holds.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function complete_claimed( string $session_id, array $session, array $body, string $previous_status, int $claim_version ) {
		$completion_result = $this->payment_handler->process_payment_and_create_order( $session, $body );

		if ( is_wp_error( $completion_result ) ) {
			$this->session_manager->release_completion_claim( $session_id, $previous_status, $claim_version );
			return $completion_result;
		}

		// The claim was taken over (stuck-session recovery) before charging or before the order
		// was marked paid: this request completes nothing and leaves the session to its new owner.
		if ( ! empty( $completion_result['claim_lost'] ) ) {
			return $this->claim_lost_response( $session_id );
		}

		// Unknown outcome (gateway timeout or outage): keep the claim; the session is reconciled with
		// the gateway after the lock timeout (cron sweep or next /complete). The platform sees
		// complete_in_progress and can follow it with GET.
		if ( ! empty( $completion_result['is_payment_unknown'] ) ) {
			$pending = $this->session_manager->get_session( $session_id );
			return is_wp_error( $pending ) ? $pending : new \WP_REST_Response( Checkout::to_response( $pending ), 200 );
		}

		// Payment declined or failed: Google requires HTTP 200 + messages[] for payment errors.
		if ( ! empty( $completion_result['is_payment_error'] ) ) {
			if ( ! empty( $completion_result['advance_attempt'] ) && $this->session_manager->advance_payment_attempt( $session_id, $claim_version ) > 0 ) {
				++$claim_version;
			}
			$this->session_manager->release_completion_claim( $session_id, $previous_status, $claim_version );
			return $this->checkout_with_messages( $session_id, (array) ( $completion_result['payload']['messages'] ?? [] ) );
		}

		$this->session_manager->mark_completed( $session_id, (int) $completion_result['order_id'], PaymentHandler::primary_instrument( $body )[1] );

		$completed = $this->session_manager->get_session( $session_id );
		if ( is_wp_error( $completed ) ) {
			return $completed;
		}
		return new \WP_REST_Response( Checkout::to_response( $completed ), 200 );
	}

	/**
	 * An error was thrown while this request held the /complete claim (usually another plugin's
	 * hook during order creation or payment completion). The payment is never left to guess:
	 * the session is reconciled with the gateway now, by the PaymentIntent ids recorded before
	 * the confirm call (the same as the stuck-session recovery, without waiting for the lock
	 * timeout; this request is done, so no confirm is still in flight from it).
	 * - Paid: the order is linked and the completed checkout is returned.
	 * - Nothing charged (Stripe said so; an unconfirmed PaymentIntent is cancelled): the claim is
	 *   released and payment_failed (recoverable) is returned, so the buyer can try again.
	 * - Still unknown (Stripe unreachable, or the payment needs the merchant): the claim is kept,
	 *   complete_in_progress is returned, and the sweep reconciles it later.
	 * Always HTTP 200, as Google requires for payment outcomes.
	 *
	 * @param string     $session_id Session id.
	 * @param \Throwable $error      The error.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function after_complete_error( string $session_id, \Throwable $error ) {
		ThirdPartyErrors::record( $error, 'complete' );
		$this->logger->error( 'Error during /complete; reconciling the payment with the gateway now', [ 'session_id' => $session_id ] );
		try {
			$outcome = $this->session_manager->recover_stuck_session( $session_id, true );
		} catch ( \Throwable $again ) {
			ThirdPartyErrors::record( $again, 'complete_recovery' );
			$outcome = 'unknown';
		}
		$this->logger->info( 'Payment after an error during /complete', [ 'session_id' => $session_id, 'outcome' => $outcome ] );

		$current = $this->session_manager->get_session( $session_id );
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		if ( SessionManager::STATUS_READY_FOR_COMPLETE === $current['status'] ) {
			return $this->checkout_with_messages(
				$session_id,
				[
					UcpMessages::error(
						'payment_failed',
						__( 'The payment could not be processed and nothing was charged. Try again.', 'coalition-google-ucp' ),
						UcpMessages::SEVERITY_RECOVERABLE,
						'$.payment.instruments[0]'
					),
				]
			);
		}
		// Completed (paid and linked), or complete_in_progress (unknown, or waiting for the
		// merchant): the platform follows it with GET.
		return new \WP_REST_Response( Checkout::to_response( $current ), 200 );
	}

	/**
	 * A /complete that could not complete and charged nothing (missing billing address, decline,
	 * fraud rejection, technical failure, changed totals): HTTP 200 with the checkout, `ucp.status`
	 * success, and the messages first in `messages[]`. The checkout exists, so the bare error
	 * response (`ucp.status` error, no checkout) is not used: that shape is for when no checkout
	 * could be created.
	 *
	 * The answer's `status` is `incomplete` when one of these messages is an error, as in Google's
	 * /complete example ("set status to incomplete and include one or more messages ... with
	 * severity set to recoverable"). Only the answer says so: the stored session stays
	 * ready_for_complete, because what is missing (a payment method that works, its billing
	 * address) arrives with the next /complete, which must be accepted without an update first.
	 * A GET shows the checkout as stored.
	 * https://developers.google.com/merchant/ucp/implementation/2026-04-08/native-checkout-api
	 * (Complete checkout session) ; https://developers.google.com/merchant/ucp/guides/overview/error-codes ;
	 * https://ucp.dev/2026-04-08/specification/checkout/ (Error Handling)
	 *
	 * @param string $session_id Session id.
	 * @param array  $messages   UCP messages to show first.
	 * @return \WP_REST_Response
	 */
	private function checkout_with_messages( string $session_id, array $messages ): \WP_REST_Response {
		$session = $this->session_manager->get_session( $session_id );
		if ( is_wp_error( $session ) ) {
			return new \WP_REST_Response( UcpMessages::error_response( $messages ), 200 );
		}
		$response             = Checkout::to_response( $session );
		$response['messages'] = array_values( array_merge( $messages, $response['messages'] ?? [] ) );
		if ( SessionManager::STATUS_READY_FOR_COMPLETE === ( $response['status'] ?? '' ) && in_array( 'error', array_column( $messages, 'type' ), true ) ) {
			$response['status'] = SessionManager::STATUS_INCOMPLETE;
		}
		return new \WP_REST_Response( $response, 200 );
	}

	/**
	 * Answer for a /complete whose claim failed after the session was read: another /complete
	 * got there first (409), the session was canceled (409), or it was changed (e.g. a PUT) and
	 * the current checkout is returned for review. Also used when the claim was taken over during
	 * the payment (stuck-session recovery): nothing is completed by this request, and a charge that
	 * landed anyway is recorded on its order and linked by the next attempt, never repeated.
	 *
	 * @param string $session_id Session id.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function claim_lost_response( string $session_id ) {
		$current = $this->session_manager->get_session( $session_id );
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		if ( SessionManager::STATUS_COMPLETE_IN_PROGRESS === $current['status'] ) {
			$this->logger->warning( 'Concurrent or repeated /complete rejected', [ 'session_id' => $session_id ] );
			return new \WP_Error( 'cucp_complete_in_progress', __( 'This session is already being completed.', 'coalition-google-ucp' ), [ 'status' => 409 ] );
		}
		if ( SessionManager::STATUS_CANCELED === $current['status'] ) {
			return new \WP_Error( 'cucp_session_closed', __( 'This session has been canceled or has expired.', 'coalition-google-ucp' ), [ 'status' => 409 ] );
		}
		if ( SessionManager::STATUS_COMPLETED !== $current['status'] ) {
			$this->logger->info( 'Checkout changed during /complete; not charged', [ 'session_id' => $session_id ] );
			$current['messages']   = (array) ( $current['messages'] ?? [] );
			$current['messages'][] = [
				'type'    => 'warning',
				'code'    => 'checkout_changed',
				'content' => __( 'The checkout changed while it was being completed. Review it and complete again.', 'coalition-google-ucp' ),
			];
		}
		return new \WP_REST_Response( Checkout::to_response( $current ), 200 );
	}

	/**
	 * POST /checkout-sessions/{id}/cancel handler.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function cancel_session( \WP_REST_Request $request ) {
		$cancelled = $this->session_manager->cancel_session( sanitize_text_field( $request->get_param( 'id' ) ) );
		if ( is_wp_error( $cancelled ) ) {
			return $cancelled;
		}

		return new \WP_REST_Response( Checkout::to_response( $cancelled ), 200 );
	}
}
