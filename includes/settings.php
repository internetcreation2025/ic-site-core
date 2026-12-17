<?php
/**
 * Settings and per-site choices.
 *
 * Secrets and addresses come from wp-config.php (IC_CORE_*). Everything that differs between clients
 * (content types, their web addresses, the contact form's questions, role names) comes from the
 * site's own plugin through the filters below, each with a sensible default.
 */

defined( 'ABSPATH' ) || exit;

/**
 * A wp-config.php setting, e.g. ic_core_setting( 'FRONTEND_URL' ) reads IC_CORE_FRONTEND_URL.
 * Older sites used their own prefix (Yeates: YEATES_FRONTEND_URL); those names still work, so a site
 * can move onto this plugin without editing wp-config.php first.
 */
function ic_core_setting( $name, $default = '' ) {
	foreach ( array( 'IC_CORE_', 'YEATES_' ) as $prefix ) {
		if ( defined( $prefix . $name ) && '' !== constant( $prefix . $name ) ) {
			return constant( $prefix . $name );
		}
	}
	return $default;
}

/**
 * Content types the website shows, and the address each lives under on the website.
 * Filter: ic_core_url_bases, e.g. array( 'team_member' => '/our-team/' ). Pages are always included.
 */
function ic_core_url_bases() {
	return (array) apply_filters( 'ic_core_url_bases', array() );
}

/**
 * Content types that refresh the website when saved, can be previewed, and whose "View" button opens
 * the website. Filter: ic_core_revalidate_types. Defaults to pages plus every type in ic_core_url_bases.
 */
function ic_core_content_types() {
	$types = array_merge( array( 'page' ), array_keys( ic_core_url_bases() ) );
	return array_values( array_unique( (array) apply_filters( 'ic_core_revalidate_types', $types ) ) );
}

/**
 * The contact form's questions: key => array( label, max length, required ). The website sends the same
 * keys. "message" may hold several lines. If there's a "contact_by" question (phone or email), the
 * matching field becomes required. Filter: ic_core_enquiry_fields.
 */
function ic_core_enquiry_fields() {
	return (array) apply_filters(
		'ic_core_enquiry_fields',
		array(
			'name'       => array( 'Name', 120, true ),
			'email'      => array( 'Email', 200, false ),
			'phone'      => array( 'Phone', 40, false ),
			'contact_by' => array( 'Reply by', 10, false ),
			'message'    => array( 'Message', 1000, false ),
		)
	);
}

/** The contact form's private address on WordPress: /wp-json/<namespace>/enquiries. Filter: ic_core_enquiry_namespace. */
function ic_core_enquiry_namespace() {
	return (string) apply_filters( 'ic_core_enquiry_namespace', 'ic/v1' );
}

/**
 * Role names. They're stored on each user, so a site that already has users keeps its own names
 * through the filter. Filter: ic_core_roles.
 */
function ic_core_roles() {
	return (array) apply_filters(
		'ic_core_roles',
		array(
			'staff'     => array( 'site_staff', 'Site staff' ),
			'enquiries' => array( 'ic_enquiries', 'API: website enquiries' ),
			'preview'   => array( 'ic_preview', 'API: draft preview' ),
		)
	);
}

/** The ACF options page (menu slug) whose save refreshes the website. Filter: ic_core_settings_page. */
function ic_core_settings_page() {
	return (string) apply_filters( 'ic_core_settings_page', 'site-settings' );
}

/** One line in the PHP error log, so what happened can be followed. */
function ic_core_log( $message ) {
	error_log( '[ic-core] ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
}
