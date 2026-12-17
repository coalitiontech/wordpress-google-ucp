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
				'callback'            => [ $this, 'create_session' ],
				'permission_callback' => [ $this->auth, 'validate_rest_request' ],
			]
		);

		// 2. Get checkout session.
		register_rest_route(
			self::REST_NAMESPACE,
			'/checkout-sessions/(?P<id>[a-zA-Z0-9_\-]+)',
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_session' ],
				'permission_callback' => [ $this->auth, 'validate_rest_request' ],
			]
		);

		// 3. Update checkout session.
		register_rest_route(
			self::REST_NAMESPACE,
			'/checkout-sessions/(?P<id>[a-zA-Z0-9_\-]+)',
			[
				'methods'             => \WP_REST_Server::EDITABLE,
				'callback'            => [ $this, 'update_session' ],
				'permission_callback' => [ $this->auth, 'validate_rest_request' ],
			]
		);

		// 4. Complete checkout session.
		register_rest_route(
			self::REST_NAMESPACE,
			'/checkout-sessions/(?P<id>[a-zA-Z0-9_\-]+)/complete',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'complete_session' ],
				'permission_callback' => [ $this->auth, 'validate_rest_request' ],
			]
		);

		// 5. Cancel checkout session.
		register_rest_route(
			self::REST_NAMESPACE,
			'/checkout-sessions/(?P<id>[a-zA-Z0-9_\-]+)/cancel',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'cancel_session' ],
				'permission_callback' => [ $this->auth, 'validate_rest_request' ],
			]
		);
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
	 * POST /checkout-sessions handler.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_session( \WP_REST_Request $request ) {
		$body = $request->get_json_params();
		if ( empty( $body ) || ! is_array( $body ) ) {
			return new \WP_Error( 'cucp_invalid_json', __( 'Invalid or empty JSON body.', 'coalition-google-ucp' ), [ 'status' => 400 ] );
		}

		$result = $this->session_manager->create_session( $body );
		if ( is_wp_error( $result ) ) {
			return $this->error_response( $result );
		}

		$response_payload = $this->auth->attach_legal_links( $result );
		return new \WP_REST_Response( $response_payload, 201 );
	}

	/**
	 * GET /checkout-sessions/{id} handler.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_session( \WP_REST_Request $request ) {
		$session_id = sanitize_text_field( $request->get_param( 'id' ) );
		$session = $this->session_manager->get_session( $session_id );

		if ( is_wp_error( $session ) ) {
			return $session;
		}

		$response_payload = $this->auth->attach_legal_links( $session );
		return new \WP_REST_Response( $response_payload, 200 );
	}

	/**
	 * PUT /checkout-sessions/{id} handler.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_session( \WP_REST_Request $request ) {
		$session_id = sanitize_text_field( $request->get_param( 'id' ) );
		$body = $request->get_json_params();

		if ( empty( $body ) || ! is_array( $body ) ) {
			return new \WP_Error( 'cucp_invalid_json', __( 'Invalid or empty JSON body.', 'coalition-google-ucp' ), [ 'status' => 400 ] );
		}

		$updated = $this->session_manager->update_session( $session_id, $body );
		if ( is_wp_error( $updated ) ) {
			return $this->error_response( $updated );
		}

		$response_payload = $this->auth->attach_legal_links( $updated );
		return new \WP_REST_Response( $response_payload, 200 );
	}

	/**
	 * POST /checkout-sessions/{id}/complete handler.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 * @throws \Throwable Re-thrown after logging; the session claim is kept.
	 */
	public function complete_session( \WP_REST_Request $request ) {
		$session_id = sanitize_text_field( $request->get_param( 'id' ) );
		$body = $request->get_json_params() ?: [];

		$session = $this->session_manager->get_session( $session_id );
		if ( is_wp_error( $session ) ) {
			return $session;
		}

		if ( SessionManager::STATUS_COMPLETED === $session['status'] ) {
			return new \WP_Error( 'cucp_already_completed', __( 'This session has already been completed.', 'coalition-google-ucp' ), [ 'status' => 400 ] );
		}
		if ( SessionManager::STATUS_CANCELED === $session['status'] ) {
			return new \WP_Error( 'cucp_session_closed', __( 'This session has been canceled.', 'coalition-google-ucp' ), [ 'status' => 400 ] );
		}

		// Atomic claim: only one request may run payment + order creation for a session.
		$previous_status = (string) $session['status'];
		if ( SessionManager::STATUS_COMPLETE_IN_PROGRESS === $previous_status
			|| ! $this->session_manager->claim_for_completion( $session_id, $previous_status ) ) {
			$this->logger->warning( 'Concurrent or repeated /complete rejected', [ 'session_id' => $session_id ] );
			return new \WP_Error( 'cucp_complete_in_progress', __( 'This session is already being completed.', 'coalition-google-ucp' ), [ 'status' => 409 ] );
		}

		// Delegate payment processing and order creation to PaymentHandler.
		try {
			$completion_result = $this->payment_handler->process_payment_and_create_order( $session, $body );
		} catch ( \Throwable $e ) {
			// Unknown outcome: keep the claim (do not allow a second charge) and log for review.
			$this->logger->error( 'Exception during /complete; session left in complete_in_progress', [ 'session_id' => $session_id ] );
			throw $e;
		}

		if ( is_wp_error( $completion_result ) ) {
			$this->session_manager->release_completion_claim( $session_id, $previous_status );
			return $completion_result;
		}

		// Payment declined or failed: Google requires HTTP 200 + messages[] for payment errors.
		if ( ! empty( $completion_result['is_payment_error'] ) ) {
			$this->session_manager->release_completion_claim( $session_id, $previous_status );
			return new \WP_REST_Response( $completion_result['payload'], 200 );
		}

		// Mark session completed in DB.
		$order_id = $completion_result['order_id'];
		$this->session_manager->mark_completed( $session_id, $order_id );

		$response_payload = [
			'status'     => SessionManager::STATUS_COMPLETED,
			'session_id' => $session_id,
			'order_id'   => (string) $order_id,
			'order_number'=> (string) $completion_result['order_number'],
			'order_url'  => $completion_result['order_url'],
			'totals'     => $session['totals'],
		];

		$response_payload = $this->auth->attach_legal_links( $response_payload );
		return new \WP_REST_Response( $response_payload, 200 );
	}

	/**
	 * POST /checkout-sessions/{id}/cancel handler.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function cancel_session( \WP_REST_Request $request ) {
		$session_id = sanitize_text_field( $request->get_param( 'id' ) );
		$cancelled = $this->session_manager->cancel_session( $session_id );

		if ( is_wp_error( $cancelled ) ) {
			return $cancelled;
		}

		$response_payload = $this->auth->attach_legal_links( $cancelled );
		return new \WP_REST_Response( $response_payload, 200 );
	}
}
