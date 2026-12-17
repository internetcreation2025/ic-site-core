<?php
/**
 * Draft previews for the website.
 *
 * When an editor clicks "Preview", the website turns on draft mode and reads WordPress as the
 * preview user (role: ic_core_roles()['preview']). For that user only, GraphQL then:
 * - includes unpublished drafts in lists (so a new item can be previewed in place), and
 * - returns the latest unsaved changes (WordPress keeps them in an "autosave" when you click Preview).
 * Everyone else, including the public website, only ever sees published content.
 */

defined( 'ABSPATH' ) || exit;

/** Is this request from the preview user? */
function ic_core_is_preview_reader() {
	static $is = null;
	if ( null === $is ) {
		$user = wp_get_current_user();
		$is   = $user->exists() && in_array( ic_core_roles()['preview'][0], (array) $user->roles, true );
	}
	return $is;
}

/** The newest unsaved changes for a post, if they are newer than the saved post. */
function ic_core_preview_autosave( $post_id ) {
	$post = get_post( $post_id );
	if ( ! $post || ! in_array( $post->post_type, ic_core_content_types(), true ) ) {
		return null;
	}
	$autosave = wp_get_post_autosave( $post->ID ); // any author's autosave
	if ( $autosave && strtotime( $autosave->post_modified_gmt ) >= strtotime( $post->post_modified_gmt ) ) {
		return $autosave;
	}
	return null;
}

// Lists: include drafts.
add_filter( 'graphql_post_object_connection_query_args', 'ic_core_preview_include_drafts', 10, 1 );
function ic_core_preview_include_drafts( $query_args ) {
	if ( ic_core_is_preview_reader() ) {
		$query_args['post_status'] = array( 'publish', 'draft', 'pending', 'future', 'private' );
	}
	return $query_args;
}

// Custom fields: read them from the unsaved changes (ACF saves them there when you click Preview).
add_filter( 'acf/validate_post_id', 'ic_core_preview_acf_post_id', 10, 1 );
function ic_core_preview_acf_post_id( $post_id ) {
	if ( is_numeric( $post_id ) && ic_core_is_preview_reader() ) {
		$autosave = ic_core_preview_autosave( (int) $post_id );
		if ( $autosave ) {
			return $autosave->ID;
		}
	}
	return $post_id;
}

// Title and main text.
add_filter( 'the_title', 'ic_core_preview_title', 1, 2 );
function ic_core_preview_title( $title, $post_id = 0 ) {
	if ( $post_id && ic_core_is_preview_reader() ) {
		$autosave = ic_core_preview_autosave( $post_id );
		if ( $autosave ) {
			return $autosave->post_title;
		}
	}
	return $title;
}

add_filter( 'the_content', 'ic_core_preview_content', 1 );
function ic_core_preview_content( $content ) {
	$post_id = get_the_ID();
	if ( $post_id && ic_core_is_preview_reader() ) {
		$autosave = ic_core_preview_autosave( $post_id );
		if ( $autosave ) {
			return $autosave->post_content;
		}
	}
	return $content;
}
