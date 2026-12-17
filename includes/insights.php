<?php
/**
 * Website performance: a Site Kit-style report page (Dashboard → Website performance) and a summary
 * card on the branded dashboard (IC Menu Manager 1.5.2+ card slot), from Google Analytics,
 * Search Console and PageSpeed Insights.
 *
 * The figures come from the website's private /api/insights/* addresses (src/lib/google/ in the
 * website starter), which hold the Google keys: WordPress only gets numbers.
 */

defined( 'ABSPATH' ) || exit;

/* ---------------------------------------------------------------- connection */

/** The website's address, and the headers that prove WordPress is asking (the shared secret). */
function ic_insights_connection() {
	$secret = ic_core_setting( 'REVALIDATE_SECRET' );
	return array(
		'url'     => ic_core_frontend_url(),
		'headers' => $secret ? ic_core_frontend_headers( array( 'x-revalidate-secret' => $secret ) ) : array(),
	);
}

/* ---------------------------------------------------------------- settings */

const IC_INSIGHTS_PAGE         = 'ic-website-performance';
const IC_INSIGHTS_SPEED_OPTION = 'ic_insights_speed';
const IC_INSIGHTS_SPEED_EVENT  = 'ic_insights_speed_check';

/* ---------------------------------------------------------------- fetching and saving the figures */

/** One private address on the website. Always returns an array with 'ok' (and 'reason' when not ok). */
function ic_insights_request( $part, $timeout = 20 ) {
	$c = ic_insights_connection();
	if ( empty( $c['url'] ) || empty( $c['headers'] ) ) {
		return array( 'ok' => false, 'reason' => 'The website address or shared secret is missing from wp-config.php.' );
	}
	$response = wp_remote_get( $c['url'] . '/api/insights/' . $part, array( 'timeout' => $timeout, 'headers' => $c['headers'] ) );
	if ( is_wp_error( $response ) ) {
		return array( 'ok' => false, 'reason' => 'The website did not answer: ' . $response->get_error_message() );
	}
	$data = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( ! is_array( $data ) || empty( $data['ok'] ) ) {
		$reason = is_array( $data ) && ! empty( $data['reason'] ) ? $data['reason'] : 'The website answered ' . wp_remote_retrieve_response_code( $response ) . '.';
		$notice = is_array( $data ) && ! empty( $data['notice'] ) ? (string) $data['notice'] : '';
		return array( 'ok' => false, 'reason' => $reason, 'notice' => $notice );
	}
	return $data;
}

/** Analytics or Search Console figures: saved for 6 hours, or 15 minutes after a failure. */
function ic_insights_get( $part ) {
	$key    = 'ic_insights_' . $part;
	$cached = get_transient( $key );
	if ( is_array( $cached ) ) {
		return $cached;
	}
	$data = ic_insights_request( $part );
	set_transient( $key, $data, $data['ok'] ? 6 * HOUR_IN_SECONDS : 15 * MINUTE_IN_SECONDS );
	if ( ! $data['ok'] ) {
		error_log( '[ic-insights] ' . $part . ': ' . $data['reason'] );
	}
	return $data;
}

/* The speed test takes 20 to 40 seconds, so it runs once a day in the background. */
add_action( 'init', 'ic_insights_schedule_speed_check' );
function ic_insights_schedule_speed_check() {
	if ( ! wp_next_scheduled( IC_INSIGHTS_SPEED_EVENT ) ) {
		wp_schedule_event( time() + MINUTE_IN_SECONDS, 'daily', IC_INSIGHTS_SPEED_EVENT );
	}
}

add_action( IC_INSIGHTS_SPEED_EVENT, 'ic_insights_run_speed_check' );
function ic_insights_run_speed_check() {
	$saved  = get_option( IC_INSIGHTS_SPEED_OPTION, array() );
	$result = ic_insights_request( 'speed', 120 );
	if ( $result['ok'] ) {
		$saved = array( 'data' => $result, 'error' => '' );
	} else {
		// Keep the last good result; remember why this check failed.
		$saved['error'] = $result['reason'];
		error_log( '[ic-insights] speed: ' . $result['reason'] );
	}
	update_option( IC_INSIGHTS_SPEED_OPTION, $saved, false );
}

/* "Refresh now": forget the saved figures and run a speed test straight away (in the background). */
add_action( 'admin_post_ic_insights_refresh', 'ic_insights_refresh' );
function ic_insights_refresh() {
	if ( ! current_user_can( 'edit_pages' ) ) {
		wp_die( esc_html__( 'Sorry, you are not allowed to do that.' ) );
	}
	check_admin_referer( 'ic_insights_refresh' );
	delete_transient( 'ic_insights_analytics' );
	delete_transient( 'ic_insights_search' );
	$saved            = get_option( IC_INSIGHTS_SPEED_OPTION, array() );
	$saved['pending'] = time();
	update_option( IC_INSIGHTS_SPEED_OPTION, $saved, false );
	wp_schedule_single_event( time(), IC_INSIGHTS_SPEED_EVENT . '_now' );
	spawn_cron();
	wp_safe_redirect( admin_url( 'index.php?page=' . IC_INSIGHTS_PAGE . '&refreshed=1' ) );
	exit;
}
add_action( IC_INSIGHTS_SPEED_EVENT . '_now', 'ic_insights_run_speed_check_now' );
function ic_insights_run_speed_check_now() {
	ic_insights_run_speed_check();
	$saved = get_option( IC_INSIGHTS_SPEED_OPTION, array() );
	unset( $saved['pending'] );
	update_option( IC_INSIGHTS_SPEED_OPTION, $saved, false );
}

/* ---------------------------------------------------------------- plain-words names */

