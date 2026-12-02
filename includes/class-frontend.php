<?php
defined( 'ABSPATH' ) || exit;

/**
 * [leadvitals] shortcode: markup shell plus scoped assets. All the
 * behaviour lives in assets/js/grader-frontend.js.
 */
class LeadVitals_Frontend {

	public function __construct() {
		add_shortcode( LEADVITALS_SHORTCODE, array( $this, 'render' ) );
		// Register on init, not wp_enqueue_scripts: block themes render page
		// content (and so the shortcode) before wp_enqueue_scripts fires.
		add_action( 'init', array( $this, 'register_assets' ) );
		// The page carries a one-time security token and the saved settings, so a
		// cached copy goes stale (visitors see "page expired" or old settings).
		add_action( 'template_redirect', array( $this, 'maybe_disable_page_cache' ), 1 );
	}

	/**
	 * Ask caches not to store a page that contains the shortcode. Honoured by
	 * most cache plugins (DONOTCACHEPAGE) and by caches that obey no-cache headers.
	 */
	public function maybe_disable_page_cache() {
		global $post;
		if ( ! is_singular() || ! $post instanceof WP_Post ) {
			return;
		}
		if ( ! has_shortcode( $post->post_content, LEADVITALS_SHORTCODE ) ) {
			return;
		}
		$this->send_no_cache();
	}

