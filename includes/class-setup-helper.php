<?php
defined( 'ABSPATH' ) || exit;

/**
 * Setup helper: step-by-step key setup with links straight to the right
 * Google Cloud pages, a "Test my keys" button that names the exact problem,
 * a Settings link on the Plugins screen, and a reminder while no key is set.
 */
class LeadVitals_Setup_Helper {

	const GOOGLE_PROJECT    = 'https://console.cloud.google.com/projectcreate';
	const GOOGLE_BILLING    = 'https://console.cloud.google.com/billing';
	const GOOGLE_PLACES     = 'https://console.cloud.google.com/apis/library/places.googleapis.com';
	const GOOGLE_PAGESPEED  = 'https://console.cloud.google.com/apis/library/pagespeedonline.googleapis.com';
	const GOOGLE_KEYS       = 'https://console.cloud.google.com/apis/credentials';
	const GOOGLE_BUDGETS    = 'https://console.cloud.google.com/billing/budgets';

	public function __construct() {
		add_action( 'leadvitals_settings_panel_keys_top', array( $this, 'render' ), 10, 2 );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'leadvitals_admin_enqueue', array( $this, 'enqueue' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( LEADVITALS_PLUGIN_FILE ), array( $this, 'action_links' ) );
		add_action( 'admin_notices', array( $this, 'missing_key_notice' ) );
	}

	public static function settings_url() {
		return admin_url( 'options-general.php?page=' . LeadVitals_Admin_Settings::PAGE );
	}

	/* ------------------------------------------------------------------ */
	/* Finding the settings                                                */
	/* ------------------------------------------------------------------ */