/** "Home", "Contact & Booking", "Colette McLaren"… from a website address, by looking it up in WordPress. */
function ic_insights_page_name( $path ) {
	$path = '/' . trim( (string) $path, '/' );
	$name = $path;
	if ( '/' === $path ) {
		$name = 'Home';
	} else {
		$page = get_page_by_path( trim( $path, '/' ) );
		if ( $page ) {
			$name = get_the_title( $page );
		} else {
			// Any public content type whose web address ends in this slug (a team member, a service…).
			$parts = explode( '/', trim( $path, '/' ) );
			$posts = get_posts(
				array(
					'name'        => sanitize_title( end( $parts ) ),
					'post_type'   => array_values( get_post_types( array( 'public' => true ) ) ),
					'post_status' => 'publish',
					'numberposts' => 1,
				)
			);
			if ( $posts ) {
				$name = get_the_title( $posts[0] );
			} elseif ( 1 === count( $parts ) ) {
				// A listing page such as /our-team: use its content type's name if one matches.
				foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
					if ( ! empty( $type->rewrite['slug'] ) && $type->rewrite['slug'] === $parts[0] ) {
						$name = $type->labels->name;
					}
				}
			}
		}
	}
	/** Lets a site rename a page in the report: add_filter( 'ic_insights_page_name', fn( $name, $path ) => … ). */
	return apply_filters( 'ic_insights_page_name', $name, $path );
}

/** Google Analytics' channel groups ("Organic Search"…) in plain words. */
function ic_insights_channel_name( $channel ) {
	$names = array(
		'Organic Search' => 'Search engines (Google, Bing…)',
		'Direct'         => 'Typed the address or a bookmark',
		'AI Assistant'   => 'AI assistants (ChatGPT and others)',
		'Organic Social' => 'Social media',
		'Referral'       => 'A link on another website',
		'Organic Maps'   => 'Google Maps',
		'Paid Search'    => 'Search adverts',
		'Paid Social'    => 'Social media adverts',
		'Email'          => 'Email',
		'Organic Video'  => 'Video sites',
		'Unassigned'     => 'Unknown',
	);
	return isset( $names[ $channel ] ) ? $names[ $channel ] : (string) $channel;
}

function ic_insights_device_name( $device ) {
	$names = array(
		'mobile'  => 'Phones',
		'desktop' => 'Computers',
		'tablet'  => 'Tablets',
	);
	return isset( $names[ $device ] ) ? $names[ $device ] : ucfirst( (string) $device );
}

/* ---------------------------------------------------------------- small formatting helpers */

/** "1m 12s" from seconds. */
function ic_insights_duration( $seconds ) {
	$seconds = (int) round( $seconds );
	return $seconds >= 60 ? floor( $seconds / 60 ) . 'm ' . ( $seconds % 60 ) . 's' : $seconds . 's';
}

/** "16 Dec" from YYYY-MM-DD. */
function ic_insights_day( $date ) {
	return wp_date( 'j M', strtotime( $date . ' 12:00' ) );
}

/** Any YYYY-MM-DD dates in a sentence from the website, written as "19 Dec". */
function ic_insights_dates_in_words( $text ) {
	return preg_replace_callback( '/\b\d{4}-\d{2}-\d{2}\b/', fn( $m ) => ic_insights_day( $m[0] ), $text );
}

/** "Last 28 days", or "Since 16 Dec" while the figures are newer than that. */
function ic_insights_period( $data ) {
	if ( isset( $data['periodDays'] ) && (int) $data['periodDays'] < 28 ) {
		return 'Since ' . ic_insights_day( $data['startDate'] );
	}
	return 'Last 28 days';
}

/** Rows renamed, merged by name, Google's catch-all rows skipped, biggest first. */
function ic_insights_rank( $rows, $namer, $field = 'visitors' ) {
	$merged = array();
	foreach ( (array) $rows as $row ) {
		if ( ! isset( $row['name'] ) || in_array( $row['name'], array( '', '(other)', '(not set)' ), true ) ) {
			continue;
		}
		$name            = $namer ? call_user_func( $namer, $row['name'] ) : $row['name'];
		$merged[ $name ] = ( isset( $merged[ $name ] ) ? $merged[ $name ] : 0 ) + (int) $row[ $field ];
	}
	arsort( $merged );
	return $merged;
}

/** The change against the period before, as an arrow and %, with words for screen readers. */
function ic_insights_change( $now, $before ) {
	if ( null === $before || $before <= 0 ) {
		return '';
	}
	$pct = (int) round( ( $now - $before ) / $before * 100 );
	$up  = $pct >= 0;
	return '<span class="ici-change ' . ( $up ? 'ici-up' : 'ici-down' ) . '">'
		. '<span class="dashicons dashicons-arrow-' . ( $up ? 'up' : 'down' ) . '-alt" aria-hidden="true"></span>'
		. '<span aria-hidden="true">' . esc_html( abs( $pct ) . '%' ) . '</span>'
		. '<span class="screen-reader-text">' . esc_html( ( $up ? 'Up ' : 'Down ' ) . abs( $pct ) . '% on the 28 days before' ) . '</span>'
		. '</span>';
}

/** One figure: the number, its label and the change. */
function ic_insights_stat( $label, $value, $change = '', $class = '' ) {
	return '<div class="ici-stat ' . esc_attr( $class ) . '"><span class="ici-num">' . esc_html( $value ) . '</span>'
		. '<span class="ici-label">' . esc_html( $label ) . '</span>' . $change . '</div>';
}

/** "Source: Google Analytics ↗" at the foot of a panel. */
function ic_insights_source( $label, $url ) {
	return '<p class="ici-source"><a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( $label )
		. ' <span class="dashicons dashicons-external" aria-hidden="true"></span><span class="screen-reader-text"> (opens in a new tab)</span></a></p>';
}

function ic_insights_ga_url( $property_id ) {
	return 'https://analytics.google.com/analytics/web/#/p' . rawurlencode( (string) $property_id ) . '/reports/intelligenthome';
}

function ic_insights_sc_url( $site ) {
	return 'https://search.google.com/search-console/performance/search-analytics?resource_id=' . rawurlencode( (string) $site );
}

/** The "not available" message; admins also see Google's or the website's reason. */
function ic_insights_unavailable( $what, $data ) {
	if ( ! empty( $data['notice'] ) ) { // Not a fault: Google just has nothing yet. Plain words, for everyone.
		return '<p class="ici-muted">' . esc_html( ic_insights_dates_in_words( $data['notice'] ) ) . '</p>';
	}
	$html = '<p class="ici-muted">' . esc_html( $what ) . ' aren\'t available right now.</p>';
	if ( current_user_can( 'manage_options' ) && ! empty( $data['reason'] ) ) {
		$html .= '<p class="ici-reason">' . esc_html( $data['reason'] ) . '</p>';
	}
	return $html;
}

