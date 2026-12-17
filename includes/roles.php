<?php
/**
 * Roles and capabilities (names from ic_core_roles(), so a site can keep the ones its users already have).
 *
 * - administrator: everything, including enquiries.
 * - staff ("Site staff" by default): edit all content and read/delete enquiries. No plugins, themes or users.
 * - enquiries: the website form's robot user. Can create enquiries and nothing else.
 * - preview: the website's draft-preview robot user. Can read drafts; cannot publish or delete.
 *
 * Roles are stored in the database, so they're rewritten whenever this version or the role names change.
 */

defined( 'ABSPATH' ) || exit;

const IC_CORE_ROLES_VERSION = '1';

add_action( 'init', 'ic_core_sync_roles', 20 );

function ic_core_enquiry_caps() {
	return array(
		'edit_enquiries'           => true,
		'edit_others_enquiries'    => true,
		'read_private_enquiries'   => true,
		'delete_enquiries'         => true,
		'delete_others_enquiries'  => true,
		'delete_private_enquiries' => true,
		'edit_private_enquiries'   => true,
	);
}

function ic_core_sync_roles() {
	$roles   = ic_core_roles();
	$version = IC_CORE_ROLES_VERSION . ':' . md5( wp_json_encode( $roles ) );
	if ( get_option( 'ic_core_roles_version' ) === $version ) {
		return;
	}

	$admin = get_role( 'administrator' );
	if ( $admin ) {
		foreach ( ic_core_enquiry_caps() as $cap => $grant ) {
			$admin->add_cap( $cap );
		}
		$admin->add_cap( 'submit_enquiries' );
	}

	// remove_role + add_role rewrites a role's abilities; users keep the role, because it's stored on them by name.
	list( $slug, $label ) = $roles['staff'];
	$editor               = get_role( 'editor' );
	remove_role( $slug );
	add_role( $slug, $label, array_merge( $editor ? $editor->capabilities : array(), ic_core_enquiry_caps() ) );

	list( $slug, $label ) = $roles['enquiries'];
	remove_role( $slug );
	add_role( $slug, $label, array( 'submit_enquiries' => true ) );

	list( $slug, $label ) = $roles['preview'];
	remove_role( $slug );
	add_role(
		$slug,
		$label,
		array(
			'read'               => true,
			'edit_posts'         => true,
			'edit_others_posts'  => true,
			'edit_pages'         => true,
			'edit_others_pages'  => true,
			'read_private_posts' => true,
			'read_private_pages' => true,
		)
	);

	update_option( 'ic_core_roles_version', $version );
	ic_core_log( 'roles updated' );
}
