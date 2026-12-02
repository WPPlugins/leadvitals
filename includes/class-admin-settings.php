<?php
defined( 'ABSPATH' ) || exit;

/**
 * Settings page (Settings > LeadVitals) plus the Leads list.
 *
 * Every tab lives in ONE form and one option, so saving never wipes the
 * settings of a tab that is not showing. Pro adds its own fields through the
 * leadvitals_settings_* filters and actions.
 */
class LeadVitals_Admin_Settings {

	const OPTION = 'leadvitals_settings';
	const GROUP  = 'leadvitals_settings_group';
	const PAGE   = 'leadvitals';

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Default values for every setting.
	 */
	public static function defaults() {
		$core = array(
			'google_places_api_key'    => '',
			'default_city'             => '',
			'show_powered_by'          => 0,
			'admin_notify_email'       => '',
			'cta_text'                 => 'Book a free strategy call',
			'cta_url'                  => '',
			'healthy_threshold'        => 85,
			'healthy_cta_text'         => 'Keep it this healthy: ask about monthly monitoring',
			'healthy_cta_url'          => '',
			'delete_data_on_uninstall' => 0,
		);
		return apply_filters( 'leadvitals_settings_defaults', $core );
	}

	/**
	 * Read one setting (or all when $key is null), merged over the defaults.
	 */
	public static function get( $key = null ) {
		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		$all = apply_filters( 'leadvitals_settings', array_merge( self::defaults(), $saved ) );

		if ( null === $key ) {
			return $all;
		}
		return isset( $all[ $key ] ) ? $all[ $key ] : '';
	}

	public function add_menu() {
		add_options_page(
			LEADVITALS_BRAND_NAME,
			LEADVITALS_BRAND_NAME,
			'manage_options',
			self::PAGE,
			array( $this, 'render_page' )
		);
	}