/* ---------------------------------------------------------------- line chart (drawn here: no chart library) */

/**
 * A line chart of daily figures. $now and $before are lists of [ 'date' => YYYY-MM-DD, $field => n ];
 * $before (the period before, dashed) may be null. Comes with a hidden table for screen readers.
 */
function ic_insights_chart( $now, $before, $field, $label ) {
	// The drawing stretches to the panel's width at a fixed height, so lines keep their thickness
	// (non-scaling-stroke) and the axis labels are ordinary text that stays the same size on any screen.
	$w      = 1000;
	$h      = 100;
	$values = array_map( fn( $d ) => (int) $d[ $field ], (array) $now );
	$older  = $before ? array_map( fn( $d ) => (int) $d[ $field ], $before ) : array();
	$max    = max( 1, max( array_merge( $values, $older, array( 0 ) ) ) );
	$step   = $max <= 4 ? 1 : ceil( $max / 4 / pow( 10, floor( log10( $max / 4 ) ) ) ) * pow( 10, floor( log10( $max / 4 ) ) );
	$max    = $step * ceil( $max / $step );
	$count  = max( count( $values ), count( $older ) );
	$x      = fn( $i ) => $count > 1 ? $i * $w / ( $count - 1 ) : $w / 2;
	$y      = fn( $v ) => $h * ( 1 - $v / $max );
	$path   = function ( $list ) use ( $x, $y ) {
		$d = '';
		foreach ( $list as $i => $v ) {
			$d .= ( $i ? 'L' : 'M' ) . round( $x( $i ), 1 ) . ' ' . round( $y( $v ), 1 );
		}
		return $d;
	};

	$yaxis = '<div class="ici-yaxis" aria-hidden="true">';
	$svg   = '<svg class="ici-chart" viewBox="0 0 ' . $w . ' ' . $h . '" preserveAspectRatio="none" role="img" aria-label="' . esc_attr( $label . ' per day, ' . count( $values ) . ' days' ) . '">';
	for ( $v = 0; $v <= $max; $v += $step ) {
		$svg   .= '<line x1="0" x2="' . $w . '" y1="' . round( $y( $v ), 1 ) . '" y2="' . round( $y( $v ), 1 ) . '" class="ici-gridline"/>';
		$yaxis .= '<span style="top:' . round( $y( $v ) / $h * 100, 2 ) . '%">' . esc_html( number_format_i18n( $v ) ) . '</span>';
	}
	$yaxis .= '</div>';
	if ( $older ) {
		$svg .= '<path d="' . $path( $older ) . '" class="ici-line-before"/>';
	}
	if ( count( $values ) > 1 ) {
		$svg .= '<path d="' . $path( $values ) . '" class="ici-line"/>';
	} else {
		// One day only: a round dot (a zero-length line with a round end, so stretching can't squash it).
		$dot  = round( $x( 0 ), 1 ) . ' ' . round( $y( $values[0] ?? 0 ), 1 );
		$svg .= '<path d="M' . $dot . 'L' . $dot . '" class="ici-dot"/>';
	}
	$svg .= '</svg>';

	$ticks = array_unique( array( 0, (int) floor( ( count( $values ) - 1 ) / 2 ), count( $values ) - 1 ) );
	$xaxis = '<div class="ici-xaxis' . ( count( $ticks ) < 2 ? ' ici-xaxis-one' : '' ) . '" aria-hidden="true">';
	foreach ( $ticks as $i ) {
		if ( isset( $now[ $i ] ) ) {
			$xaxis .= '<span>' . esc_html( ic_insights_day( $now[ $i ]['date'] ) ) . '</span>';
		}
	}
	$xaxis .= '</div>';

	$legend = '<p class="ici-legend" aria-hidden="true"><span><span class="ici-key ici-key-now"></span>' . esc_html( ic_insights_period_words( $now ) ) . '</span>';
	if ( $older ) {
		$legend .= '<span><span class="ici-key ici-key-before"></span>The 28 days before</span>';
	}
	$legend .= '</p>';

	$table = '<table class="screen-reader-text"><caption>' . esc_html( $label . ' per day' ) . '</caption><thead><tr><th scope="col">Day</th><th scope="col">' . esc_html( $label ) . '</th></tr></thead><tbody>';
	foreach ( (array) $now as $d ) {
		$table .= '<tr><td>' . esc_html( ic_insights_day( $d['date'] ) ) . '</td><td>' . esc_html( number_format_i18n( (int) $d[ $field ] ) ) . '</td></tr>';
	}
	$table .= '</tbody></table>';

	return '<div class="ici-chart-wrap"><div class="ici-plot">' . $yaxis . $svg . '</div>' . $xaxis . $legend . $table . '</div>';
}

function ic_insights_period_words( $days ) {
	$days = (array) $days;
	if ( ! $days ) {
		return '';
	}
	$first = reset( $days );
	$last  = end( $days );
	return ic_insights_day( $first['date'] ) . ( $first['date'] !== $last['date'] ? ' to ' . ic_insights_day( $last['date'] ) : '' );
}

/* ---------------------------------------------------------------- the dashboard card */

