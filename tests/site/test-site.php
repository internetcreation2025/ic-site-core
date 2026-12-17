<?php
/**
 * Plugin Name: Test Site (Yeates-style)
 * Requires Plugins: ic-site-core
 */
defined( 'ABSPATH' ) || exit;
add_action( 'init', function () {
	register_post_type( 'team_member', array( 'public' => true, 'label' => 'Team', 'rewrite' => array( 'slug' => 'our-team' ) ) );
} );
add_filter( 'ic_core_url_bases', fn() => array( 'team_member' => '/our-team/' ) );
add_filter( 'ic_core_enquiry_namespace', fn() => 'yeates/v1' );
add_filter( 'ic_core_enquiry_list_columns', fn() => array( 'physio' ) );
add_filter( 'ic_core_enquiry_fields', fn( $f ) => $f + array( 'physio' => array( 'Preferred physio', 80, false ) ) );
add_filter( 'ic_core_roles', fn() => array(
	'staff'     => array( 'clinic_staff', 'Clinic staff' ),
	'enquiries' => array( 'yeates_enquiries', 'API: website enquiries' ),
	'preview'   => array( 'yeates_preview', 'API: draft preview' ),
) );
