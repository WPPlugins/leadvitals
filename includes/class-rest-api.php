<?php
defined( 'ABSPATH' ) || exit;

/**
 * Public REST endpoints used by the front-end widget.
 *
 *   GET  /wp-json/leadvitals/v1/nonce
 *   POST /wp-json/leadvitals/v1/scan
 *   POST /wp-json/leadvitals/v1/capture-lead
 */
class LeadVitals_REST_API {

	const NAMESPACE_ = 'leadvitals/v1';
	const NONCE_ACTION = 'leadvitals_public';
	const AJAX_ACTION = 'leadvitals_api';

	/** Requests allowed per visitor per hour. Filterable. */
	const SCAN_LIMIT = 6;
	const LEAD_LIMIT = 10;

	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( $this, 'ajax_bridge' ) );
		add_action( 'wp_ajax_nopriv_' . self::AJAX_ACTION, array( $this, 'ajax_bridge' ) );
	}

	/**
	 * Fallback for hosts that wall off the REST API from logged-out visitors (some managed hosts answer
	 * /wp-json/ with 401 before WordPress runs). The widget retries through admin-ajax.php, and this hands the
	 * request to the same REST route internally, so the nonce, argument checks, rate limits and honeypot all
	 * still apply exactly as they do over REST.
	 */
	public function ajax_bridge() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the route's own permission_callback verifies the nonce.
		$route   = isset( $_GET['route'] ) ? sanitize_key( wp_unslash( $_GET['route'] ) ) : '';
		$methods = array(
			'nonce'        => 'GET',
			'scan'         => 'POST',
			'capture-lead' => 'POST',
		);
		nocache_headers();
		if ( ! isset( $methods[ $route ] ) ) {
			wp_send_json(
				array(
					'code'    => 'leadvitals_bad_route',
					'message' => __( 'Something went wrong. Please try again.', 'leadvitals' ),
				),
				404
			);
		}

		$request = new WP_REST_Request( $methods[ $route ], '/' . self::NAMESPACE_ . '/' . $route );
		if ( 'POST' === $methods[ $route ] ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) file_get_contents( 'php://input' ) );
		}
		if ( isset( $_SERVER['HTTP_X_LEADVITALS_NONCE'] ) ) {
			$request->set_header( 'X-LeadVitals-Nonce', sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_LEADVITALS_NONCE'] ) ) );
		}

		$response = rest_do_request( $request );
		wp_send_json( rest_get_server()->response_to_data( $response, false ), $response->get_status() );
	}

	public function register_routes() {
		// A fresh page token for visitors whose page came out of a host cache.
		register_rest_route(
			self::NAMESPACE_,
			'/nonce',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'fresh_nonce' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			self::NAMESPACE_,
			'/scan',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'scan' ),
				'permission_callback' => array( $this, 'check_nonce' ),
				'args'                => array(
					'business_name' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => array( $this, 'validate_business_name' ),
					),
					'city'          => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => array( $this, 'validate_city' ),
					),
					'industry'      => array(
						'required'          => false,
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_key',
						'validate_callback' => array( $this, 'validate_industry' ),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_,
			'/capture-lead',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'capture_lead' ),
				'permission_callback' => array( $this, 'check_nonce' ),
				'args'                => array(
					'name'          => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => array( $this, 'validate_name' ),
					),
					'email'         => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_email',
						'validate_callback' => array( $this, 'validate_email' ),
					),
					'phone'         => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => array( $this, 'validate_phone' ),
					),
					'business_name' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => array( $this, 'validate_business_name' ),
					),
					'audit_id'      => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'leadvitals_trap' => array( // Honeypot: real people never fill this in.
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
	}

	/* ------------------------------------------------------------------ */
	/* Guards                                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * The page prints a nonce; requests without it are dropped. This blocks
	 * casual scripts hitting the endpoint directly. The per-visitor rate
	 * limit below is the real cost control.
	 */
	public function check_nonce( WP_REST_Request $request ) {
		$nonce = $request->get_header( 'X-LeadVitals-Nonce' );
		if ( ! $nonce || ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return new WP_Error( 'leadvitals_bad_nonce', __( 'This page has expired. Please refresh it and try again.', 'leadvitals' ), array( 'status' => 403 ) );
		}
		return true;
	}

	public function fresh_nonce() {
		$response = rest_ensure_response( array( 'nonce' => wp_create_nonce( self::NONCE_ACTION ) ) );
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
		return $response;
	}

	private function rate_limited( $bucket, $limit ) {
		$ip    = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
		$key   = 'leadvitals_rl_' . $bucket . '_' . md5( $ip );
		$limit = (int) apply_filters( 'leadvitals_rate_limit_' . $bucket, $limit );
		$count = (int) get_transient( $key );

		if ( $count >= $limit ) {
			return true;
		}
		set_transient( $key, $count + 1, HOUR_IN_SECONDS );
		return false;
	}

	/* ------------------------------------------------------------------ */
	/* Validators                                                          */
	/* ------------------------------------------------------------------ */

	public function validate_business_name( $value ) {
		$len = mb_strlen( trim( (string) $value ) );
		return ( $len >= 2 && $len <= 120 ) ? true : new WP_Error( 'leadvitals_bad_business', __( 'Enter the business name (2 to 120 characters).', 'leadvitals' ), array( 'status' => 400 ) );
	}

	public function validate_city( $value ) {
		$len = mb_strlen( trim( (string) $value ) );
		return ( $len >= 2 && $len <= 100 ) ? true : new WP_Error( 'leadvitals_bad_city', __( 'Enter a city (2 to 100 characters).', 'leadvitals' ), array( 'status' => 400 ) );
	}

	public function validate_industry( $value ) {
		$value = (string) $value;
		return ( '' === $value || in_array( $value, LeadVitals_Audit_Service::industries(), true ) ) ? true : new WP_Error( 'leadvitals_bad_industry', __( 'Choose an industry from the list.', 'leadvitals' ), array( 'status' => 400 ) );
	}

	public function validate_name( $value ) {
		$len = mb_strlen( trim( (string) $value ) );
		return ( $len >= 2 && $len <= 100 ) ? true : new WP_Error( 'leadvitals_bad_name', __( 'Enter your name.', 'leadvitals' ), array( 'status' => 400 ) );
	}

	public function validate_email( $value ) {
		return is_email( sanitize_email( (string) $value ) ) ? true : new WP_Error( 'leadvitals_bad_email', __( 'Enter a valid email address.', 'leadvitals' ), array( 'status' => 400 ) );
	}

	public function validate_phone( $value ) {
		$value  = (string) $value;
		$digits = preg_replace( '/\D/', '', $value );
		$ok     = preg_match( '/^[0-9+\-\s().]{7,50}$/', $value ) && strlen( $digits ) >= 7 && strlen( $digits ) <= 15;
		return $ok ? true : new WP_Error( 'leadvitals_bad_phone', __( 'Enter a valid phone number.', 'leadvitals' ), array( 'status' => 400 ) );
	}

	/* ------------------------------------------------------------------ */
	/* Callbacks                                                           */
	/* ------------------------------------------------------------------ */

	public function scan( WP_REST_Request $request ) {
		if ( $this->rate_limited( 'scan', self::SCAN_LIMIT ) ) {
			return new WP_Error( 'leadvitals_rate', __( 'You have run a lot of scans. Please try again in an hour.', 'leadvitals' ), array( 'status' => 429 ) );
		}

		$service = new LeadVitals_Audit_Service();
		$audit   = $service->run( $request->get_param( 'business_name' ), $request->get_param( 'city' ), $request->get_param( 'industry' ) );

		if ( is_wp_error( $audit ) ) {
			return $audit;
		}

		// The full report stays on the server. The browser only gets the
		// teaser plus a token; the full report is released by /capture-lead.
		$flaws = ! empty( $audit['top_flaws'] ) ? $audit['top_flaws'] : array();

		$response = array(
			'audit_id'      => LeadVitals_Audit_Service::store_audit( $audit ),
			'business_name' => $audit['business_name'],
			'overall_score' => $audit['overall_score'],
			'summary'       => $audit['summary'],
			'teaser_flaw'   => $flaws ? $flaws[0] : ( ( ! empty( $audit['healthy'] ) && ! empty( $audit['wins'] ) ) ? $audit['wins'][0] : '' ),
			'is_unlisted'   => ! empty( $audit['is_unlisted'] ),
			'healthy'       => ! empty( $audit['healthy'] ),
		);

		// Site admins only: show why a business was called unlisted. Visitors never get this.
		if ( ! empty( $audit['is_unlisted'] ) && current_user_can( 'manage_options' ) ) {
			$response['admin_debug'] = array(
				'query'           => $audit['searched_name'] . ' in ' . $audit['city'],
				'google_returned' => isset( $audit['google_returned'] ) ? $audit['google_returned'] : array(),
			);
		} elseif ( current_user_can( 'manage_options' ) ) {
			// Site admins only: which Google type drove the industry and the competitor search.
			$response['admin_debug'] = array(
				'primary_type'     => isset( $audit['primary_type'] ) ? $audit['primary_type'] : '',
				'google_types'     => isset( $audit['google_types'] ) ? $audit['google_types'] : array(),
				'category_used'    => isset( $audit['category_used'] ) ? $audit['category_used'] : '',
				'competitor_query' => isset( $audit['competitor_query'] ) ? $audit['competitor_query'] : '',
			);
		}

		return rest_ensure_response( $response );
	}

	public function capture_lead( WP_REST_Request $request ) {
		// Honeypot: pretend it worked so bots do not adapt.
		if ( '' !== (string) $request->get_param( 'leadvitals_trap' ) ) {
			return rest_ensure_response( array( 'success' => true ) );
		}

		if ( $this->rate_limited( 'lead', self::LEAD_LIMIT ) ) {
			return new WP_Error( 'leadvitals_rate', __( 'Too many submissions. Please try again later.', 'leadvitals' ), array( 'status' => 429 ) );
		}

		// Only the server's own copy of the audit is accepted. Nothing the
		// browser sends can be saved as an audit or unlock a report.
		$audit = LeadVitals_Audit_Service::get_stored_audit( $request->get_param( 'audit_id' ) );
		if ( null === $audit ) {
			return new WP_Error( 'leadvitals_bad_audit', __( 'Your report has expired. Please run the scan again.', 'leadvitals' ), array( 'status' => 400 ) );
		}

		$lead = array(
			'name'          => $request->get_param( 'name' ),
			'email'         => $request->get_param( 'email' ),
			'phone'         => $request->get_param( 'phone' ),
			'business_name' => $request->get_param( 'business_name' ),
		);

		$manager = new LeadVitals_Leads_Manager();
		$id      = $manager->save( $lead, $audit );
		if ( is_wp_error( $id ) ) {
			return $id;
		}

		return rest_ensure_response(
			array(
				'success' => true,
				'audit'   => $audit,
			)
		);
	}
}