add_action( 'icmm_dashboard_cards', 'ic_insights_card' );
function ic_insights_card() {
	$data = ic_insights_get( 'analytics' );

	echo '<section class="icmm-bd-card ici-card" aria-labelledby="ici-card-title"><div class="icmm-bd-card-body">';
	echo '<h2 id="ici-card-title">Website visitors</h2>';

	if ( empty( $data['ok'] ) ) {
		echo ic_insights_unavailable( 'Visitor numbers', $data ); // Escaped inside.
		echo '</div></section>';
		return;
	}

	$now    = $data['current'];
	$before = $data['previous'];
	echo '<p class="ici-sub">' . esc_html( ic_insights_period( $data ) ) . '</p>';

	echo '<div class="ici-stats ici-stats-2">';
	echo ic_insights_stat( 'Visitors', number_format_i18n( $now['visitors'] ), ic_insights_change( $now['visitors'], $before ? $before['visitors'] : null ), 'ici-box' ); // Escaped inside.
	echo ic_insights_stat( 'Page views', number_format_i18n( $now['pageviews'] ), ic_insights_change( $now['pageviews'], $before ? $before['pageviews'] : null ), 'ici-box' ); // Escaped inside.
	echo '</div>';

	$new = (int) $now['newVisitors'];
	echo '<div class="ici-stats ici-facts">';
	echo ic_insights_stat( 'New visitors', number_format_i18n( $new ) ); // Escaped inside.
	echo ic_insights_stat( 'Returning', number_format_i18n( (int) $now['visitors'] - $new ) ); // Escaped inside.
	echo ic_insights_stat( 'Average time', ic_insights_duration( $now['visitors'] > 0 ? $now['engagementSeconds'] / $now['visitors'] : 0 ) ); // Escaped inside.
	echo '</div>';
	if ( ! $before ) {
		echo '<p class="ici-muted ici-note">Up and down arrows appear once there are 28 earlier days to compare.</p>';
	}

	$pages = array();
	foreach ( (array) $data['pages'] as $row ) {
		$pages[] = array( 'name' => $row['path'], 'views' => $row['pageviews'] );
	}
	$lists = array(
		'Most visited pages'        => array( array_slice( ic_insights_rank( $pages, 'ic_insights_page_name', 'views' ), 0, 5, true ), 'Views' ),
		'How people found the site' => array( array_slice( ic_insights_rank( $data['channels'], 'ic_insights_channel_name' ), 0, 3, true ), 'Visitors' ),
	);
	foreach ( $lists as $heading => $list ) {
		list( $rows, $unit ) = $list;
		$rows                = array_filter( $rows );
		if ( ! $rows ) {
			continue;
		}
		echo '<div class="ici-h3"><h3>' . esc_html( $heading ) . '</h3><span aria-hidden="true">' . esc_html( $unit ) . '</span></div><ul class="ici-list">';
		foreach ( $rows as $name => $count ) {
			echo '<li><span class="ici-name">' . esc_html( $name ) . '</span><span class="ici-count">' . esc_html( number_format_i18n( $count ) ) . '</span></li>';
		}
		echo '</ul>';
	}

	ic_insights_split( 'Phone or computer', ic_insights_rank( $data['devices'], 'ic_insights_device_name' ) );

	echo '<p class="ici-foot">From Google Analytics: counts visitors who accepted cookies. Updated every few hours.</p>';
	echo '<p class="ici-more"><a class="ici-button" href="' . esc_url( admin_url( 'index.php?page=' . IC_INSIGHTS_PAGE ) ) . '">See the full report</a></p>';
	echo '</div></section>';
}

/** A bar split into shares (e.g. phones and computers) with a legend. */
function ic_insights_split( $heading, $parts ) {
	$total = array_sum( $parts );
	if ( $total <= 0 ) {
		return;
	}
	echo '<div class="ici-h3"><h3>' . esc_html( $heading ) . '</h3></div><div class="ici-split" aria-hidden="true">';
	$i = 0;
	foreach ( $parts as $count ) {
		echo '<span class="ici-seg ici-seg-' . (int) min( $i++, 3 ) . '" style="width:' . esc_attr( round( $count / $total * 100, 1 ) ) . '%"></span>';
	}
	echo '</div><ul class="ici-legend-list">';
	$i = 0;
	foreach ( $parts as $name => $count ) {
		echo '<li><span class="ici-key ici-seg-' . (int) min( $i++, 3 ) . '"></span>' . esc_html( $name . ' ' . round( $count / $total * 100 ) . '%' ) . '</li>';
	}
	echo '</ul>';
}

/* ---------------------------------------------------------------- the report page */

add_action( 'admin_menu', 'ic_insights_menu' );
function ic_insights_menu() {
	add_dashboard_page( 'Website performance', 'Website performance', 'edit_pages', IC_INSIGHTS_PAGE, 'ic_insights_page' );
}