	public function register_settings() {
		register_setting(
			self::GROUP,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => self::defaults(),
			)
		);
	}

	/**
	 * Strict sanitization of every setting.
	 */
	public function sanitize( $input ) {
		$input = is_array( $input ) ? $input : array();
		$def   = self::defaults();

		// Start from what is saved, so settings this form does not show (for
		// example Pro settings on a free install) survive a save.
		$out = get_option( self::OPTION, array() );
		$out = is_array( $out ) ? $out : array();

		$out['google_places_api_key'] = isset( $input['google_places_api_key'] ) ? trim( sanitize_text_field( $input['google_places_api_key'] ) ) : '';
		$out['default_city']          = isset( $input['default_city'] ) ? mb_substr( sanitize_text_field( $input['default_city'] ), 0, 100 ) : '';
		$out['show_powered_by']       = empty( $input['show_powered_by'] ) ? 0 : 1;
		$out['delete_data_on_uninstall'] = empty( $input['delete_data_on_uninstall'] ) ? 0 : 1;

		$email = isset( $input['admin_notify_email'] ) ? sanitize_email( $input['admin_notify_email'] ) : '';
		if ( '' !== $email && ! is_email( $email ) ) {
			add_settings_error( self::OPTION, 'leadvitals_bad_email', __( 'The notification email is not valid and was cleared.', 'leadvitals' ) );
			$email = '';
		}
		$out['admin_notify_email'] = $email;

		$cta_text        = isset( $input['cta_text'] ) ? sanitize_text_field( $input['cta_text'] ) : '';
		$out['cta_text'] = '' !== $cta_text ? $cta_text : $def['cta_text'];
		$out['cta_url']  = isset( $input['cta_url'] ) ? esc_url_raw( trim( $input['cta_url'] ), array( 'http', 'https', 'mailto', 'tel' ) ) : '';

		$threshold                 = isset( $input['healthy_threshold'] ) ? (int) $input['healthy_threshold'] : $def['healthy_threshold'];
		$out['healthy_threshold']  = max( 60, min( 100, $threshold ) );
		$healthy_text              = isset( $input['healthy_cta_text'] ) ? sanitize_text_field( $input['healthy_cta_text'] ) : '';
		$out['healthy_cta_text']   = '' !== $healthy_text ? $healthy_text : $def['healthy_cta_text'];
		$out['healthy_cta_url']    = isset( $input['healthy_cta_url'] ) ? esc_url_raw( trim( $input['healthy_cta_url'] ), array( 'http', 'https', 'mailto', 'tel' ) ) : '';

		return apply_filters( 'leadvitals_sanitize_settings', $out, $input );
	}

	public function enqueue( $hook ) {
		if ( 'settings_page_' . self::PAGE !== $hook ) {
			return;
		}
		wp_register_script( 'leadvitals-admin', false, array( 'jquery' ), LEADVITALS_VERSION, true );
		wp_enqueue_script( 'leadvitals-admin' );

		$js = "jQuery(function($){
			var tabs=$('.lbg-tab'),panels=$('.lbg-panel');
			if(!panels.length){return;}
			function show(name){
				tabs.removeClass('nav-tab-active').filter('[data-tab=\"'+name+'\"]').addClass('nav-tab-active');
				panels.hide().filter('[data-panel=\"'+name+'\"]').show();
				var ref=$('input[name=\"_wp_http_referer\"]');
				if(ref.length){ref.val(ref.val().replace(/([?&])tab=[^&]*&?/,'$1').replace(/[?&]$/,'')+(ref.val().indexOf('?')>-1?'&':'?')+'tab='+name);}
				if(window.history&&history.replaceState){history.replaceState(null,'',location.href.replace(/([?&])tab=[^&]*&?/,'$1').replace(/[?&]$/,'')+(location.href.indexOf('?')>-1?'&':'?')+'tab='+name);}
			}
			tabs.on('click',function(e){e.preventDefault();show($(this).data('tab'));});
			show($('.lbg-tabs').data('active'));
		});";
		wp_add_inline_script( 'leadvitals-admin', $js );

		do_action( 'leadvitals_admin_enqueue' );
	}

	private function tab_list() {
		return apply_filters(
			'leadvitals_settings_tabs',
			array(
				'keys'     => __( 'API Keys', 'leadvitals' ),
				'branding' => __( 'Branding', 'leadvitals' ),
				'offers'   => __( 'Report Button', 'leadvitals' ),
				'webhooks' => __( 'Lead Alerts', 'leadvitals' ),
			)
		);
	}

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'leadvitals' ) );
		}

		$tabs = $this->tab_list();
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'keys'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$on_leads = ( 'leads' === $tab );
		if ( ! $on_leads && ! isset( $tabs[ $tab ] ) ) {
			$tab = 'keys';
		}
		$base = admin_url( 'options-general.php?page=' . self::PAGE );
		?>
		<div class="wrap">
			<h1><?php echo esc_html( LEADVITALS_BRAND_NAME ); ?></h1>
			<?php settings_errors( self::OPTION ); ?>
			<h2 class="nav-tab-wrapper lbg-tabs" data-active="<?php echo esc_attr( $on_leads ? 'keys' : $tab ); ?>">
				<?php foreach ( $tabs as $slug => $label ) : ?>
					<a href="<?php echo esc_url( add_query_arg( 'tab', $slug, $base ) ); ?>" class="nav-tab lbg-tab <?php echo ( ! $on_leads && $slug === $tab ) ? 'nav-tab-active' : ''; ?>" data-tab="<?php echo esc_attr( $slug ); ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
				<a href="<?php echo esc_url( add_query_arg( 'tab', 'leads', $base ) ); ?>" class="nav-tab <?php echo $on_leads ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Leads', 'leadvitals' ); ?></a>
			</h2>
			<?php
			if ( $on_leads ) {
				$this->render_leads();
			} else {
				$this->render_settings();
			}
			?>
		</div>
		<?php
	}

	private function render_settings() {
		$s = self::get();
		?>
		<p><?php echo esc_html( sprintf( /* translators: %s: shortcode tag */ __( 'Put the shortcode [%s] on any page to show the grader.', 'leadvitals' ), LEADVITALS_SHORTCODE ) ); ?></p>
		<form method="post" action="options.php">
			<?php settings_fields( self::GROUP ); ?>

			<div class="lbg-panel" data-panel="keys">
				<?php do_action( 'leadvitals_settings_panel_keys_top', $s, $this ); ?>
				<table class="form-table" role="presentation">
					<?php
					$this->row_text( 'google_places_api_key', __( 'Google API Key', 'leadvitals' ), $s, 'password', __( 'Needs Places API (New) and PageSpeed Insights API enabled in Google Cloud. Google bills your Google Cloud account for each lookup.', 'leadvitals' ) );
					$this->row_text( 'default_city', __( 'Default city (optional)', 'leadvitals' ), $s, 'text', __( 'Pre-fills the city box. Leave blank to start empty.', 'leadvitals' ) );
					do_action( 'leadvitals_settings_panel_keys', $s, $this );
					$this->row_checkbox( 'delete_data_on_uninstall', __( 'Delete data on uninstall', 'leadvitals' ), $s, __( 'When the plugin is deleted, also delete every saved lead and all LeadVitals settings. Leave unticked to keep them.', 'leadvitals' ) );
					?>
				</table>
			</div>

			<div class="lbg-panel" data-panel="branding">
				<table class="form-table" role="presentation">
					<?php
					do_action( 'leadvitals_settings_panel_branding', $s, $this );
					$this->row_checkbox( 'show_powered_by', __( 'Show "Powered by LeadVitals"', 'leadvitals' ), $s, __( 'Adds a small "Powered by LeadVitals" line under the report. Off unless you tick it.', 'leadvitals' ) );
					?>
				</table>
			</div>

			<div class="lbg-panel" data-panel="offers">
				<?php do_action( 'leadvitals_settings_panel_offers', $s, $this ); ?>
				<h3><?php esc_html_e( 'Closing button', 'leadvitals' ); ?></h3>
				<table class="form-table" role="presentation">
					<?php
					$this->row_text( 'cta_text', __( 'Report button text', 'leadvitals' ), $s, 'text', '' );
					$this->row_text( 'cta_url', __( 'Report button link', 'leadvitals' ), $s, 'url', __( 'Optional final button under the report (a booking page, for example).', 'leadvitals' ) );
					?>
				</table>
				<h3><?php esc_html_e( 'Healthy businesses', 'leadvitals' ); ?></h3>
				<p><?php esc_html_e( 'A business that is listed, scores at or above the threshold and fails no checks gets a "Looking strong" report with no problem lists, a maintenance plan and the button below, instead of the repair report.', 'leadvitals' ); ?></p>
				<table class="form-table" role="presentation">
					<?php
					$this->row_text( 'healthy_threshold', __( 'Healthy score threshold', 'leadvitals' ), $s, 'number', __( 'A number from 60 to 100. Default 85.', 'leadvitals' ) );
					$this->row_text( 'healthy_cta_text', __( 'Healthy report button text', 'leadvitals' ), $s, 'text', '' );
					$this->row_text( 'healthy_cta_url', __( 'Healthy report button link', 'leadvitals' ), $s, 'url', __( 'Leave blank to use the report button link above.', 'leadvitals' ) );
					?>
				</table>
			</div>

			<div class="lbg-panel" data-panel="webhooks">
				<table class="form-table" role="presentation">
					<?php
					do_action( 'leadvitals_settings_panel_webhooks', $s, $this );
					$this->row_text( 'admin_notify_email', __( 'Admin notification email', 'leadvitals' ), $s, 'email', __( 'Gets an instant email for every completed audit lead. Leave blank to use the site admin email.', 'leadvitals' ) );
					?>
				</table>
			</div>

			<?php submit_button(); ?>
		</form>
		<?php
	}

	/**
	 * One text-style settings row. Public so Pro can add rows that look the same.
	 */
	public function row_text( $key, $label, $settings, $type, $help ) {
		$id = 'lbg-' . $key;
		?>
		<tr>
			<th scope="row"><label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label></th>
			<td>
				<input type="<?php echo esc_attr( $type ); ?>" id="<?php echo esc_attr( $id ); ?>" class="regular-text" autocomplete="off"
					name="<?php echo esc_attr( self::OPTION ); ?>[<?php echo esc_attr( $key ); ?>]"
					value="<?php echo esc_attr( $settings[ $key ] ); ?>" />
				<?php if ( $help ) : ?>
					<p class="description"><?php echo esc_html( $help ); ?></p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	public function row_checkbox( $key, $label, $settings, $help ) {
		?>
		<tr>
			<th scope="row"><?php echo esc_html( $label ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[<?php echo esc_attr( $key ); ?>]" value="1" <?php checked( 1, (int) $settings[ $key ] ); ?> />
					<?php echo esc_html( $help ); ?>
				</label>
			</td>
		</tr>
		<?php
	}

	private function render_leads() {
		$table = new LeadVitals_Leads_List_Table();
		$table->prepare_items();

		do_action( 'leadvitals_leads_actions' );
		?>
		<form method="get">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>" />
			<input type="hidden" name="tab" value="leads" />
			<?php
			$table->search_box( __( 'Search leads', 'leadvitals' ), 'lbg-lead' );
			$table->display();
			?>
		</form>
		<?php
	}
}
