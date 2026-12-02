<?php
defined( 'ABSPATH' ) || exit;

/**
 * Saves leads and emails the owner.
 */
class LeadVitals_Leads_Manager {

	/**
	 * @param array $lead  Already-sanitized: name, email, phone, business_name.
	 * @param array $audit The server's own copy of the audit.
	 * @return int|WP_Error New lead ID.
	 */
	public function save( array $lead, array $audit ) {
		global $wpdb;

		// Sanitize again here so this class is safe no matter who calls it.
		$lead = array(
			'name'          => sanitize_text_field( isset( $lead['name'] ) ? $lead['name'] : '' ),
			'email'         => sanitize_email( isset( $lead['email'] ) ? $lead['email'] : '' ),
			'phone'         => sanitize_text_field( isset( $lead['phone'] ) ? $lead['phone'] : '' ),
			'business_name' => sanitize_text_field( isset( $lead['business_name'] ) ? $lead['business_name'] : '' ),
		);

		$inserted = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			leadvitals_table(),
			array(
				'created_at'     => current_time( 'mysql' ),
				'business_name'  => mb_substr( $lead['business_name'], 0, 255 ),
				'target_city'    => mb_substr( isset( $audit['city'] ) ? sanitize_text_field( (string) $audit['city'] ) : '', 0, 100 ),
				'industry'       => mb_substr( isset( $audit['industry'] ) ? sanitize_key( (string) $audit['industry'] ) : '', 0, 30 ),
				'is_unlisted'    => ! empty( $audit['is_unlisted'] ) ? 1 : 0,
				'lead_name'      => mb_substr( $lead['name'], 0, 100 ),
				'lead_email'     => mb_substr( $lead['email'], 0, 150 ),
				'lead_phone'     => mb_substr( $lead['phone'], 0, 50 ),
				'overall_score'  => isset( $audit['overall_score'] ) ? max( 0, min( 100, (int) $audit['overall_score'] ) ) : 0,
				'audit_json'     => wp_json_encode( $audit ),
				'webhook_status' => 'skipped',
			),
			array( '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%d', '%s', '%s' )
		);

		if ( false === $inserted ) {
			return new WP_Error( 'leadvitals_db', __( 'We could not save your details. Please try again.', 'leadvitals' ), array( 'status' => 500 ) );
		}

		$lead_id = (int) $wpdb->insert_id;

		do_action( 'leadvitals_lead_saved', $lead_id, $lead, $audit );
		$this->notify_admin( $lead_id, $lead, $audit );

		return $lead_id;
	}

	private function notify_admin( $lead_id, array $lead, array $audit ) {
		$to = (string) LeadVitals_Admin_Settings::get( 'admin_notify_email' );
		if ( ! is_email( $to ) ) {
			$to = get_option( 'admin_email' );
		}
		if ( ! is_email( $to ) ) {
			return;
		}

		$score   = isset( $audit['overall_score'] ) ? (int) $audit['overall_score'] : 0;
		$subject = sprintf( 'New LeadVitals lead: %s (%d/100)', $lead['business_name'], $score );
		if ( ! empty( $audit['is_unlisted'] ) ) {
			$subject .= ' - not on Google Maps';
		}

		$lines   = array(
			'A new lead just unlocked a report.',
			'',
			'Business: ' . $lead['business_name'],
			'Score: ' . $score . '/100',
			! empty( $audit['is_unlisted'] ) ? 'CRITICAL: this business is not listed on Google Maps.' : 'Industry: ' . ( isset( $audit['industry'] ) ? $audit['industry'] : 'n/a' ),
			'Name: ' . $lead['name'],
			'Email: ' . $lead['email'],
			'Phone: ' . $lead['phone'],
		);
		if ( ! empty( $audit['healthy'] ) ) {
			$lines[] = '';
			$lines[] = 'This business is healthy (no problems to fix). A good fit for a monitoring, reviews or growth offer.';
		} elseif ( ! empty( $audit['top_flaws'] ) && is_array( $audit['top_flaws'] ) ) {
			$lines[] = '';
			$lines[] = 'Biggest problems found:';
			foreach ( $audit['top_flaws'] as $flaw ) {
				$lines[] = '- ' . (string) $flaw;
			}
		}
		if ( ! empty( $audit['google_returned'] ) && is_array( $audit['google_returned'] ) ) {
			$lines[] = '';
			$lines[] = 'Google returned these names but none matched what was typed: ' . implode( ', ', array_map( 'strval', $audit['google_returned'] ) );
		}
		$lines[] = '';
		$lines[] = 'All leads: ' . admin_url( 'options-general.php?page=' . LeadVitals_Admin_Settings::PAGE . '&tab=leads' );

		$headers = array( 'Content-Type: text/plain; charset=UTF-8' );
		if ( is_email( $lead['email'] ) ) {
			$headers[] = 'Reply-To: ' . sanitize_text_field( $lead['name'] ) . ' <' . $lead['email'] . '>';
		}

		wp_mail( $to, $subject, implode( "\n", $lines ), $headers );
	}
}