function ic_insights_page() {
	$analytics = ic_insights_get( 'analytics' );
	$search    = ic_insights_get( 'search' );

	echo '<div class="wrap ici-page">';
	echo '<div class="ici-head"><div><h1>Website performance</h1>';
	$compared = ! empty( $analytics['ok'] ) && ! empty( $analytics['previous'] ); // Only say "compared" once there is an earlier month.
	echo '<p class="ici-sub">' . esc_html( ( ! empty( $analytics['ok'] ) ? ic_insights_period( $analytics ) : 'Last 28 days' ) . ( $compared ? ', compared with the 28 days before' : '' ) . '. Updated every few hours.' ) . '</p></div>';
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="ic_insights_refresh">';
	wp_nonce_field( 'ic_insights_refresh' );
	echo '<button type="submit" class="ici-button ici-button-quiet"><span class="dashicons dashicons-update" aria-hidden="true"></span> Refresh now</button></form></div>';
	if ( isset( $_GET['refreshed'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only shows a message.
		echo '<div class="notice notice-success is-dismissible"><p>Figures refreshed. The speed test is running and will appear in a minute or two.</p></div>';
	}

	echo '<div class="ici-grid">';
	ic_insights_panel_traffic( $analytics );
	ic_insights_panel_search( $search, $analytics );
	ic_insights_panel_visitors( $analytics ); // The two half-width panels share a row.
	ic_insights_panel_queries( $search );
	ic_insights_panel_content( $analytics );
	ic_insights_panel_speed();
	echo '</div></div>';
}

function ic_insights_panel_open( $id, $title, $intro, $wide = false ) {
	echo '<section class="ici-panel' . ( $wide ? ' ici-wide' : '' ) . '" aria-labelledby="' . esc_attr( $id ) . '">';
	echo '<h2 id="' . esc_attr( $id ) . '">' . esc_html( $title ) . '</h2>';
	echo '<p class="ici-intro">' . esc_html( $intro ) . '</p>';
}

/** 1. Traffic overview, with the breakdown. */
function ic_insights_panel_traffic( $data ) {
	ic_insights_panel_open( 'ici-traffic', 'Traffic overview', 'How many people visited, and how they found you.', true );
	if ( empty( $data['ok'] ) ) {
		echo ic_insights_unavailable( 'Visitor numbers', $data ) . '</section>'; // Escaped inside.
		return;
	}
	$now    = $data['current'];
	$before = $data['previous'];
	echo '<div class="ici-stats ici-stats-3">';
	echo ic_insights_stat( 'Visitors', number_format_i18n( $now['visitors'] ), ic_insights_change( $now['visitors'], $before ? $before['visitors'] : null ), 'ici-box' ); // Escaped inside.
	echo ic_insights_stat( 'Page views', number_format_i18n( $now['pageviews'] ), ic_insights_change( $now['pageviews'], $before ? $before['pageviews'] : null ), 'ici-box' ); // Escaped inside.
	echo ic_insights_stat( 'Visits', number_format_i18n( $now['sessions'] ), ic_insights_change( $now['sessions'], $before ? $before['sessions'] : null ), 'ici-box' ); // Escaped inside.
	echo '</div>';
	echo ic_insights_chart( $data['daily'], $data['dailyPrevious'], 'visitors', 'Visitors' ); // Escaped inside.

	echo '<h3 class="ici-sec">Traffic breakdown</h3><div class="ici-cols">';
	$groups = array(
		'How people found the site' => ic_insights_rank( $data['channels'], 'ic_insights_channel_name' ),
		'Where visitors are'        => ic_insights_rank( $data['countries'], null ),
		'Device'                    => ic_insights_rank( $data['devices'], 'ic_insights_device_name' ),
	);
	foreach ( $groups as $heading => $rows ) {
		$total = (int) $now['visitors'];
		$top   = array_slice( $rows, 0, 4, true );
		$rest  = array_sum( $rows ) - array_sum( $top );
		if ( $rest > 0 ) {
			$top['Others'] = $rest;
		}
		echo '<div><h4>' . esc_html( $heading ) . '</h4><ul class="ici-list">';
		foreach ( $top as $name => $count ) {
			$pct = $total > 0 ? min( 100, round( $count / $total * 100 ) ) : 0;
			echo '<li><span class="ici-name">' . esc_html( $name ) . '</span><span class="ici-count">' . esc_html( $pct . '%' ) . '</span></li>';
		}
		echo '</ul></div>';
	}
	echo '</div>';
	echo ic_insights_source( 'Open Google Analytics', ic_insights_ga_url( $data['propertyId'] ) ); // Escaped inside.
	echo '</section>';
}

/** 2. New and returning visitors. */
function ic_insights_panel_visitors( $data ) {
	ic_insights_panel_open( 'ici-visitors', 'New and returning visitors', 'First-time visitors, and people who came back.' );
	if ( empty( $data['ok'] ) ) {
		echo ic_insights_unavailable( 'Visitor numbers', $data ) . '</section>'; // Escaped inside.
		return;
	}
	$now       = $data['current'];
	$new       = (int) $now['newVisitors'];
	$returning = (int) $now['visitors'] - $new;
	echo '<div class="ici-stats ici-stats-2">';
	echo ic_insights_stat( 'New visitors', number_format_i18n( $new ), '', 'ici-box' ); // Escaped inside.
	echo ic_insights_stat( 'Returning visitors', number_format_i18n( $returning ), '', 'ici-box' ); // Escaped inside.
	echo '</div>';
	ic_insights_split( 'Share of visitors', array_filter( array( 'New' => $new, 'Returning' => $returning ) ) );
	echo '<div class="ici-stats ici-facts">';
	echo ic_insights_stat( 'Average time on the site', ic_insights_duration( $now['visitors'] > 0 ? $now['engagementSeconds'] / $now['visitors'] : 0 ) ); // Escaped inside.
	echo ic_insights_stat( 'Pages per visit', number_format_i18n( $now['sessions'] > 0 ? $now['pageviews'] / $now['sessions'] : 0, 1 ) ); // Escaped inside.
	echo '</div>';
	echo ic_insights_source( 'Open Google Analytics', ic_insights_ga_url( $data['propertyId'] ) ); // Escaped inside.
	echo '</section>';
}

/** 3. Search traffic (Search Console, plus visitors from search from Analytics). */
function ic_insights_panel_search( $data, $analytics ) {
	ic_insights_panel_open( 'ici-search', 'Search traffic', 'How often you appeared in Google, and how often people clicked.', true );
	if ( empty( $data['ok'] ) ) {
		echo ic_insights_unavailable( 'Search figures', $data ) . '</section>'; // Escaped inside.
		return;
	}
	$now    = $data['current'];
	$before = $data['previous'];
	echo '<div class="ici-stats ici-stats-3">';
	echo ic_insights_stat( 'Times shown in Google', number_format_i18n( $now['impressions'] ), ic_insights_change( $now['impressions'], $before ? $before['impressions'] : null ), 'ici-box' ); // Escaped inside.
	echo ic_insights_stat( 'Clicks from Google', number_format_i18n( $now['clicks'] ), ic_insights_change( $now['clicks'], $before ? $before['clicks'] : null ), 'ici-box' ); // Escaped inside.
	$from_search = '';
	if ( ! empty( $analytics['ok'] ) ) {
		foreach ( (array) $analytics['channels'] as $row ) {
			if ( 'Organic Search' === $row['name'] ) {
				$from_search = number_format_i18n( $row['visitors'] );
			}
		}
	}
	echo ic_insights_stat( 'Visitors from search', '' !== $from_search ? $from_search : '0', '', 'ici-box' ); // Escaped inside.
	echo '</div>';
	echo ic_insights_chart( $data['daily'], $data['dailyPrevious'], 'impressions', 'Times shown in Google' ); // Escaped inside.
	echo '<p class="ici-muted ici-note">' . esc_html( ic_insights_day( $data['startDate'] ) . ' to ' . ic_insights_day( $data['endDate'] ) . '. Google\'s search figures run a few days behind. "Visitors from search" comes from Google Analytics, so it only counts people who accepted cookies.' ) . '</p>';
	echo ic_insights_source( 'Open Search Console', ic_insights_sc_url( $data['site'] ) ); // Escaped inside.
	echo '</section>';
}

/** 4. Top search queries. */
function ic_insights_panel_queries( $data ) {
	ic_insights_panel_open( 'ici-queries', 'Top searches', 'What people searched for in Google before clicking through to you.' );
	if ( empty( $data['ok'] ) ) {
		echo ic_insights_unavailable( 'Search figures', $data ) . '</section>'; // Escaped inside.
		return;
	}
	if ( ! $data['queries'] ) {
		echo '<p class="ici-muted">No searches to show yet.</p>';
	} else {
		echo '<table class="ici-table"><thead><tr><th scope="col">Search</th><th scope="col" class="ici-r">Clicks</th><th scope="col" class="ici-r">Shown</th></tr></thead><tbody>';
		foreach ( $data['queries'] as $row ) {
			echo '<tr><td>' . esc_html( $row['query'] ) . '</td><td class="ici-r">' . esc_html( number_format_i18n( $row['clicks'] ) ) . '</td><td class="ici-r">' . esc_html( number_format_i18n( $row['impressions'] ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}
	echo ic_insights_source( 'Open Search Console', ic_insights_sc_url( $data['site'] ) ); // Escaped inside.
	echo '</section>';
}

/** 5. Top content. */
function ic_insights_panel_content( $data ) {
	ic_insights_panel_open( 'ici-content', 'Top content', 'Your most-viewed pages.', true );
	if ( empty( $data['ok'] ) ) {
		echo ic_insights_unavailable( 'Page figures', $data ) . '</section>'; // Escaped inside.
		return;
	}
	$rows = array_slice( array_values( array_filter( (array) $data['pages'], fn( $r ) => $r['pageviews'] > 0 ) ), 0, 10 );
	if ( ! $rows ) {
		echo '<p class="ici-muted">No page views to show yet.</p>';
	} else {
		echo '<div class="ici-table-wrap"><table class="ici-table"><thead><tr><th scope="col">Page</th><th scope="col" class="ici-r">Page views</th><th scope="col" class="ici-r">Visits</th><th scope="col" class="ici-r">Engaged</th><th scope="col" class="ici-r">Average visit</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr><td><span class="ici-name">' . esc_html( ic_insights_page_name( $row['path'] ) ) . '</span><span class="ici-path">' . esc_html( $row['path'] ) . '</span></td>';
			echo '<td class="ici-r">' . esc_html( number_format_i18n( $row['pageviews'] ) ) . '</td>';
			echo '<td class="ici-r">' . esc_html( number_format_i18n( $row['sessions'] ) ) . '</td>';
			echo '<td class="ici-r">' . esc_html( round( $row['engagementRate'] * 100 ) . '%' ) . '</td>';
			echo '<td class="ici-r">' . esc_html( ic_insights_duration( $row['averageSessionSeconds'] ) ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
		echo '<p class="ici-muted ici-note">Engaged: visits that lasted over 10 seconds or looked at more than one page.</p>';
	}
	echo ic_insights_source( 'Open Google Analytics', ic_insights_ga_url( $data['propertyId'] ) ); // Escaped inside.
	echo '</section>';
}

/** 6. PageSpeed Insights (run once a day in the background). */
function ic_insights_panel_speed() {
	$saved = get_option( IC_INSIGHTS_SPEED_OPTION, array() );
	$data  = isset( $saved['data'] ) ? $saved['data'] : null;
	ic_insights_panel_open( 'ici-speed', 'Page speed', 'Google\'s speed test of your home page, on a phone and on a computer.', true );

	if ( ! $data ) {
		if ( ! empty( $saved['error'] ) && empty( $saved['pending'] ) ) {
			echo ic_insights_unavailable( 'Speed results', array( 'reason' => $saved['error'] ) ) . '</section>'; // Escaped inside.
		} else {
			echo '<p class="ici-muted">The first speed test is running. Check back in a minute or two.</p></section>';
		}
		return;
	}

	$names = array(
		'performance'    => 'Performance',
		'accessibility'  => 'Accessibility',
		'best-practices' => 'Best practices',
		'seo'            => 'SEO',
	);
	$measures = array(
		'first-contentful-paint'   => 'First content appears',
		'largest-contentful-paint' => 'Main content appears',
		'total-blocking-time'      => 'Time the page can\'t respond',
		'cumulative-layout-shift'  => 'How much the page jumps (lower is better)',
		'speed-index'              => 'Speed index',
	);
	$field = array(
		'LARGEST_CONTENTFUL_PAINT_MS'   => 'Main content appears',
		'INTERACTION_TO_NEXT_PAINT'     => 'Responds to taps and clicks',
		'CUMULATIVE_LAYOUT_SHIFT_SCORE' => 'How much the page jumps',
	);
	$bands = array(
		'FAST'    => 'Good',
		'AVERAGE' => 'Needs work',
		'SLOW'    => 'Poor',
	);

	echo '<div class="ici-cols ici-cols-2">';
	foreach ( array( 'mobile' => 'On a phone', 'desktop' => 'On a computer' ) as $key => $heading ) {
		if ( empty( $data[ $key ] ) ) {
			continue;
		}
		$test = $data[ $key ];
		echo '<div class="ici-speed"><h3 class="ici-sec">' . esc_html( $heading ) . '</h3><ul class="ici-gauges">';
		foreach ( $names as $id => $name ) {
			$score = isset( $test['scores'][ $id ] ) ? (int) $test['scores'][ $id ] : 0;
			$band  = $score >= 90 ? 'good' : ( $score >= 50 ? 'ok' : 'poor' );
			$dash  = round( $score / 100 * 113.1, 1 );
			echo '<li class="ici-gauge ici-' . esc_attr( $band ) . '"><svg viewBox="0 0 44 44" aria-hidden="true"><circle cx="22" cy="22" r="18" class="ici-gauge-track"/><circle cx="22" cy="22" r="18" class="ici-gauge-fill" stroke-dasharray="' . esc_attr( $dash . ' 113.1' ) . '"/></svg>';
			echo '<span class="ici-gauge-num">' . esc_html( $score ) . '</span><span class="ici-gauge-label">' . esc_html( $name ) . '<span class="screen-reader-text">: ' . esc_html( $score ) . ' out of 100</span></span></li>';
		}
		echo '</ul><ul class="ici-list">';
		foreach ( (array) $test['measures'] as $m ) {
			if ( isset( $measures[ $m['id'] ] ) ) {
				$band = null === $m['score'] ? '' : ( $m['score'] >= 0.9 ? 'good' : ( $m['score'] >= 0.5 ? 'ok' : 'poor' ) );
				echo '<li><span class="ici-name">' . esc_html( $measures[ $m['id'] ] ) . '</span><span class="ici-count ici-' . esc_attr( $band ) . '">' . esc_html( $m['value'] ) . '</span></li>';
			}
		}
		echo '</ul>';
		if ( ! empty( $test['field'] ) ) {
			echo '<h4>Real visitors (Chrome users, last 28 days)</h4><ul class="ici-list">';
			foreach ( $test['field'] as $f ) {
				if ( isset( $field[ $f['id'] ] ) ) {
					$word = isset( $bands[ $f['category'] ] ) ? $bands[ $f['category'] ] : $f['category'];
					echo '<li><span class="ici-name">' . esc_html( $field[ $f['id'] ] ) . '</span><span class="ici-count">' . esc_html( $word ) . '</span></li>';
				}
			}
			echo '</ul>';
		}
		if ( ! empty( $test['suggestions'] ) ) {
			echo '<h4>Google suggests</h4><ul class="ici-tips">';
			foreach ( $test['suggestions'] as $s ) {
				echo '<li>' . esc_html( $s['title'] ) . ' <span class="ici-muted">(could save ' . esc_html( number_format_i18n( $s['savingsMs'] / 1000, 1 ) ) . ' s)</span></li>';
			}
			echo '</ul>';
		}
		echo '</div>';
	}
	echo '</div>';

	$checked = isset( $data['mobile']['checkedAt'] ) ? strtotime( $data['mobile']['checkedAt'] ) : 0;
	echo '<p class="ici-muted ici-note">' . esc_html( 'Scores: 90 to 100 good, 50 to 89 needs work, under 50 poor. Last checked ' . ( $checked ? wp_date( 'j M, H:i', $checked ) : 'recently' ) . '; checked again every day.' ) . '</p>';
	if ( ! empty( $saved['error'] ) && current_user_can( 'manage_options' ) ) {
		echo '<p class="ici-reason">' . esc_html( 'The latest check failed: ' . $saved['error'] ) . '</p>';
	}
	echo ic_insights_source( 'See the full report on PageSpeed Insights', 'https://pagespeed.web.dev/report?url=' . rawurlencode( $data['url'] ) ); // Escaped inside.
	echo '</section>';
}

/* ---------------------------------------------------------------- styles */

add_action( 'admin_head-index.php', 'ic_insights_css' );
add_action( 'admin_head-dashboard_page_' . IC_INSIGHTS_PAGE, 'ic_insights_css' );

/** Styles for the card and the page, using IC Menu Manager's brand colours (with plain fallbacks). */
function ic_insights_css() {
	?>
<style>
.ici-card h2 { margin-bottom: 2px; }
.ici-sub { margin: 0 0 14px; color: #646970; font-size: 13px; }
.ici-stats { display: grid; gap: 10px; }
.ici-stats-2 { grid-template-columns: repeat(2, 1fr); }
.ici-stats-3 { grid-template-columns: repeat(3, 1fr); }
.ici-stat { display: flex; flex-direction: column; gap: 2px; }
.ici-box { padding: 12px 14px; border-radius: 10px; background: var(--icmm-accent-faint, #f0f6fc); }
.ici-num { color: var(--icmm-main, #1d2327); font-size: 26px; font-weight: 700; line-height: 1.1; font-variant-numeric: tabular-nums; }
.ici-label { color: #50575e; font-size: 13px; }
.ici-facts { grid-auto-flow: column; grid-auto-columns: minmax(0, 1fr); margin-top: 10px; }
.ici-facts .ici-stat { padding: 8px 2px 0; border-top: 1px solid #f0f0f1; }
.ici-facts .ici-num { color: #1d2327; font-size: 16px; font-weight: 600; }
.ici-change { display: inline-flex; align-items: center; gap: 2px; margin-top: 4px; font-size: 12px; font-weight: 600; }
.ici-change .dashicons { width: 14px; height: 14px; font-size: 14px; }
.ici-up { color: #00762a; }
.ici-down { color: #b32d2e; }
.ici-muted.ici-note { margin: 12px 0 0; font-size: 12px; }
.ici-h3 { display: flex; justify-content: space-between; align-items: baseline; margin: 18px 0 6px; }
.ici-h3 h3 { margin: 0; color: #1d2327; font-size: 13px; font-weight: 600; }
.ici-h3 span { color: #8c8f94; font-size: 11px; font-weight: 500; text-transform: uppercase; letter-spacing: 0.04em; }
.ici-list { margin: 0; padding: 0; list-style: none; }
.ici-list li { display: flex; justify-content: space-between; gap: 12px; margin: 0; padding: 6px 0; border-top: 1px solid #f0f0f1; font-size: 13px; }
.ici-list li:first-child { border-top: 0; }
.ici-name { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.ici-count { color: #50575e; font-variant-numeric: tabular-nums; white-space: nowrap; }
.ici-split { display: flex; height: 8px; overflow: hidden; border-radius: 999px; background: #f0f0f1; }
.ici-seg { display: block; height: 100%; transition: width 0.6s ease; }
.ici-seg-0 { background: var(--icmm-main, #2271b1); }
.ici-seg-1 { background: var(--icmm-accent, #72aee6); }
.ici-seg-2 { background: #c3c4c7; }
.ici-seg-3 { background: #dcdcde; }
.ici-legend-list { display: flex; flex-wrap: wrap; gap: 4px 14px; margin: 8px 0 0; padding: 0; list-style: none; color: #50575e; font-size: 12px; }
.ici-legend-list li { display: inline-flex; align-items: center; gap: 6px; margin: 0; }
.ici-key { display: inline-block; width: 8px; height: 8px; border-radius: 50%; }
.ici-muted { margin: 0; color: #646970; font-size: 13px; }
.ici-reason { margin: 6px 0 0; color: #8c8f94; font-size: 12px; }
.ici-foot { margin: 16px 0 0; color: #8c8f94; font-size: 12px; }
.ici-more { margin: 12px 0 0; }
.ici-button { display: inline-flex; align-items: center; gap: 6px; padding: 8px 14px; border: 0; border-radius: 999px; background: var(--icmm-main, #2271b1); color: #fff; font-size: 13px; font-weight: 600; text-decoration: none; cursor: pointer; }
.ici-button:hover, .ici-button:focus { color: #fff; filter: brightness(1.1); }
.ici-button:focus-visible { outline: 2px solid var(--icmm-accent, #72aee6); outline-offset: 2px; }
.ici-button-quiet { background: #fff; color: var(--icmm-main, #2271b1); box-shadow: inset 0 0 0 1px #dcdcde; }
.ici-button-quiet:hover, .ici-button-quiet:focus { color: var(--icmm-main, #2271b1); background: var(--icmm-accent-faint, #f0f6fc); filter: none; }
.ici-button .dashicons { width: 16px; height: 16px; font-size: 16px; }

/* The report page */
.ici-page { max-width: 1200px; }
.ici-head { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: flex-end; gap: 12px; margin: 8px 0 20px; }
.ici-head h1 { margin: 0 0 4px; padding: 0; color: var(--icmm-main, #1d2327); font-size: 26px; font-weight: 700; }
.ici-head .ici-sub { margin: 0; }
.ici-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 20px; }
.ici-panel { min-width: 0; padding: 22px 24px; border: 1px solid #e6e7e9; border-radius: 14px; background: #fff; animation: ici-in 0.4s ease both; }
.ici-wide { grid-column: 1 / -1; }
.ici-panel h2 { margin: 0; color: #1d2327; font-size: 17px; font-weight: 600; }
.ici-intro { margin: 2px 0 16px; color: #646970; font-size: 13px; }
.ici-sec { margin: 22px 0 10px; color: #1d2327; font-size: 14px; font-weight: 600; }
.ici-panel h4 { margin: 16px 0 6px; color: #50575e; font-size: 12px; font-weight: 600; text-transform: uppercase; letter-spacing: 0.04em; }
.ici-cols { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 24px; }
.ici-cols-2 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
.ici-chart-wrap { margin-top: 18px; }
.ici-plot { position: relative; height: 170px; margin: 8px 0 0 36px; }
.ici-chart { display: block; width: 100%; height: 100%; overflow: visible; }
.ici-chart line, .ici-chart path { vector-effect: non-scaling-stroke; }
.ici-gridline { stroke: #f0f0f1; stroke-width: 1; }
.ici-yaxis span { position: absolute; right: calc(100% + 8px); color: #8c8f94; font-size: 11px; line-height: 1; transform: translateY(-50%); font-variant-numeric: tabular-nums; }
.ici-xaxis { display: flex; justify-content: space-between; margin: 8px 0 0 36px; color: #8c8f94; font-size: 11px; }
.ici-xaxis-one { justify-content: center; }
.ici-line { fill: none; stroke: var(--icmm-main, #2271b1); stroke-width: 2.5; stroke-linejoin: round; stroke-linecap: round; }
.ici-line-before { fill: none; stroke: #a7aaad; stroke-width: 1.5; stroke-dasharray: 4 4; }
.ici-dot { fill: none; stroke: var(--icmm-main, #2271b1); stroke-width: 9; stroke-linecap: round; }
.ici-legend { display: flex; flex-wrap: wrap; gap: 4px 16px; margin: 10px 0 0; color: #646970; font-size: 12px; }
.ici-legend > span { display: inline-flex; align-items: center; }
.ici-key-now { width: 14px; height: 3px; margin-right: 6px; border-radius: 2px; background: var(--icmm-main, #2271b1); vertical-align: middle; }
.ici-key-before { width: 14px; height: 0; margin-right: 6px; border-top: 2px dashed #a7aaad; border-radius: 0; vertical-align: middle; }
.ici-table-wrap { overflow-x: auto; }
.ici-table { width: 100%; border-collapse: collapse; font-size: 13px; }
.ici-table th { padding: 0 0 8px; border-bottom: 1px solid #e6e7e9; color: #646970; font-size: 11px; font-weight: 600; text-align: left; text-transform: uppercase; letter-spacing: 0.04em; }
.ici-table td { padding: 9px 0; border-bottom: 1px solid #f0f0f1; vertical-align: top; }
.ici-table td + td, .ici-table th + th { padding-left: 16px; }
.ici-table .ici-r { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
.ici-table .ici-name { display: block; color: #1d2327; font-weight: 500; }
.ici-path { display: block; color: #8c8f94; font-size: 12px; }
.ici-source { margin: 18px 0 0; font-size: 12px; }
.ici-source a { color: var(--icmm-main, #2271b1); font-weight: 600; text-decoration: none; }
.ici-source a:hover, .ici-source a:focus { text-decoration: underline; }
.ici-source .dashicons { width: 14px; height: 14px; font-size: 14px; vertical-align: -2px; }
.ici-gauges { display: grid; grid-template-columns: repeat(4, 1fr); gap: 8px; margin: 0 0 14px; padding: 0; list-style: none; }
.ici-gauge { position: relative; display: flex; flex-direction: column; align-items: center; gap: 6px; margin: 0; text-align: center; }
.ici-gauge svg { width: 64px; height: 64px; transform: rotate(-90deg); }
.ici-gauge-track { fill: none; stroke: #f0f0f1; stroke-width: 4; }
.ici-gauge-fill { fill: none; stroke: currentColor; stroke-width: 4; stroke-linecap: round; }
.ici-gauge-num { position: absolute; top: 20px; left: 0; right: 0; font-size: 17px; font-weight: 700; }
.ici-gauge-label { color: #50575e; font-size: 12px; }
.ici-good { color: #00762a; }
.ici-ok { color: #b26200; }
.ici-poor { color: #b32d2e; }
.ici-gauge.ici-good .ici-gauge-num, .ici-gauge.ici-ok .ici-gauge-num, .ici-gauge.ici-poor .ici-gauge-num { color: inherit; }
.ici-tips { margin: 0; padding-left: 18px; font-size: 13px; }
.ici-tips li { margin: 0 0 6px; }
@keyframes ici-in { from { opacity: 0; transform: translateY(6px); } to { opacity: 1; transform: none; } }
@media (max-width: 960px) {
	.ici-grid, .ici-cols, .ici-cols-2 { grid-template-columns: minmax(0, 1fr); }
}
@media (max-width: 600px) {
	.ici-stats-3 { grid-template-columns: repeat(2, 1fr); }
	.ici-panel { padding: 18px 16px; }
}
@media (prefers-reduced-motion: reduce) {
	.ici-seg { transition: none; }
	.ici-panel { animation: none; }
}
</style>
	<?php
}
