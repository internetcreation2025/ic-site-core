<?php
// Test harness for IC Site Core. Local WordPress Playground only (see tests/README.md).
// Never install this on a real site.
if ( ! in_array( parse_url( home_url(), PHP_URL_HOST ), array( '127.0.0.1', 'localhost' ), true ) ) {
	return;
}
define( 'YEATES_FRONTEND_URL', 'https://example.test' );       // old-style name: must still work
define( 'IC_CORE_REVALIDATE_SECRET', 'rev-secret' );
define( 'IC_CORE_PREVIEW_SECRET', 'prev-secret' );

if ( get_option( 'ic_test_standby' ) ) {
	function yeates_revalidate() {} // pretend the old all-in-one site plugin is active
}

$GLOBALS['ic_test_http'] = array();
$GLOBALS['ic_test_mail'] = array();
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	$GLOBALS['ic_test_http'][] = array( 'url' => $url, 'headers' => $args['headers'] ?? array() );
	if ( false !== strpos( $url, 'api.github.com' ) ) {
		return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( array( 'tag_name' => 'v9.9.9', 'assets' => array( array( 'name' => 'ic-site-core.zip', 'browser_download_url' => 'https://example.test/ic-site-core.zip' ) ) ) ), 'headers' => array(), 'cookies' => array() );
	}
	if ( false !== strpos( $url, '/api/insights/analytics' ) ) {
		return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( array( 'ok' => true, 'propertyId' => '123', 'startDate' => '2026-12-16', 'endDate' => '2026-12-16', 'periodDays' => 1,
			'current' => array( 'visitors' => 7, 'newVisitors' => 5, 'pageviews' => 20, 'sessions' => 9, 'engagementSeconds' => 300 ), 'previous' => null,
			'daily' => array( array( 'date' => '2026-12-16', 'visitors' => 7 ) ), 'dailyPrevious' => null,
			'channels' => array( array( 'name' => 'Organic Search', 'visitors' => 4 ) ), 'countries' => array( array( 'name' => 'United Kingdom', 'visitors' => 7 ) ),
			'devices' => array( array( 'name' => 'mobile', 'visitors' => 5 ) ),
			'pages' => array( array( 'path' => '/', 'pageviews' => 12, 'sessions' => 8, 'engagementRate' => 0.6, 'averageSessionSeconds' => 40 ) ) ) ), 'headers' => array(), 'cookies' => array() );
	}
	if ( false !== strpos( $url, '/api/insights/search' ) ) {
		return array( 'response' => array( 'code' => 503 ), 'body' => wp_json_encode( array( 'ok' => false, 'reason' => 'late', 'notice' => 'First ones appear on 2026-12-19.' ) ), 'headers' => array(), 'cookies' => array() );
	}
	return array( 'response' => array( 'code' => 200 ), 'body' => '{}', 'headers' => array(), 'cookies' => array() );
}, 10, 3 );
add_filter( 'pre_wp_mail', function ( $null, $atts ) { $GLOBALS['ic_test_mail'][] = $atts; return true; }, 10, 2 );

add_action( 'rest_api_init', function () {
	register_rest_route( 'ic-test/v1', '/standby', array( 'methods' => 'GET', 'permission_callback' => '__return_true', 'callback' => function ( $r ) {
		update_option( 'ic_test_standby', $r->get_param( 'on' ) ? 1 : 0 );
		return array( 'set' => (bool) $r->get_param( 'on' ) );
	} ) );
	register_rest_route( 'ic-test/v1', '/run', array( 'methods' => 'GET', 'permission_callback' => '__return_true', 'callback' => 'ic_test_run' ) );
} );

