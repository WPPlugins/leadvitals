<?php
defined( 'ABSPATH' ) || exit;

/**
 * Runs the whole diagnostic: Google Places, PageSpeed, homepage check, AEO
 * (AI search readiness), industry checks, scoring rubric and the written
 * analysis. Pro adds competitors, review analysis, the AI-written report and
 * the industry packs through the leadvitals_* filters.
 */
class LeadVitals_Audit_Service {

	const PLACES_URL    = 'https://places.googleapis.com/v1/places:searchText';
	const PSI_URL       = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed';

	// Review text is a higher Google billing tier, so it is only asked for when Pro reads reviews, and never for competitors.
	// places.types is a lower tier than rating and website, so asking for it costs nothing extra.
	const FIELD_MASK = 'places.id,places.displayName,places.rating,places.userRatingCount,places.websiteUri,places.formattedAddress,places.primaryType,places.types';

	const CACHE_TTL    = 6 * HOUR_IN_SECONDS;
	const AUDIT_ID_TTL = 2 * HOUR_IN_SECONDS;

	const UNLISTED_SCORE = 15;
	const UNLISTED_FLAG  = 'CRITICAL RISK: Business Not Listed on Google Maps';

	/** Google types that say nothing about what a business does, so they never pick competitors. */
	const GENERIC_TYPES = array( 'establishment', 'point_of_interest', 'store', 'service', 'premise', 'subpremise', 'political', 'geocode', 'street_address', 'route', 'locality' );

	/** Industries the visitor (or Google's primaryType) can resolve to. */
	public static function industries() {
		return array( 'restaurant', 'trades', 'medical', 'auto', 'retail', 'beauty', 'fitness', 'professional', 'lodging', 'pets', 'education', 'events', 'general' );
	}

	/**
	 * Run (or fetch from cache) the audit for one business.
	 *
	 * @param string $industry Optional: one of industries(); empty means detect from Google.
	 * @return array|WP_Error
	 */
	public function run( $business_name, $city, $industry = '' ) {
		$business_name = trim( sanitize_text_field( $business_name ) );
		$city          = trim( sanitize_text_field( $city ) );
		$industry      = sanitize_key( (string) $industry );

		if ( '' === $business_name || '' === $city ) {
			return new WP_Error( 'leadvitals_bad_input', __( 'Please enter a business name and a city.', 'leadvitals' ), array( 'status' => 400 ) );
		}

		$places_key = (string) LeadVitals_Admin_Settings::get( 'google_places_api_key' );
		if ( '' === $places_key ) {
			return new WP_Error( 'leadvitals_not_configured', __( 'The grader is not set up yet. Please try again later.', 'leadvitals' ), array( 'status' => 503 ) );
		}

		$selected  = in_array( $industry, self::industries(), true ) ? $industry : '';
		// The version and the tier are part of the key, so an update or an upgrade never serves audits built by other code.
		$threshold = (int) LeadVitals_Admin_Settings::get( 'healthy_threshold' );
		$cache_key = 'leadvitals_audit_' . md5( LEADVITALS_VERSION . '|' . ( leadvitals_is_pro() ? 'pro' : 'free' ) . '|' . $threshold . '|' . strtolower( $business_name . '|' . $city . '|' . $selected ) );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 150 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}

		// 1. Find the business. A result only counts if its name resembles what was typed.
		$found = $this->places_search( $business_name . ' in ' . $city, 5, $places_key, (bool) apply_filters( 'leadvitals_fetch_reviews', false ) );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		$business = null;
		$seen     = array();
		foreach ( $found as $candidate ) {
			$seen[] = $candidate['name'];
			if ( $this->names_match( $business_name, $candidate['name'] ) ) {
				$business = $candidate;
				break;
			}
		}

		if ( null === $business ) {
			// Not cached on purpose: a "not listed" verdict from one bad lookup must not stick for hours.
			return $this->unlisted_audit( $business_name, $city, $selected, $seen );
		}

		$category     = $this->business_category( $business );
		$niche        = $selected ? $selected : $this->detect_niche( $this->niche_type( $business, $category ) );
		$niche_source = $selected ? 'selected' : 'detected';
		$reviews      = $business['reviews_sample'];
		unset( $business['reviews_sample'] );

		// 2. Competitors (Pro).
		$competitor_query = (string) apply_filters( 'leadvitals_competitor_query', '', $category, $city );
		$competitors      = '' !== $competitor_query ? apply_filters( 'leadvitals_competitors', array(), $business, $competitor_query, $places_key, $this ) : array();
		$competitors      = is_array( $competitors ) ? $competitors : array();

		// 3. Mobile speed.
		$speed = null;
		if ( '' !== $business['website'] ) {
			$speed = $this->pagespeed( $business['website'], $places_key );
		}

		// 4. Homepage checks.
		$dom = null;
		if ( '' !== $business['website'] ) {
			$dom = $this->homepage_check( $business['website'] );
		}

		// 5. Score, AEO and industry checks.
		$rubric = $this->score( $business, $speed, $dom );
		$aeo    = $this->aeo( $business, $dom );
		$checks = $this->niche_checks( $niche, '' !== $business['website'], $dom );
		$set    = $this->checks_set( $niche );

		$audit = array(
			'business_name' => $business['name'],
			'searched_name' => $business_name,
			'city'          => $city,
			'address'       => $business['address'],
			'website'       => $business['website'],
			'primary_type'  => $business['type'],
			'google_types'  => $business['types'],
			'category_used' => $category,
			'competitor_query' => $competitor_query,
			'industry'      => $niche,
			'industry_source' => $niche_source,
			'is_unlisted'   => false,
			'critical_flag' => '',
			'rating'        => $business['rating'],
			'review_count'  => $business['reviews'],
			'overall_score' => $rubric['score'],
			'breakdown'     => $rubric['breakdown'],
			'pagespeed'     => $speed,
			'homepage'      => $dom,
			'aeo'           => $aeo,
			'niche_checks'  => $checks,
			'checks_set'    => $set,
			'competitors'   => $competitors,
			'generated_at'  => gmdate( 'c' ),
		);