	public function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::settings_url() ) . '">' . esc_html__( 'Settings', 'leadvitals' ) . '</a>' );
		return $links;
	}

	/**
	 * A reminder on the Plugins screen and the Dashboard until a Google key is
	 * saved. It goes away by itself once the key is in.
	 */
	public function missing_key_notice() {
		if ( ! current_user_can( 'manage_options' ) || '' !== (string) LeadVitals_Admin_Settings::get( 'google_places_api_key' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, array( 'plugins', 'dashboard' ), true ) ) {
			return;
		}
		?>
		<div class="notice notice-warning">
			<p>
				<?php esc_html_e( 'LeadVitals needs a Google API key before it can grade businesses. The setup helper walks you through it in about 10 minutes.', 'leadvitals' ); ?>
				<a href="<?php echo esc_url( self::settings_url() ); ?>"><?php esc_html_e( 'Open the setup helper', 'leadvitals' ); ?></a>
			</p>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* The steps                                                           */
	/* ------------------------------------------------------------------ */

	public function render( $s, $settings_page ) {
		$steps = array(
			array( __( 'Sign in to Google Cloud and create a project for LeadVitals (or pick one you already have).', 'leadvitals' ), self::GOOGLE_PROJECT, __( 'Create a project', 'leadvitals' ) ),
			array( __( 'Turn on billing for that project. Google needs a card on file before it will answer, and it bills each lookup to this account.', 'leadvitals' ), self::GOOGLE_BILLING, __( 'Open Billing', 'leadvitals' ) ),
			array( __( 'Turn on Places API (New): open the page and press Enable.', 'leadvitals' ), self::GOOGLE_PLACES, __( 'Open Places API (New)', 'leadvitals' ) ),
			array( __( 'Turn on PageSpeed Insights API: open the page and press Enable.', 'leadvitals' ), self::GOOGLE_PAGESPEED, __( 'Open PageSpeed Insights API', 'leadvitals' ) ),
			array( __( 'Create the key: Create credentials, then API key. Edit the new key: set Application restrictions to None, set API restrictions to "Restrict key" and tick only Places API (New) and PageSpeed Insights API, then Save.', 'leadvitals' ), self::GOOGLE_KEYS, __( 'Open Credentials', 'leadvitals' ) ),
			array( __( 'Set a budget alert so a busy month never surprises you.', 'leadvitals' ), self::GOOGLE_BUDGETS, __( 'Open Budgets', 'leadvitals' ) ),
		);
		$steps = apply_filters( 'leadvitals_setup_steps', $steps );
		?>
		<div class="lbg-setup" style="max-width:820px;background:#fff;border:1px solid #c3c4c7;border-left:4px solid #2271b1;padding:4px 16px 12px;margin:16px 0;">
			<h2><?php esc_html_e( 'Setup helper', 'leadvitals' ); ?></h2>
			<p><?php esc_html_e( 'LeadVitals uses your own Google key, so lookups are billed to your own Google account. Follow these steps once, paste the key below, then press "Test my keys". The test tells you exactly what to fix.', 'leadvitals' ); ?></p>
			<ol>
				<?php foreach ( $steps as $step ) : ?>
					<li style="margin-bottom:6px;">
						<?php echo esc_html( $step[0] ); ?>
						<?php if ( ! empty( $step[1] ) ) : ?>
							<a href="<?php echo esc_url( $step[1] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $step[2] ); ?></a>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
				<li><?php esc_html_e( 'Paste the key into the box below and press "Test my keys". Save Changes when it passes.', 'leadvitals' ); ?></li>
			</ol>
			<p>
				<button type="button" class="button button-secondary" id="lbg-test-keys"><?php esc_html_e( 'Test my keys', 'leadvitals' ); ?></button>
				<span id="lbg-test-status" aria-live="polite" style="margin-left:8px;"></span>
			</p>
			<ul id="lbg-test-results" style="margin:0;"></ul>
		</div>
		<?php
	}

	public function enqueue() {
		$config = array(
			'url'     => esc_url_raw( rest_url( LeadVitals_REST_API::NAMESPACE_ . '/test-keys' ) ),
			'nonce'   => wp_create_nonce( 'wp_rest' ),
			'testing' => __( 'Testing with Google. This can take up to a minute...', 'leadvitals' ),
			'done'    => __( 'Test finished.', 'leadvitals' ),
			'failed'  => __( 'The test could not run. Refresh the page and try again.', 'leadvitals' ),
			'labels'  => array(
				'pass' => __( 'Working', 'leadvitals' ),
				'fail' => __( 'Problem', 'leadvitals' ),
				'skip' => __( 'Skipped', 'leadvitals' ),
			),
			'fix'     => __( 'Fix this', 'leadvitals' ),
		);
		wp_add_inline_script( 'leadvitals-admin', 'var LEADVITALS_SETUP = ' . wp_json_encode( $config ) . ';', 'before' );

		$js = "jQuery(function($){
			var btn=$('#lbg-test-keys'),list=$('#lbg-test-results'),status=$('#lbg-test-status');
			if(!btn.length||!window.LEADVITALS_SETUP){return;}
			var c=window.LEADVITALS_SETUP,colors={pass:'#00a32a',fail:'#d63638',skip:'#646970'};
			function fields(){var out={};$('.lbg-panel[data-panel=\"keys\"] input').each(function(){var m=/\[([a-z0-9_]+)\]$/.exec(this.name||'');if(m&&this.type!=='checkbox'){out[m[1]]=this.value;}});return out;}
			btn.on('click',function(){
				btn.prop('disabled',true);list.empty();status.text(c.testing);
				fetch(c.url,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-WP-Nonce':c.nonce},
					body:JSON.stringify({fields:fields()})})
				.then(function(r){return r.json().then(function(j){if(!r.ok||!j||!j.results){throw new Error('bad');}return j;});})
				.then(function(j){
					j.results.forEach(function(t){
						var li=$('<li/>').attr('data-test',t.id).attr('data-status',t.status).css({margin:'6px 0'});
						$('<strong/>').text(t.name+': ').appendTo(li);
						$('<span/>').text(c.labels[t.status]||t.status).css({color:colors[t.status]||'#000',fontWeight:600,marginRight:'6px'}).appendTo(li);
						$('<span/>').text(t.message).appendTo(li);
						if(t.fix_url){li.append(' ');$('<a/>').attr({href:t.fix_url,target:'_blank',rel:'noopener noreferrer'}).text(c.fix).appendTo(li);}
						list.append(li);
					});
					status.text(c.done);
				})
				.catch(function(){status.text(c.failed);})
				.then(function(){btn.prop('disabled',false);});
			});
		});";
		wp_add_inline_script( 'leadvitals-admin', $js );
	}

	/* ------------------------------------------------------------------ */
	/* The test                                                            */
	/* ------------------------------------------------------------------ */

	public function register_routes() {
		register_rest_route(
			LeadVitals_REST_API::NAMESPACE_,
			'/test-keys',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'test_keys' ),
				'permission_callback' => static function () {
					return current_user_can( 'manage_options' );
				},
				'args'                => array(
					'fields' => array(
						'type'    => 'object',
						'default' => array(),
					),
				),
			)
		);
	}

	public function test_keys( WP_REST_Request $request ) {
		// The values currently typed on the API Keys tab, so a key can be tested before it is saved.
		$input = array();
		$raw   = $request->get_param( 'fields' );
		foreach ( is_array( $raw ) ? $raw : array() as $name => $value ) {
			if ( is_string( $name ) && is_scalar( $value ) && preg_match( '/^[a-z0-9_]{1,64}$/', $name ) ) {
				$input[ $name ] = trim( sanitize_text_field( (string) $value ) );
			}
		}
		$google = isset( $input['google_places_api_key'] ) ? $input['google_places_api_key'] : '';

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		$results = array(
			$this->test_places( $google ),
			$this->test_pagespeed( $google ),
		);
		$results = apply_filters( 'leadvitals_key_tests', $results, $input );

		$response = rest_ensure_response( array( 'results' => array_values( $results ) ) );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	private function result( $id, $name, $status, $message, $fix_url = '' ) {
		return array(
			'id'      => $id,
			'name'    => $name,
			'status'  => $status,
			'message' => $message,
			'fix_url' => $fix_url,
		);
	}

	private function test_places( $key ) {
		$name = __( 'Google Places API (New)', 'leadvitals' );
		if ( '' === $key ) {
			return $this->result( 'places', $name, 'fail', __( 'No Google key entered yet. Follow the steps above, then paste the key into the Google API Key box.', 'leadvitals' ), self::GOOGLE_KEYS );
		}
		// "places.id" only: the cheapest kind of lookup, enough to prove the key works.
		$response = wp_remote_post(
			LeadVitals_Audit_Service::PLACES_URL,
			array(
				'timeout' => 20,
				'headers' => array(
					'Content-Type'     => 'application/json',
					'X-Goog-Api-Key'   => $key,
					'X-Goog-FieldMask' => 'places.id',
				),
				'body'    => wp_json_encode(
					array(
						'textQuery' => 'coffee shop in Toronto',
						'pageSize'  => 1,
					)
				),
			)
		);
		$problem = $this->google_problem( $response, $name, self::GOOGLE_PLACES );
		if ( $problem ) {
			return $this->result( 'places', $name, 'fail', $problem[0], $problem[1] );
		}
		return $this->result( 'places', $name, 'pass', __( 'Google answered a test business search.', 'leadvitals' ) );
	}

	private function test_pagespeed( $key ) {
		$name = __( 'PageSpeed Insights API', 'leadvitals' );
		if ( '' === $key ) {
			return $this->result( 'pagespeed', $name, 'fail', __( 'No Google key entered yet.', 'leadvitals' ), self::GOOGLE_KEYS );
		}
		$url      = add_query_arg(
			array(
				'url'      => 'https://example.com/',
				'strategy' => 'mobile',
				'category' => 'performance',
				'key'      => $key,
			),
			LeadVitals_Audit_Service::PSI_URL
		);
		$response = wp_remote_get( $url, array( 'timeout' => 60 ) );
		$problem  = $this->google_problem( $response, $name, self::GOOGLE_PAGESPEED );
		if ( $problem ) {
			return $this->result( 'pagespeed', $name, 'fail', $problem[0], $problem[1] );
		}
		return $this->result( 'pagespeed', $name, 'pass', __( 'Google ran a test speed check.', 'leadvitals' ) );
	}

	/**
	 * Turn a Google error into one plain sentence and the page that fixes it.
	 *
	 * @return array|null Null when the call worked, else array( message, fix url ).
	 */
	private function google_problem( $response, $api, $api_page ) {
		if ( is_wp_error( $response ) ) {
			/* translators: %s: the error from the server */
			return array( sprintf( __( 'Your server could not reach Google (%s). Some hosts block outgoing connections; ask your host to allow them.', 'leadvitals' ), $response->get_error_message() ), '' );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( $code >= 200 && $code < 300 && is_array( $body ) ) {
			return null;
		}

		$reason  = '';
		$message = '';
		if ( is_array( $body ) && isset( $body['error'] ) && is_array( $body['error'] ) ) {
			$message = isset( $body['error']['message'] ) ? sanitize_text_field( (string) $body['error']['message'] ) : '';
			if ( ! empty( $body['error']['details'] ) && is_array( $body['error']['details'] ) ) {
				foreach ( $body['error']['details'] as $detail ) {
					if ( is_array( $detail ) && ! empty( $detail['reason'] ) ) {
						$reason = sanitize_key( strtolower( (string) $detail['reason'] ) );
						break;
					}
				}
			}
			if ( '' === $reason && ! empty( $body['error']['status'] ) ) {
				$reason = sanitize_key( strtolower( (string) $body['error']['status'] ) );
			}
		}
		// Older answers carry no reason code, so read it from the message instead.
		$text = strtolower( $message );
		if ( '' === $reason || 'invalid_argument' === $reason || 'permission_denied' === $reason ) {
			if ( false !== strpos( $text, 'api key not valid' ) ) {
				$reason = 'api_key_invalid';
			} elseif ( false !== strpos( $text, 'has not been used in project' ) || false !== strpos( $text, 'it is disabled' ) ) {
				$reason = 'service_disabled';
			} elseif ( false !== strpos( $text, 'billing' ) ) {
				$reason = 'billing_disabled';
			} elseif ( false !== strpos( $text, 'referer' ) ) {
				$reason = 'api_key_http_referrer_blocked';
			}
		}

		if ( 'api_key_invalid' === $reason ) {
			return array( __( 'Google says this key is not valid. Copy it again from the Credentials page, with no spaces before or after it.', 'leadvitals' ), self::GOOGLE_KEYS );
		}
		if ( 'billing_disabled' === $reason ) {
			return array( __( 'Billing is not turned on for this key\'s Google project. Add a billing account to the project, then test again.', 'leadvitals' ), self::GOOGLE_BILLING );
		}
		if ( 'service_disabled' === $reason ) {
			/* translators: %s: API name */
			return array( sprintf( __( '%s is not turned on for this key\'s Google project. Open it, press Enable, wait a minute, then test again.', 'leadvitals' ), $api ), $api_page );
		}
		if ( 'api_key_service_blocked' === $reason ) {
			/* translators: %s: API name */
			return array( sprintf( __( 'This key is not allowed to use %s. Edit the key, and under API restrictions tick it as well, then Save.', 'leadvitals' ), $api ), self::GOOGLE_KEYS );
		}
		if ( 'api_key_http_referrer_blocked' === $reason ) {
			return array( __( 'This key is locked to certain websites. LeadVitals talks to Google from your server, not the browser, so edit the key and set Application restrictions to None. Keep the API restrictions.', 'leadvitals' ), self::GOOGLE_KEYS );
		}
		if ( 'api_key_ip_address_blocked' === $reason ) {
			return array( __( 'This key is locked to certain IP addresses and your server is not one of them. Edit the key and set Application restrictions to None, or add your server\'s IP address.', 'leadvitals' ), self::GOOGLE_KEYS );
		}
		if ( 429 === $code || 'resource_exhausted' === $reason || 'rate_limit_exceeded' === $reason ) {
			return array( __( 'Google says this key has used up its quota for now. Wait a while, or raise the quota in Google Cloud.', 'leadvitals' ), self::GOOGLE_KEYS );
		}
		if ( $code >= 500 ) {
			return array( __( 'Google had a problem on its side and could not finish the test. Your key may be fine; try again in a minute.', 'leadvitals' ), '' );
		}
		/* translators: 1: HTTP status code, 2: Google's error message */
		return array( sprintf( __( 'Google answered with an error (%1$d): %2$s', 'leadvitals' ), $code, '' !== $message ? $message : __( 'no details given', 'leadvitals' ) ), self::GOOGLE_KEYS );
	}
}