function ic_test_run() {
	require_once ABSPATH . 'wp-admin/includes/admin.php';
	$warnings = array();
	set_error_handler( function ( $no, $msg, $file, $line ) use ( &$warnings ) { $warnings[] = basename( $file ) . ":$line $msg"; return true; } );
	$r = array();
	$r['standby'] = (bool) get_option( 'ic_test_standby' );
	$r['loaded']  = function_exists( 'ic_core_frontend_url' );
	if ( ! $r['loaded'] ) {
		ob_start(); do_action( 'admin_notices' ); $r['notice_logged_out'] = wp_strip_all_tags( ob_get_clean() );
		wp_set_current_user( get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0]->ID );
		ob_start(); do_action( 'admin_notices' ); $r['notice'] = wp_strip_all_tags( ob_get_clean() );
		restore_error_handler(); $r['warnings'] = $warnings; return $r;
	}
	$admin = get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0];
	wp_set_current_user( $admin->ID );

	// Website connection.
	$r['frontend_url'] = ic_core_frontend_url();
	$GLOBALS['ic_test_http'] = array();
	$tm = wp_insert_post( array( 'post_type' => 'team_member', 'post_title' => 'Jo Bloggs', 'post_status' => 'publish' ) );
	$r['revalidate_calls'] = array_map( fn( $c ) => $c['url'] . ' secret=' . ( $c['headers']['x-revalidate-secret'] ?? '-' ), $GLOBALS['ic_test_http'] );
	$r['view_link']    = get_permalink( $tm );
	$r['preview_link'] = get_preview_post_link( $tm );
	$page = wp_insert_post( array( 'post_type' => 'page', 'post_title' => 'About us', 'post_status' => 'publish' ) );
	$r['page_link']    = get_permalink( $page );
	$r['types']        = ic_core_content_types();

	// Roles (kept names via filter).
	do_action( 'init' );
	$r['roles'] = array(
		'clinic_staff edit_enquiries'      => (bool) ( get_role( 'clinic_staff' )->capabilities['edit_enquiries'] ?? false ),
		'clinic_staff edit_pages'          => (bool) ( get_role( 'clinic_staff' )->capabilities['edit_pages'] ?? false ),
		'yeates_enquiries submit_enquiries' => (bool) ( get_role( 'yeates_enquiries' )->capabilities['submit_enquiries'] ?? false ),
		'yeates_preview read_private_pages' => (bool) ( get_role( 'yeates_preview' )->capabilities['read_private_pages'] ?? false ),
		'admin edit_enquiries'             => current_user_can( 'edit_enquiries' ),
		'enquiry type registered'          => post_type_exists( 'enquiry' ),
	);

	// Enquiry through the kept address, as the robot user.
	$bot = wp_insert_user( array( 'user_login' => 'bot' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => 'yeates_enquiries' ) );
	wp_set_current_user( $bot );
	$GLOBALS['ic_test_mail'] = array();
	$req = new WP_REST_Request( 'POST', '/yeates/v1/enquiries' );
	$req->set_body_params( array( 'name' => 'Sam Test', 'phone' => '01234 567890', 'contact_by' => 'phone', 'physio' => 'Colette', 'message' => "Line one\nLine two", 'consent' => true, 'client' => 'abc' ) );
	$res = rest_do_request( $req );
	$r['enquiry_ok']     = array( $res->get_status(), $res->get_data() );
	$saved               = get_posts( array( 'post_type' => 'enquiry', 'post_status' => 'private', 'numberposts' => 1 ) );
	$r['enquiry_saved']  = $saved ? array( $saved[0]->post_title, get_post_meta( $saved[0]->ID, '_enquiry_physio', true ), get_post_meta( $saved[0]->ID, '_enquiry_message', true ), get_post_meta( $saved[0]->ID, '_enquiry_emailed', true ) ) : null;
	$r['enquiry_mail']   = $GLOBALS['ic_test_mail'] ? array( $GLOBALS['ic_test_mail'][0]['subject'], $GLOBALS['ic_test_mail'][0]['message'] ) : null;
	$bad = new WP_REST_Request( 'POST', '/yeates/v1/enquiries' );
	$bad->set_body_params( array( 'name' => 'No Consent', 'contact_by' => 'email', 'email' => 'not-an-email' ) );
	$res = rest_do_request( $bad );
	$r['enquiry_bad']    = array( $res->get_status(), $res->get_data()['data']['fields'] ?? null );
	$r['new_namespace_absent'] = rest_do_request( new WP_REST_Request( 'POST', '/ic/v1/enquiries' ) )->get_status();
	wp_set_current_user( 0 );
	$r['enquiry_anon']   = rest_do_request( $req )->get_status();

	// Enquiry list columns and screen, as admin.
	wp_set_current_user( $admin->ID );
	$r['columns'] = array_values( ic_core_enquiry_columns( array( 'cb' => '<input>' ) ) );
	ob_start(); ic_core_render_enquiry( $saved[0] ); $r['enquiry_screen_has_physio'] = false !== strpos( ob_get_clean(), 'Colette' );

	// Email settings page renders.
	ob_start(); ic_core_smtp_page(); $html = ob_get_clean();
	$r['email_page'] = array( false !== strpos( $html, 'Email (Brevo)' ), false !== strpos( $html, 'ic_core_smtp_save' ) );

	// Website performance.
	$r['insights_connection'] = array( ic_insights_connection()['url'], isset( ic_insights_connection()['headers']['x-revalidate-secret'] ) );
	delete_transient( 'ic_insights_analytics' ); delete_transient( 'ic_insights_search' );
	$r['insights_analytics'] = ic_insights_get( 'analytics' )['current']['visitors'] ?? 'fail';
	$r['insights_search']    = ic_insights_get( 'search' )['notice'] ?? 'fail';
	ob_start(); ic_insights_page(); $page_html = ob_get_clean();
	$r['insights_page'] = array( false !== strpos( $page_html, 'Website performance' ), false !== strpos( $page_html, '19 Dec' ) );

	// Updater sees a newer GitHub release.
	delete_site_transient( 'ic_core_updater_release' );
	$t = ( new IC_Core_Updater( IC_CORE_FILE, IC_CORE_VERSION ) )->inject_update( new stdClass() );
	$r['update_offered'] = isset( $t->response['ic-site-core/ic-site-core.php'] ) ? $t->response['ic-site-core/ic-site-core.php']->new_version : 'no';

	restore_error_handler();
	$r['warnings'] = $warnings;
	return $r;
}

// Throwaway local test site only: one-click admin sign-in for the browser check.
add_action( 'init', function () {
	if ( empty( $_GET['ic_test_login'] ) ) {
		return;
	}
	$admin = get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0];
	wp_set_auth_cookie( $admin->ID );
	wp_safe_redirect( admin_url() );
	exit;
} );