		// 6. Written analysis: rule-based, unless Pro's AI analysis comes back usable.
		$fallback               = $this->rule_based_analysis( $audit );
		$analysis               = apply_filters( 'leadvitals_ai_analysis', null, $audit, $reviews );
		$audit['ai_used']       = is_array( $analysis );
		$analysis               = is_array( $analysis ) ? $analysis : $fallback;
		$audit['summary']       = $analysis['summary'];
		$audit['top_flaws']     = $analysis['top_flaws'];
		$audit['wins']          = $analysis['wins'];
		$audit['quick_fix_recommendation'] = $analysis['quick_fix_recommendation'];
		$audit['top_customer_praise']      = isset( $analysis['top_customer_praise'] ) ? $analysis['top_customer_praise'] : '';
		$audit['top_customer_complaint']   = isset( $analysis['top_customer_complaint'] ) ? $analysis['top_customer_complaint'] : '';
		$audit['action_plan']   = ! empty( $analysis['action_plan'] ) ? $analysis['action_plan'] : $fallback['action_plan'];
		$audit['revenue_leaks'] = $fallback['revenue_leaks'];
		$audit['healthy']       = $this->is_healthy( $audit, $threshold );
		if ( $audit['healthy'] ) {
			$audit = $this->apply_healthy( $audit, $fallback );
		}

		set_transient( $cache_key, $audit, self::CACHE_TTL );