	private function send_no_cache() {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'CDN-Cache-Control: no-store' );
			header( 'Surrogate-Control: no-store' );
		}
	}

	public function register_assets() {
		wp_register_style( 'leadvitals-frontend', LEADVITALS_PLUGIN_URL . 'assets/css/grader-frontend.css', array(), LEADVITALS_VERSION );
		wp_register_script( 'leadvitals-frontend', LEADVITALS_PLUGIN_URL . 'assets/js/grader-frontend.js', array(), LEADVITALS_VERSION, true );
		do_action( 'leadvitals_register_assets' );
	}

	/**
	 * Mix a #rrggbb colour with white. Computed here so the stylesheet needs
	 * no colour-mixing functions (the PDF renderer cannot read them).
	 */
	private function tint( $hex, $percent ) {
		$hex = ltrim( $hex, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		$rgb = array( hexdec( substr( $hex, 0, 2 ) ), hexdec( substr( $hex, 2, 2 ) ), hexdec( substr( $hex, 4, 2 ) ) );
		$out = '#';
		foreach ( $rgb as $c ) {
			$out .= str_pad( dechex( (int) round( $c + ( 255 - $c ) * ( 1 - $percent / 100 ) ) ), 2, '0', STR_PAD_LEFT );
		}
		return $out;
	}

	private function rgba( $hex, $alpha ) {
		$hex = ltrim( $hex, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		return sprintf( 'rgba(%d, %d, %d, %s)', hexdec( substr( $hex, 0, 2 ) ), hexdec( substr( $hex, 2, 2 ) ), hexdec( substr( $hex, 4, 2 ) ), $alpha );
	}

	public function render( $atts ) {
		$s = LeadVitals_Admin_Settings::get();

		// Fallback for pages where the shortcode sits somewhere template_redirect could not see (widgets, builders).
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}

		if ( ! wp_script_is( 'leadvitals-frontend', 'registered' ) ) {
			$this->register_assets();
		}

		wp_enqueue_style( 'leadvitals-frontend' );
		wp_enqueue_script( 'leadvitals-frontend' );
		do_action( 'leadvitals_enqueue_frontend' );

		$config = array(
			'restUrl'       => esc_url_raw( rest_url( LeadVitals_REST_API::NAMESPACE_ . '/' ) ),
			'nonce'         => wp_create_nonce( LeadVitals_REST_API::NONCE_ACTION ),
			'restNonce'     => wp_create_nonce( 'wp_rest' ),
			'ajaxUrl'       => esc_url_raw( add_query_arg( 'action', LeadVitals_REST_API::AJAX_ACTION, admin_url( 'admin-ajax.php' ) ) ),
			'defaultCity'   => $s['default_city'],
			'ctaText'       => $s['cta_text'],
			'ctaUrl'        => $s['cta_url'],
			'healthyCtaText' => $s['healthy_cta_text'],
			'healthyCtaUrl' => '' !== $s['healthy_cta_url'] ? $s['healthy_cta_url'] : $s['cta_url'],
			'showPoweredBy' => (bool) $s['show_powered_by'],
			'loggedIn'      => is_user_logged_in(),
			'pro'           => leadvitals_is_pro(),
		);
		wp_localize_script( 'leadvitals-frontend', 'LEADVITALS_CONFIG', apply_filters( 'leadvitals_frontend_config', $config, $s ) );

		$color = sanitize_hex_color( (string) apply_filters( 'leadvitals_brand_color', '#2563eb', $s ) );
		$color = $color ? $color : '#2563eb';

		$vars = sprintf(
			'--lbg-primary: %1$s; --lbg-primary-10: %2$s; --lbg-primary-8: %3$s; --lbg-primary-ring: %4$s;',
			$color,
			$this->tint( $color, 10 ),
			$this->tint( $color, 8 ),
			$this->rgba( $color, '0.25' )
		);

		ob_start();
		?>
		<div id="lbg-wrapper" style="<?php echo esc_attr( $vars ); ?>" data-lbg-root>
			<div class="lbg-card">
				<?php do_action( 'leadvitals_card_top', $s ); ?>

				<!-- Step 1 -->
				<section class="lbg-step" data-step="1">
					<h2 class="lbg-title"><?php esc_html_e( 'Free Digital Health Audit', 'leadvitals' ); ?></h2>
					<p class="lbg-sub"><?php echo esc_html( apply_filters( 'leadvitals_intro_text', __( 'Get a free score in about a minute. We check your Google listing, mobile speed, website and AI-search readiness.', 'leadvitals' ) ) ); ?></p>
					<form class="lbg-form" data-form="scan" novalidate>
						<div class="lbg-row">
							<div class="lbg-col">
								<label class="lbg-label" for="lbg-business"><?php esc_html_e( 'Business name', 'leadvitals' ); ?></label>
								<input class="lbg-input" type="text" id="lbg-business" name="business_name" maxlength="120" autocomplete="organization" required />
							</div>
							<div class="lbg-col">
								<label class="lbg-label" for="lbg-city"><?php esc_html_e( 'City', 'leadvitals' ); ?></label>
								<input class="lbg-input" type="text" id="lbg-city" name="city" maxlength="100" value="<?php echo esc_attr( $s['default_city'] ); ?>" placeholder="<?php esc_attr_e( 'For example: Calgary, AB', 'leadvitals' ); ?>" required />
							</div>
						</div>
						<?php do_action( 'leadvitals_scan_form_fields', $s ); ?>
						<p class="lbg-error" role="alert" data-error="scan" hidden></p>
						<button class="lbg-btn" type="submit"><?php esc_html_e( 'Grade my business', 'leadvitals' ); ?></button>
					</form>
				</section>

				<!-- Step 2 -->
				<section class="lbg-step" data-step="2" hidden>
					<h2 class="lbg-title"><?php esc_html_e( 'Running your audit', 'leadvitals' ); ?></h2>
					<div class="lbg-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"><span class="lbg-progress-bar"></span></div>
					<ol class="lbg-steps" data-steps></ol>
					<p class="lbg-status" aria-live="polite" data-status></p>
				</section>

				<!-- Step 3 -->
				<section class="lbg-step" data-step="3" hidden>
					<div class="lbg-gauge-wrap" data-gauge></div>
					<h2 class="lbg-title lbg-center" data-score-heading></h2>
					<p class="lbg-sub lbg-center" data-summary></p>
					<div class="lbg-teaser">
						<span class="lbg-badge lbg-badge-bad" data-teaser-badge><?php esc_html_e( 'Problem found', 'leadvitals' ); ?></span>
						<p data-teaser-flaw></p>
					</div>
					<div class="lbg-locked" aria-hidden="true">
						<div class="lbg-locked-row"></div>
						<div class="lbg-locked-row"></div>
						<div class="lbg-locked-row lbg-short"></div>
					</div>
					<button class="lbg-btn" type="button" data-open-gate><?php esc_html_e( 'Unlock my full report', 'leadvitals' ); ?></button>
				</section>

				<!-- Step 5 -->
				<section class="lbg-step" data-step="5" hidden>
					<div class="lbg-report" data-report>
						<header class="lbg-report-head">
							<?php do_action( 'leadvitals_report_logo', $s ); ?>
							<div>
								<?php do_action( 'leadvitals_report_agency', $s ); ?>
								<p class="lbg-report-kicker"><?php esc_html_e( 'Local Business Health Audit', 'leadvitals' ); ?> <span data-report-date></span></p>
							</div>
						</header>

						<div class="lbg-gauge-wrap" data-gauge-full></div>
						<h2 class="lbg-title lbg-center" data-full-heading></h2>
						<p class="lbg-sub lbg-center" data-full-summary></p>

						<div class="lbg-alert lbg-avoid" data-unlisted-alert hidden></div>

						<?php do_action( 'leadvitals_report_sections', $s ); ?>

						<div data-section="aeo" hidden>
							<h3 class="lbg-h3"><?php esc_html_e( 'AI search readiness', 'leadvitals' ); ?></h3>
							<div class="lbg-card-soft lbg-avoid" data-aeo></div>
						</div>

						<div data-section="niche" hidden>
							<h3 class="lbg-h3" data-niche-title></h3>
							<ul class="lbg-checks lbg-avoid" data-niche></ul>
						</div>

						<div data-section="problems">
							<h3 class="lbg-h3"><?php esc_html_e( 'Biggest problems', 'leadvitals' ); ?></h3>
							<ul class="lbg-list lbg-list-bad lbg-avoid" data-flaws></ul>

							<h3 class="lbg-h3"><?php esc_html_e( 'Where you are losing customers', 'leadvitals' ); ?></h3>
							<ul class="lbg-list lbg-list-bad lbg-avoid" data-leaks></ul>
						</div>

						<h3 class="lbg-h3"><?php esc_html_e( 'What is working', 'leadvitals' ); ?></h3>
						<ul class="lbg-list lbg-list-good lbg-avoid" data-wins></ul>

						<div class="lbg-fix lbg-avoid" data-section="fix">
							<strong><?php esc_html_e( 'Fastest fix', 'leadvitals' ); ?></strong>
							<p data-fix></p>
						</div>

						<div data-section="healthy" hidden>
							<h3 class="lbg-h3"><?php esc_html_e( 'Keep it this way', 'leadvitals' ); ?></h3>
							<div class="lbg-card-soft lbg-avoid">
								<ul class="lbg-list lbg-list-good" data-maintain></ul>
								<div data-polish-wrap hidden>
									<p class="lbg-fine lbg-left"><strong><?php esc_html_e( 'Optional polish', 'leadvitals' ); ?></strong></p>
									<ul class="lbg-list" data-polish></ul>
								</div>
							</div>
						</div>

						<div data-section="plan" hidden>
							<h3 class="lbg-h3" data-plan-title><?php esc_html_e( '30-day action blueprint', 'leadvitals' ); ?></h3>
							<div class="lbg-plan" data-plan></div>
						</div>

						<p class="lbg-credit" data-credit hidden></p>
					</div>

					<div class="lbg-no-pdf">
						<?php do_action( 'leadvitals_report_actions', $s ); ?>

						<a class="lbg-btn lbg-btn-link" data-cta hidden></a>
					</div>
				</section>
			</div>

			<!-- Step 4: gate modal -->
			<div class="lbg-modal" data-modal hidden>
				<div class="lbg-modal-box" role="dialog" aria-modal="true" aria-labelledby="lbg-modal-title">
					<button class="lbg-modal-close" type="button" data-close-gate aria-label="<?php esc_attr_e( 'Close', 'leadvitals' ); ?>">&times;</button>
					<h2 class="lbg-title" id="lbg-modal-title"><?php esc_html_e( 'Where should we send your report?', 'leadvitals' ); ?></h2>
					<form class="lbg-form" data-form="lead" novalidate>
						<label class="lbg-label" for="lbg-name"><?php esc_html_e( 'Your name', 'leadvitals' ); ?></label>
						<input class="lbg-input" type="text" id="lbg-name" name="name" maxlength="100" autocomplete="name" required />
						<label class="lbg-label" for="lbg-email"><?php esc_html_e( 'Email', 'leadvitals' ); ?></label>
						<input class="lbg-input" type="email" id="lbg-email" name="email" maxlength="150" autocomplete="email" required />
						<label class="lbg-label" for="lbg-phone"><?php esc_html_e( 'Phone', 'leadvitals' ); ?></label>
						<input class="lbg-input" type="tel" id="lbg-phone" name="phone" maxlength="50" autocomplete="tel" required />
						<div class="lbg-hp" aria-hidden="true">
							<label for="lbg-trap">Leave this field empty</label>
							<input type="text" id="lbg-trap" name="leadvitals_trap" tabindex="-1" autocomplete="off" />
						</div>
						<p class="lbg-error" role="alert" data-error="lead" hidden></p>
						<button class="lbg-btn" type="submit"><?php esc_html_e( 'Show my full report', 'leadvitals' ); ?></button>
						<p class="lbg-fine"><?php esc_html_e( 'We will only use your details to send your report and follow up about it.', 'leadvitals' ); ?></p>
					</form>
				</div>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}
}