		return $audit;
	}

	/**
	 * A business is healthy when it is listed, has a website, scores at or
	 * above the agency's threshold, fails no industry check and has a
	 * workable AI-search readiness score.
	 */
	private function is_healthy( array $audit, $threshold ) {
		if ( ! empty( $audit['is_unlisted'] ) || '' === $audit['website'] || (int) $audit['overall_score'] < $threshold ) {
			return false;
		}
		foreach ( $audit['niche_checks'] as $c ) {
			if ( 'fail' === $c['status'] ) {
				return false;
			}
		}
		return empty( $audit['aeo'] ) || (int) $audit['aeo']['score'] >= 50;
	}

	/**
	 * Swap the repair report for a "keep it this way" one. The AI's customer
	 * praise and complaint (if any) are kept; its problem lists are not.
	 */
	private function apply_healthy( array $audit, array $fallback ) {
		$wins = ( $audit['ai_used'] && ! empty( $audit['wins'] ) ) ? $audit['wins'] : $fallback['real_wins'];
		if ( empty( $wins ) ) {
			$wins = array( 'The business is listed and findable on Google.' );
		}
		$audit['summary'] = sprintf(
			'%1$s scores %2$d out of 100 for local online presence, which is excellent for a business in %3$s. Nothing here is urgent: the job now is keeping it this way.',
			$audit['business_name'],
			(int) $audit['overall_score'],
			$audit['city']
		);
		$audit['wins']                     = array_slice( $wins, 0, 3 );
		$audit['top_flaws']                = array();
		$audit['revenue_leaks']            = array();
		$audit['quick_fix_recommendation'] = '';
		$audit['polish']                   = $fallback['polish'];
		$audit['maintain']                 = array(
			'Reply to every new Google review within two days, good or bad.',
			'Add fresh photos and one update to the Google profile each month.',
			'Re-run this check every month so a slipping score gets caught early.',
		);
		$audit['action_plan']              = array(
			array(
				'phase'   => 'Days 1-7',
				'focus'   => 'Lock in what works',
				'actions' => array(
					'Save this report as your baseline score.',
					'Ask three happy customers for a Google review this week.',
				),
			),
			array(
				'phase'   => 'Days 8-21',
				'focus'   => 'Keep it fresh',
				'actions' => array(
					'Add new photos and a post to your Google profile.',
					'Check the website on a phone and confirm the hours, phone number and prices are current.',
				),
			),
			array(
				'phase'   => 'Days 22-30',
				'focus'   => 'Stay ahead',
				'actions' => array(
					'Run this check again and compare it with your baseline.',
					'Look at what your strongest competitor does that you do not, and pick one thing to match or beat.',
				),
			),
		);
		return $audit;
	}

	/**
	 * Keep a copy of the audit on the server so lead capture can trust it
	 * instead of whatever the browser sends back.
	 */
	public static function store_audit( array $audit ) {
		$id = wp_generate_password( 20, false, false );
		set_transient( 'leadvitals_aid_' . $id, $audit, self::AUDIT_ID_TTL );
		return $id;
	}

	public static function get_stored_audit( $id ) {
		$id = preg_replace( '/[^A-Za-z0-9]/', '', (string) $id );
		if ( '' === $id ) {
			return null;
		}
		$audit = get_transient( 'leadvitals_aid_' . $id );
		return is_array( $audit ) ? $audit : null;
	}

	/* ------------------------------------------------------------------ */
	/* Unlisted business                                                   */
	/* ------------------------------------------------------------------ */

	/**
	 * Google returned nothing that resembles the business. Never an error:
	 * this is the strongest lead there is.
	 */
	private function unlisted_audit( $business_name, $city, $selected, array $seen = array() ) {
		$niche = $selected ? $selected : 'general';

		$summary = sprintf(
			/* translators: 1: business name, 2: city, 3: score */
			__( 'We could not find %1$s on Google Maps in %2$s, so the score is %3$d out of 100. If the spelling is right, customers searching nearby cannot find this business either.', 'leadvitals' ),
			$business_name,
			$city,
			self::UNLISTED_SCORE
		);

		$flaws = array(
			self::UNLISTED_FLAG,
			'Without a verified Google Business Profile the business cannot show up in the map results, in reviews, or in "near me" searches.',
			'Competitors that are listed get the calls and visits that should have gone to this business.',
		);
		$wins = array(
			'A Google Business Profile is free to create.',
			'Verification can often be finished within a couple of weeks.',
			'Once it is live, every other part of local marketing has something to build on.',
		);
		$leaks = array(
			'Anyone who searches for this business or its services on Google Maps sees competitors instead.',
			'There are no reviews or photos for new customers to trust.',
			'Phone calls and direction requests that start on Google Maps never reach the business.',
		);

		$fix = 'Create or claim the Google Business Profile today and finish Google identity verification (video, phone or postcard) so the listing can go live.';

		return array(
			'business_name'  => $business_name,
			'searched_name'  => $business_name,
			'city'           => $city,
			'address'        => '',
			'website'        => '',
			'primary_type'   => '',
			'google_types'   => array(),
			'category_used'  => '',
			'competitor_query' => '',
			'industry'       => $niche,
			'industry_source' => $selected ? 'selected' : 'default',
			'is_unlisted'    => true,
			'healthy'        => false,
			// What Google did return (public business names), so a wrong "not listed" can be diagnosed.
			'google_returned' => array_slice( array_map( 'sanitize_text_field', $seen ), 0, 3 ),
			'critical_flag'  => self::UNLISTED_FLAG,
			'rating'         => 0.0,
			'review_count'   => 0,
			'overall_score'  => self::UNLISTED_SCORE,
			'breakdown'      => array(),
			'pagespeed'      => null,
			'homepage'       => null,
			'aeo'            => null,
			'niche_checks'   => array(),
			'checks_set'     => '',
			'competitors'    => array(),
			'generated_at'   => gmdate( 'c' ),
			'ai_used'        => false,
			'summary'        => $summary,
			'top_flaws'      => $flaws,
			'wins'           => $wins,
			'quick_fix_recommendation' => $fix,
			'top_customer_praise'      => '',
			'top_customer_complaint'   => '',
			'revenue_leaks'  => $leaks,
			'action_plan'    => array(
				array(
					'phase'   => 'Days 1-7',
					'focus'   => 'Get on the map',
					'actions' => array(
						'Search Google Maps for the business name to make sure it is really missing, then claim it if an old listing exists.',
						'Otherwise create a new Google Business Profile with the exact legal name, address, phone, hours and category.',
						'Start Google identity verification and respond to any request for more proof the same day.',
					),
				),
				array(
					'phase'   => 'Days 8-21',
					'focus'   => 'Make the profile worth choosing',
					'actions' => array(
						'Add at least 10 real photos, a full service list and a short description.',
						'Ask every happy customer for a Google review using a direct review link.',
						'Make sure the name, address and phone match everywhere online.',
					),
				),
				array(
					'phase'   => 'Days 22-30',
					'focus'   => 'Be found beyond the map',
					'actions' => array(
						'Build or fix a simple mobile website with a tap-to-call button.',
						'Add local business schema so search engines and AI tools can identify the business.',
						'Run this grader again to see the score move.',
					),
				),
			),
		);
	}

	/* ------------------------------------------------------------------ */
	/* Name matching and niche detection                                   */
	/* ------------------------------------------------------------------ */

	private function name_tokens( $name ) {
		$name = mb_strtolower( (string) $name );
		$name = preg_replace( '/[\'\x{2019}]/u', '', $name );
		$name = preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $name );
		$out  = array();
		$stop = array( 'the', 'and', 'of', 'inc', 'ltd', 'llc', 'co', 'corp', 'company' );
		foreach ( preg_split( '/\s+/', trim( $name ) ) as $t ) {
			if ( mb_strlen( $t ) > 1 && ! in_array( $t, $stop, true ) ) {
				$out[] = $t;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * True when the Google result plausibly is the business the visitor typed.
	 * Text search returns *something* for almost any query, so without this a
	 * typo would grade a stranger's business.
	 */
	private function names_match( $typed, $found ) {
		$a = $this->name_tokens( $typed );
		$b = $this->name_tokens( $found );
		if ( empty( $a ) || empty( $b ) ) {
			return false;
		}
		$common = count( array_intersect( $a, $b ) );
		if ( $common / min( count( $a ), count( $b ) ) >= 0.5 ) {
			return true;
		}
		// Spacing and extras differ a lot between Google and people: "fat burger" vs "Fatburger Medicine Hat".
		$sa = implode( '', $a );
		$sb = implode( '', $b );
		if ( mb_strlen( $sa ) >= 4 && mb_strlen( $sb ) >= 4 && ( false !== strpos( $sb, $sa ) || false !== strpos( $sa, $sb ) ) ) {
			return true;
		}
		similar_text( implode( ' ', $a ), implode( ' ', $b ), $pct );
		return $pct >= 70;
	}

	/** The place's types that say what it does: primaryType first, catch-alls dropped. */
	public function specific_types( array $place ) {
		$all = array_merge( array( $place['type'] ), isset( $place['types'] ) ? $place['types'] : array() );
		return array_values( array_unique( array_diff( array_filter( $all ), self::GENERIC_TYPES ) ) );
	}

	/**
	 * The one type that describes the business. Some listings have no
	 * primaryType, so fall back to the first specific entry in types.
	 */
	private function business_category( array $business ) {
		$types = $this->specific_types( $business );
		return $types ? $types[0] : '';
	}

	/**
	 * The type used to pick the industry. "store" is dropped as a catch-all when
	 * choosing the category, but a listing whose only real type is "store" is
	 * still a shop, so it should get the retail checks rather than the general ones.
	 */
	private function niche_type( array $business, $category ) {
		if ( '' !== $category ) {
			return $category;
		}
		$all = array_merge( array( $business['type'] ), isset( $business['types'] ) ? $business['types'] : array() );
		return in_array( 'store', $all, true ) ? 'store' : '';
	}

	/**
	 * Map Google's primaryType (for example "plumber" or "italian_restaurant")
	 * to one of the industry buckets.
	 */
	private function detect_niche( $type ) {
		$type = strtolower( (string) $type );
		if ( '' === $type ) {
			return 'general';
		}
		// First match wins, so the order matters: food shops before other shops
		// ("coffee_shop"), "_store" before the service words ("health_food_store"),
		// barbers and tattoo shops before the "_shop" catch-all.
		$rules = array(
			array( 'restaurant', '/restaurant|^cafe|cafeteria|coffee|bakery|bagel|^bar$|^bar_|_bar$|^pub$|_pub$|diner|bistro|brewery|winery|distillery|ice_cream|sandwich|burger|pizza|^deli$|donut|dessert|juice|tea_house|acai|meal_|food_court|food_delivery|catering|steak_house|fast_food|food_truck/' ),
			array( 'auto', '/^car_|auto|(^|_)tire|mechanic|body_shop|gas_station|motorcycle|^truck_|electric_vehicle|oil_change|muffler|transmission/' ),
			array( 'retail', '/_store$|^store$|supermarket|market$|shopping_mall|wholesaler|florist|garden_center|dispensary|cannabis|pawn|thrift/' ),
			array( 'pets', '/veterinar|animal_hospital|^pet_|_pet_|^dog_|kennel/' ),
			array( 'beauty', '/barber|beaut|(^|_)hair|nail_salon|^spa$|day_spa|tanning|tattoo|body_art|piercing|makeup|cosmetic|skin_care|waxing|(^|_)lash|(^|_)brow|esthetic|salon/' ),
			array( 'fitness', '/gym|fitness|yoga|pilates|martial_arts|karate|dance|boxing|crossfit|sports_club|sports_coaching|personal_trainer|swimming|climbing|golf|wellness_center/' ),
			array( 'medical', '/doctor|dentist|dental|hospital|physiotherap|chiropract|medical|clinic|optometr|optician|pharmacy|drugstore|orthodont|massage|foot_care|podiatr|psycholog|psychiatr|counsel|therap|audiolog|health/' ),
			array( 'lodging', '/hotel|motel|^inn$|_inn$|lodging|bed_and_breakfast|guest_house|hostel|campground|camping|rv_park|resort|cottage|farmstay|cabin/' ),
			array( 'education', '/school|university|college|tutor|child_care|daycare|day_care|kindergarten|academy|music_(school|lesson|teacher|instructor)|learning|training_center|camp|library/' ),
			array( 'events', '/event|wedding|banquet|venue|photograph|videograph|^dj|disc_jockey|entertain|party|convention|amusement|bowling|escape_room|karaoke|night_club|comedy|concert|theater|theatre|art_studio|art_gallery/' ),
			array( 'professional', '/lawyer|attorney|legal|notary|account|^tax_|insurance|real_estate|financ|^bank$|mortgage|investment|consult|marketing|advertising|architect|engineer|corporate_office|employment|travel_agency|design|software|it_service/' ),
			array( 'trades', '/plumb|electrician|roof|hvac|heating|air_condition|contractor|locksmith|painter|moving|mover|pest|landscap|lawn|gardener|cleaning|cleaner|janitor|maid|handyman|home_improvement|carpent|flooring|garage_door|tree_service|window|glass|fence|paving|concrete|mason|drywall|insulation|septic|gutter|snow|junk|appliance|weld|construction|renovat|remodel/' ),
			array( 'retail', '/_shop$|_boutique$|_outlet$/' ),
		);
		foreach ( $rules as $rule ) {
			if ( preg_match( $rule[1], $type ) ) {
				return $rule[0];
			}
		}
		return 'general';
	}

	/* ------------------------------------------------------------------ */
	/* Google Places                                                       */
	/* ------------------------------------------------------------------ */

	/**
	 * @return array[]|WP_Error Normalised places.
	 */
	public function places_search( $query, $page_size, $api_key, $with_reviews = false ) {
		$response = wp_remote_post(
			self::PLACES_URL,
			array(
				'timeout' => 20,
				'headers' => array(
					'Content-Type'     => 'application/json',
					'X-Goog-Api-Key'   => $api_key,
					'X-Goog-FieldMask' => (string) apply_filters( 'leadvitals_field_mask', self::FIELD_MASK, $with_reviews ),
				),
				'body'    => wp_json_encode(
					array(
						'textQuery'    => $query,
						'pageSize'     => (int) $page_size,
						'languageCode' => 'en',
					)
				),
			)
		);

		$data = $this->decode( $response, 'Google Places' );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$places = array();
		if ( ! empty( $data['places'] ) && is_array( $data['places'] ) ) {
			foreach ( $data['places'] as $p ) {
				$places[] = array(
					'id'      => isset( $p['id'] ) ? sanitize_text_field( $p['id'] ) : '',
					'name'    => isset( $p['displayName']['text'] ) ? sanitize_text_field( $p['displayName']['text'] ) : '',
					'rating'  => isset( $p['rating'] ) ? round( (float) $p['rating'], 1 ) : 0.0,
					'reviews' => isset( $p['userRatingCount'] ) ? (int) $p['userRatingCount'] : 0,
					'website' => isset( $p['websiteUri'] ) ? esc_url_raw( $p['websiteUri'], array( 'http', 'https' ) ) : '',
					'address' => isset( $p['formattedAddress'] ) ? sanitize_text_field( $p['formattedAddress'] ) : '',
					'type'    => isset( $p['primaryType'] ) ? sanitize_key( $p['primaryType'] ) : '',
					'types'   => isset( $p['types'] ) && is_array( $p['types'] ) ? array_slice( array_values( array_filter( array_map( 'sanitize_key', array_filter( $p['types'], 'is_string' ) ) ) ), 0, 20 ) : array(),
					'reviews_sample' => $with_reviews ? (array) apply_filters( 'leadvitals_review_snippets', array(), isset( $p['reviews'] ) ? $p['reviews'] : null ) : array(),
				);
			}
		}
		return $places;
	}

	/* ------------------------------------------------------------------ */
	/* PageSpeed and homepage                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * @return array|null Null when PageSpeed could not be read.
	 */
	private function pagespeed( $url, $api_key ) {
		if ( ! wp_http_validate_url( $url ) ) {
			return null;
		}

		$args = array(
			'url'      => $url,
			'strategy' => 'mobile',
			'category' => 'performance',
		);
		if ( '' !== $api_key ) {
			$args['key'] = $api_key;
		}

		$response = wp_remote_get( add_query_arg( $args, self::PSI_URL ), array( 'timeout' => 60 ) );
		$data     = $this->decode( $response, 'PageSpeed' );
		if ( is_wp_error( $data ) || ! isset( $data['lighthouseResult']['categories']['performance']['score'] ) ) {
			return null;
		}

		$lh  = $data['lighthouseResult'];
		$lcp = isset( $lh['audits']['largest-contentful-paint']['displayValue'] ) ? sanitize_text_field( $lh['audits']['largest-contentful-paint']['displayValue'] ) : '';

		$lcp_seconds = 0.0;
		if ( isset( $lh['audits']['largest-contentful-paint']['numericValue'] ) ) {
			$lcp_seconds = round( (float) $lh['audits']['largest-contentful-paint']['numericValue'] / 1000, 1 );
		} elseif ( preg_match( '/([\d.]+)\s*(ms|s)\b/i', $lcp, $m ) ) {
			$lcp_seconds = round( 'ms' === strtolower( $m[2] ) ? (float) $m[1] / 1000 : (float) $m[1], 1 );
		}

		return array(
			'score'       => (int) round( (float) $lh['categories']['performance']['score'] * 100 ),
			'fcp'         => isset( $lh['audits']['first-contentful-paint']['displayValue'] ) ? sanitize_text_field( $lh['audits']['first-contentful-paint']['displayValue'] ) : '',
			'lcp'         => $lcp,
			'lcp_seconds' => max( 0, min( 60, $lcp_seconds ) ),
		);
	}

	/**
	 * @return array|null Null when the homepage could not be fetched.
	 */
	private function homepage_check( $url ) {
		if ( ! wp_http_validate_url( $url ) ) {
			return null;
		}

		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 15,
				'redirection'         => 4,
				'limit_response_size' => 1048576,
				'user-agent'          => 'Mozilla/5.0 (compatible; LeadVitals/' . LEADVITALS_VERSION . '; +' . home_url( '/' ) . ')',
			)
		);
		if ( is_wp_error( $response ) || (int) wp_remote_retrieve_response_code( $response ) >= 400 ) {
			return null;
		}

		$html = (string) wp_remote_retrieve_body( $response );
		if ( '' === $html ) {
			return null;
		}

		$has_title = (bool) preg_match( '/<title[^>]*>\s*[^<\s][^<]*<\/title>/i', $html );

		$has_desc = (bool) (
			preg_match( '/<meta\s[^>]*name=["\']description["\'][^>]*content=["\'][^"\']+["\']/i', $html ) ||
			preg_match( '/<meta\s[^>]*content=["\'][^"\']+["\'][^>]*name=["\']description["\']/i', $html )
		);

		return array(
			'title'         => $has_title,
			'description'   => $has_desc,
			'schema'        => (bool) preg_match( '/<script[^>]+type=["\']application\/ld\+json["\']/i', $html ),
			'click_to_call' => (bool) preg_match( '/href=["\']\s*tel:/i', $html ),
			'viewport'      => (bool) preg_match( '/<meta\s[^>]*name=["\']viewport["\']/i', $html ),
			'schema_info'   => $this->parse_schema( $html ),
			'signals'       => $this->industry_signals( $html ),
		);
	}

	/**
	 * Read the JSON-LD blocks and note which entities exist. Handles @graph
	 * and nested objects.
	 */
	private function parse_schema( $html ) {
		$local_types = array(
			'LocalBusiness', 'Restaurant', 'FoodEstablishment', 'CafeOrCoffeeShop', 'BarOrPub', 'Bakery', 'Dentist', 'Physician',
			'MedicalBusiness', 'MedicalClinic', 'Plumber', 'Electrician', 'HVACBusiness', 'RoofingContractor', 'GeneralContractor',
			'HomeAndConstructionBusiness', 'Locksmith', 'MovingCompany', 'AutoRepair', 'AutoDealer', 'AutomotiveBusiness', 'AutoWash',
			'Store', 'ProfessionalService', 'LegalService', 'HealthAndBeautyBusiness', 'BeautySalon', 'HairSalon', 'DaySpa',
			'LodgingBusiness', 'Hotel', 'Pharmacy', 'Optician', 'VeterinaryCare', 'ChildCare', 'FinancialService', 'RealEstateAgent',
			'AccountingService', 'SportsActivityLocation', 'EntertainmentBusiness', 'PetStore', 'Florist', 'GroceryStore',
		);

		$nodes = array();
		if ( preg_match_all( '#<script[^>]+type=["\']application/ld\+json["\'][^>]*>(.*?)</script>#is', $html, $m ) ) {
			foreach ( array_slice( $m[1], 0, 20 ) as $raw ) {
				$json = json_decode( trim( preg_replace( '/^\xEF\xBB\xBF/', '', $raw ) ), true );
				if ( is_array( $json ) ) {
					$this->collect_nodes( $json, $nodes, 0 );
				}
			}
		}

		$types        = array();
		$local_node   = null;
		$has_address  = false;
		$has_faq      = false;
		$has_org      = false;

		foreach ( $nodes as $node ) {
			foreach ( $node['types'] as $t ) {
				$types[ $t ] = true;
				if ( null === $local_node && in_array( $t, $local_types, true ) ) {
					$local_node = $node['data'];
				}
				if ( in_array( $t, $local_types, true ) || in_array( $t, array( 'Organization', 'Corporation', 'NGO', 'OnlineBusiness' ), true ) ) {
					$has_org = true;
				}
				if ( 'PostalAddress' === $t ) {
					$has_address = true;
				}
				if ( 'FAQPage' === $t ) {
					$has_faq = true;
				}
			}
		}

		$has = static function ( $data, $keys ) {
			foreach ( $keys as $k ) {
				if ( ! empty( $data[ $k ] ) ) {
					return true;
				}
			}
			return false;
		};

		return array(
			'types'       => array_slice( array_map( 'sanitize_text_field', array_keys( $types ) ), 0, 15 ),
			'local'       => null !== $local_node,
			'organization' => $has_org,
			'address'     => $has_address,
			'faq'         => $has_faq,
			'phone'       => null !== $local_node && $has( $local_node, array( 'telephone' ) ),
			'hours'       => null !== $local_node && $has( $local_node, array( 'openingHours', 'openingHoursSpecification' ) ),
			'links'       => null !== $local_node && $has( $local_node, array( 'sameAs', 'geo', 'hasMap' ) ),
		);
	}

	private function collect_nodes( array $data, array &$nodes, $depth ) {
		if ( $depth > 8 || count( $nodes ) > 200 ) {
			return;
		}
		if ( isset( $data['@type'] ) ) {
			$types = array();
			foreach ( (array) $data['@type'] as $t ) {
				if ( is_string( $t ) ) {
					$types[] = preg_replace( '#^https?://schema\.org/#i', '', $t );
				}
			}
			if ( $types ) {
				$nodes[] = array(
					'types' => $types,
					'data'  => $data,
				);
			}
		}
		foreach ( $data as $value ) {
			if ( is_array( $value ) ) {
				$this->collect_nodes( $value, $nodes, $depth + 1 );
			}
		}
	}

	/**
	 * Cheap text-pattern checks for the industry part of the audit. These read
	 * static HTML only, so a site built entirely by JavaScript can fool them.
	 * Pro adds the signals its industry packs need.
	 */
	private function industry_signals( $html ) {
		// A space after every tag, so minified pages do not glue words together ("todaytestimonials").
		$text = strtolower( wp_strip_all_tags( str_replace( '>', '> ', $html ) ) );

		$signals = array(
			'quote' => (bool) preg_match( '/(free|instant|online) (estimate|quote)|get (an? |your )?(free )?(quote|estimate)|request (an? )?(quote|estimate)/', $text ),
		);
		$signals = apply_filters( 'leadvitals_homepage_signals', $signals, $html, $text );
		return is_array( $signals ) ? $signals : array();
	}

	/* ------------------------------------------------------------------ */
	/* AEO and industry checks                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * AI Search Readiness, 0 to 100: how clearly the site tells search
	 * engines and AI answer tools who the business is, where it is and what
	 * questions it answers.
	 *
	 * @return array|null Null when the site could not be read.
	 */
	private function aeo( array $business, $dom ) {
		$has_site = '' !== $business['website'];

		if ( $has_site && null === $dom ) {
			return null;
		}

		$s = ( $dom && ! empty( $dom['schema_info'] ) ) ? $dom['schema_info'] : array();
		$g = static function ( $k ) use ( $s ) {
			return ! empty( $s[ $k ] );
		};

		$checks = array(
			$this->aeo_item( 'local', 'LocalBusiness entity', 30, $g( 'local' ), 'Add LocalBusiness (or a more specific type such as Restaurant or Plumber) schema to the homepage.' ),
			$this->aeo_item( 'address', 'PostalAddress', 20, $g( 'address' ), 'Include a full PostalAddress in the schema so AI tools can place the business on a map.' ),
			$this->aeo_item( 'faq', 'FAQPage content', 20, $g( 'faq' ), 'Add an FAQ section marked up with FAQPage schema so AI answers can quote the business.' ),
			$this->aeo_item( 'organization', 'Organization identity', 10, $g( 'organization' ), 'Add Organization details (name, logo, website) so the brand is recognised as one entity.' ),
			$this->aeo_item( 'phone', 'Phone in schema', 7, $g( 'phone' ), 'Put the phone number in the schema, not only in the page text.' ),
			$this->aeo_item( 'hours', 'Opening hours in schema', 7, $g( 'hours' ), 'Add opening hours to the schema so assistants can answer "are they open now".' ),
			$this->aeo_item( 'links', 'Profile links or location', 6, $g( 'links' ), 'Add sameAs links (Google profile, social pages) or geo coordinates to the schema.' ),
		);

		$score = 0;
		foreach ( $checks as $c ) {
			$score += $c['earned'];
		}

		return array(
			'score'  => min( 100, $score ),
			'checks' => $checks,
			'types'  => isset( $s['types'] ) ? $s['types'] : array(),
		);
	}

	private function aeo_item( $key, $label, $max, $ok, $hint ) {
		return array(
			'key'    => $key,
			'label'  => $label,
			'max'    => $max,
			'earned' => $ok ? $max : 0,
			'ok'     => (bool) $ok,
			'hint'   => $hint,
		);
	}

	/**
	 * Check lists by industry. Each check is (signal key, label, true when
	 * finding the signal is bad, hint, and optionally a second signal that
	 * makes a bad signal pass anyway). The free plugin runs the general list
	 * for every business; Pro adds a pack per industry.
	 */
	private function niche_defs() {
		$defs = array(
			'general' => array(
				array( 'quote', 'Instant estimate or quote', false, 'There is no way to request an estimate or quote online, so visitors leave to ask a competitor.' ),
			),
		);
		$defs = apply_filters( 'leadvitals_niche_defs', $defs );
		return ( is_array( $defs ) && isset( $defs['general'] ) ) ? $defs : array( 'general' => array() );
	}

	/** Which check list an industry gets. */
	private function checks_set( $niche ) {
		$defs = $this->niche_defs();
		return isset( $defs[ $niche ] ) ? $niche : 'general';
	}

	/**
	 * Industry-specific checks. Status is pass, fail or unknown (the site
	 * could not be read).
	 */
	private function niche_checks( $niche, $has_site, $dom ) {
		$defs = $this->niche_defs();
		$list = isset( $defs[ $niche ] ) ? $defs[ $niche ] : $defs['general'];

		$out = array();
		foreach ( $list as $d ) {
			list( $key, $label, $negative, $hint ) = $d;
			$rescue = isset( $d[4] ) ? $d[4] : '';

			if ( ! $has_site ) {
				$status = 'fail';
				$hint   = 'There is no website on the Google profile, so this cannot be offered.';
			} elseif ( null === $dom ) {
				$status = 'unknown';
			} else {
				$sig = ! empty( $dom['signals'][ $key ] );
				if ( $negative ) {
					$pass = ! $sig || ( '' !== $rescue && ! empty( $dom['signals'][ $rescue ] ) );
				} else {
					$pass = $sig;
				}
				$status = $pass ? 'pass' : 'fail';
			}

			$out[] = array(
				'key'    => $key,
				'label'  => $label,
				'status' => $status,
				'hint'   => $hint,
			);
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Scoring                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Rubric, 100 points in total. A part that could not be measured (the
	 * website exists but PageSpeed or the homepage fetch failed) is left out
	 * and the score is scaled over what could be measured. A business with no
	 * website scores zero on every website part. AEO and the industry checks
	 * are reported separately and do not change this score.
	 */
	private function score( array $business, $speed, $dom ) {
		$has_site = '' !== $business['website'];
		$items    = array();

		$reviews = $business['reviews'];
		$items[] = $this->item( 'reviews', 'Google reviews', $reviews >= 50 ? 15 : ( $reviews >= 20 ? 8 : 0 ), 15, true );

		$rating  = $business['rating'];
		$items[] = $this->item( 'rating', 'Average rating', $rating >= 4.2 ? 15 : ( $rating >= 3.8 ? 8 : 0 ), 15, true );

		$items[] = $this->item( 'profile', 'Complete Google profile', ( $has_site && '' !== $business['address'] ) ? 10 : 0, 10, true );

		$items[] = $this->item(
			'speed',
			'Mobile speed',
			( $has_site && $speed ) ? (int) round( 30 * min( 100, max( 0, $speed['score'] ) ) / 100 ) : 0,
			30,
			! $has_site || null !== $speed
		);

		$dom_ok = ! $has_site || null !== $dom;
		$items[] = $this->item( 'call', 'Click-to-call button', ( $dom && $dom['click_to_call'] ) ? 10 : 0, 10, $dom_ok );
		$items[] = $this->item( 'viewport', 'Mobile-friendly layout tag', ( $dom && $dom['viewport'] ) ? 10 : 0, 10, $dom_ok );

		$seo = 0;
		if ( $dom ) {
			$seo = ( $dom['schema'] ? 4 : 0 ) + ( $dom['title'] ? 3 : 0 ) + ( $dom['description'] ? 3 : 0 );
		}
		$items[] = $this->item( 'seo', 'Schema and meta tags', $seo, 10, $dom_ok );

		$earned = 0;
		$max    = 0;
		foreach ( $items as $i ) {
			if ( $i['available'] ) {
				$earned += $i['earned'];
				$max    += $i['max'];
			}
		}

		return array(
			'score'     => $max > 0 ? (int) round( $earned / $max * 100 ) : 0,
			'breakdown' => $items,
		);
	}

	private function item( $key, $label, $earned, $max, $available ) {
		return array(
			'key'       => $key,
			'label'     => $label,
			'earned'    => (int) $earned,
			'max'       => (int) $max,
			'available' => (bool) $available,
		);
	}

	/* ------------------------------------------------------------------ */
	/* Written analysis                                                    */
	/* ------------------------------------------------------------------ */

	private function fix_text() {
		return array(
			'reviews'  => 'Start a simple review request routine: send every happy customer a direct Google review link the same day.',
			'rating'   => 'Reply to every review, fix the issues unhappy customers name, and ask satisfied customers to review.',
			'profile'  => 'Complete the Google Business Profile with a website, full address, hours, services and photos.',
			'speed'    => 'Compress images and remove unused plugins and scripts so the mobile page loads in under three seconds.',
			'call'     => 'Add a large tap-to-call button at the top of every page of the website.',
			'viewport' => 'Add the mobile viewport tag and make sure the layout fits a phone screen.',
			'seo'      => 'Add a clear page title, a meta description and local business schema to the homepage.',
		);
	}

	/**
	 * Plain-language analysis built straight from the numbers. Used for every
	 * free report, when Pro's AI analysis is off or fails, and for the
	 * revenue-leak list and the 30-day plan.
	 */
	private function rule_based_analysis( array $audit ) {
		$flaw_text = array(
			'reviews'  => 'Too few Google reviews, so people choose the competitors who look more trusted.',
			'rating'   => 'The average rating sits below what most customers will pick without a second look.',
			'profile'  => 'The Google profile is missing a website or address, so it looks unfinished.',
			'speed'    => 'The website loads slowly on a phone, and most local searches happen on a phone.',
			'call'     => 'There is no tap-to-call button on the website, so mobile visitors have to hunt for a number.',
			'viewport' => 'The site is not set up properly for phone screens.',
			'seo'      => 'Search engines are missing basic information (page title, description or business schema).',
		);
		$win_text = array(
			'reviews'  => 'A strong base of Google reviews that builds trust.',
			'rating'   => 'A high average rating customers can see at a glance.',
			'profile'  => 'A complete Google profile with a website and address.',
			'speed'    => 'The website loads quickly on mobile.',
			'call'     => 'The website has a tap-to-call button for mobile visitors.',
			'viewport' => 'The site is set up properly for phone screens.',
			'seo'      => 'Page titles, descriptions and schema give search engines what they need.',
		);
		$leak_text = array(
			'reviews'  => 'Searchers compare review counts first. Fewer reviews than the top three competitors sends those calls and visits to them.',
			'rating'   => 'A rating below 4.2 stars makes many people skip the listing without clicking.',
			'profile'  => 'An incomplete profile gets shown less often and clicked less when it is shown.',
			'speed'    => 'Slow mobile pages lose visitors before they ever see the offer.',
			'call'     => 'Every mobile visitor who cannot call in one tap is a lost phone call.',
			'viewport' => 'Pages that are not mobile-ready are harder to read and get ranked lower on phones.',
			'seo'      => 'Missing page titles, descriptions and schema make the site harder to find in search.',
		);

		$flaws = array();
		$wins  = array();
		$leaks = array();
		$lost  = array();

		foreach ( $audit['breakdown'] as $i ) {
			if ( ! $i['available'] ) {
				continue;
			}
			$gap = $i['max'] - $i['earned'];
			if ( $gap > 0 ) {
				$lost[ $i['key'] ] = $gap;
			}
			if ( $i['earned'] >= $i['max'] * 0.8 ) {
				$wins[] = $win_text[ $i['key'] ];
			}
		}
		arsort( $lost );
		foreach ( array_keys( $lost ) as $key ) {
			$flaws[] = $flaw_text[ $key ];
			$leaks[] = $leak_text[ $key ];
		}

		// Failed industry checks and weak AI-search readiness get a seat too.
		$extra_flaws = array();
		$extra_fixes = array();
		foreach ( $audit['niche_checks'] as $c ) {
			if ( 'fail' === $c['status'] && '' !== $audit['website'] ) {
				$extra_flaws[] = $c['hint'];
				$extra_fixes[] = $c['hint'];
			}
		}
		if ( ! empty( $audit['aeo'] ) && $audit['aeo']['score'] < 50 ) {
			$extra_flaws[] = sprintf( 'AI search tools and Google AI Overviews cannot clearly tell who this business is: AI Search Readiness is only %d out of 100.', $audit['aeo']['score'] );
		}
		if ( $extra_flaws ) {
			array_splice( $flaws, min( 1, count( $flaws ) ), 0, $extra_flaws );
			array_splice( $leaks, min( 1, count( $leaks ) ), 0, array_slice( $extra_flaws, 0, 2 ) );
		}

		if ( '' === $audit['website'] ) {
			array_unshift( $flaws, 'No website is listed on the Google profile, so there is nowhere to send people who want to know more.' );
			array_unshift( $leaks, 'Customers who want to check prices, hours or services before calling have nowhere to go, and they pick a competitor.' );
		}

		$real_wins = $wins;

		$generic_wins = array(
			'The business is listed and findable on Google.',
			'There is room to improve quickly, since the biggest gaps are all fixable.',
			'Competitors in the area leave plenty of room to stand out.',
		);
		foreach ( $generic_wins as $g ) {
			if ( count( $wins ) >= 3 ) {
				break;
			}
			$wins[] = $g;
		}
		$generic_flaws = array(
			'Little visible difference from the competitors around you.',
			'The next step for a customer is not obvious on the profile or website.',
			'There is no clear sign of fresh activity for customers to trust.',
		);
		foreach ( $generic_flaws as $g ) {
			if ( count( $flaws ) >= 3 ) {
				break;
			}
			$flaws[] = $g;
		}

		$score   = (int) $audit['overall_score'];
		$bucket  = $score >= 75 ? 'solid' : ( $score >= 50 ? 'average' : 'weak' );
		$summary = sprintf(
			'%1$s scores %2$d out of 100 for local online presence, which is %3$s for a business in %4$s.',
			$audit['business_name'],
			$score,
			$bucket,
			$audit['city']
		);

		$fixes = $this->fix_text();
		$keys  = array_keys( $lost );
		$quick = ! empty( $keys ) ? $fixes[ $keys[0] ] : 'Keep collecting reviews and keep the Google profile and website up to date.';

		// 30-day plan: biggest rubric gaps first, then industry fixes, then AI search.
		$p1 = array();
		$p2 = array();
		foreach ( $keys as $n => $k ) {
			if ( $n < 2 ) {
				$p1[] = $fixes[ $k ];
			} elseif ( $n < 4 ) {
				$p2[] = $fixes[ $k ];
			}
		}
		foreach ( array_slice( $extra_fixes, 0, 2 ) as $f ) {
			$p2[] = $f;
		}
		if ( empty( $p1 ) ) {
			$p1[] = 'Review the Google profile and make sure every field, photo and service is filled in.';
		}
		if ( empty( $p2 ) ) {
			$p2[] = 'Ask every happy customer for a Google review and reply to each one within two days.';
		}
		$p3 = array(
			'Add LocalBusiness and FAQPage schema to the homepage so search engines and AI tools can read it.',
			'Publish a short FAQ page that answers the five questions customers ask most.',
			'Run this grader again and compare the score.',
		);

		return array(
			'summary'                  => $summary,
			'top_flaws'                => array_slice( $flaws, 0, 3 ),
			'wins'                     => array_slice( $wins, 0, 3 ),
			'quick_fix_recommendation' => $quick,
			'revenue_leaks'            => array_slice( $leaks, 0, 4 ),
			'real_wins'                => array_slice( $real_wins, 0, 3 ),
			'polish'                   => array_slice( array_map( static function ( $k ) use ( $fixes ) {
				return $fixes[ $k ];
			}, $keys ), 0, 2 ),
			'top_customer_praise'      => '',
			'top_customer_complaint'   => '',
			'action_plan'              => array(
				array(
					'phase'   => 'Days 1-7',
					'focus'   => 'Quick wins',
					'actions' => array_slice( $p1, 0, 3 ),
				),
				array(
					'phase'   => 'Days 8-21',
					'focus'   => 'Build trust and conversions',
					'actions' => array_slice( $p2, 0, 3 ),
				),
				array(
					'phase'   => 'Days 22-30',
					'focus'   => 'Get found by Google and AI search',
					'actions' => $p3,
				),
			),
		);
	}

	/* ------------------------------------------------------------------ */
	/* HTTP helper                                                         */
	/* ------------------------------------------------------------------ */

	/**
	 * Turn a wp_remote_* response into decoded JSON or a WP_Error.
	 *
	 * @return array|WP_Error
	 */
	public function decode( $response, $service ) {
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'leadvitals_http', sprintf( '%s request failed: %s', $service, $response->get_error_message() ), array( 'status' => 502 ) );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code < 200 || $code >= 300 || ! is_array( $body ) ) {
			$detail = ( is_array( $body ) && isset( $body['error']['message'] ) ) ? (string) $body['error']['message'] : 'HTTP ' . $code;
			// Detail goes to the log only, never to the visitor.
			if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
				error_log( '[LeadVitals] ' . $service . ': ' . $detail ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			}
			$public = 'Google Places' === $service
				? __( 'We could not reach Google right now. Please try again in a minute.', 'leadvitals' )
				: sprintf( /* translators: %s: service name */ __( '%s is temporarily unavailable.', 'leadvitals' ), $service );
			return new WP_Error( 'leadvitals_upstream', $public, array( 'status' => 502 ) );
		}

		return $body;
	}
}
