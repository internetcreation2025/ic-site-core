<?php
/**
 * Connection to the Next.js website:
 * - tells the website to refresh when content changes (POST /api/revalidate)
 * - points the "Preview" and "View" buttons at the website
 * - sends anyone who lands on WordPress's own pages to the website
 */

defined( 'ABSPATH' ) || exit;

/** The website's address, no trailing slash ('' until IC_CORE_FRONTEND_URL is set). */
function ic_core_frontend_url() {
	return rtrim( (string) ic_core_setting( 'FRONTEND_URL' ), '/' );
}

/** The website path for a post. Must match the website's routes (see ic_core_url_bases). */
function ic_core_frontend_path( $post ) {
	$post = get_post( $post );
	if ( ! $post ) {
		return '/';
	}
	$bases = ic_core_url_bases();
	// Drafts that were never published have no slug yet: preview them at one made from the title.
	$slug = $post->post_name ? $post->post_name : sanitize_title( $post->post_title );
	if ( isset( $bases[ $post->post_type ] ) ) {
		return trailingslashit( $bases[ $post->post_type ] ) . $slug;
	}
	if ( 'page' === $post->post_type ) {
		if ( (int) get_option( 'page_on_front' ) === $post->ID ) {
			return '/';
		}
		return $post->post_name ? '/' . get_page_uri( $post ) : '/' . $slug;
	}
	return '/';
}

/**
 * Headers for any call to the website. If IC_CORE_VERCEL_BYPASS is set (Vercel: Settings >
 * Deployment Protection > Protection Bypass for Automation), it's sent so calls reach private previews.
 */
function ic_core_frontend_headers( $headers = array() ) {
	$bypass = ic_core_setting( 'VERCEL_BYPASS' );
	if ( $bypass ) {
		$headers['x-vercel-protection-bypass'] = $bypass;
	}
	return $headers;
}

/* ---------------------------------------------------------------- refresh the website */

add_action( 'save_post', 'ic_core_on_save', 20, 2 );
add_action( 'before_delete_post', 'ic_core_on_delete', 10, 2 );
add_action( 'acf/options_page/save', 'ic_core_on_options_save', 20, 2 );

function ic_core_on_save( $post_id, $post ) {
	if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
		return;
	}
	if ( in_array( $post->post_type, ic_core_content_types(), true ) ) {
		ic_core_revalidate( $post->post_type );
	}
}

function ic_core_on_delete( $post_id, $post ) {
	if ( $post && in_array( $post->post_type, ic_core_content_types(), true ) ) {
		ic_core_revalidate( $post->post_type );
	}
}

function ic_core_on_options_save( $post_id, $menu_slug ) {
	if ( ic_core_settings_page() === $menu_slug ) {
		ic_core_revalidate( 'settings' );
	}
}

/**
 * Ask the website to refresh. Content is cross-linked everywhere (menus, cards, listings),
 * so every change refreshes the whole site: sites are small and rebuild in seconds.
 * Also callable after changing content in code: ic_core_revalidate( 'reason' ).
 */
function ic_core_revalidate( $reason ) {
	$url    = ic_core_frontend_url();
	$secret = ic_core_setting( 'REVALIDATE_SECRET' );
	if ( ! $url || ! $secret ) {
		return;
	}
	static $sent = false; // once per request, however many posts are saved
	if ( $sent ) {
		return;
	}
	$sent = true;

	$response = wp_remote_post(
		$url . '/api/revalidate',
		array(
			'timeout'  => 5,
			'blocking' => true,
			'headers'  => ic_core_frontend_headers(
				array(
					'Content-Type'        => 'application/json',
					'x-revalidate-secret' => $secret,
				)
			),
			'body'     => wp_json_encode( array( 'tags' => array( 'wordpress' ), 'reason' => $reason ) ),
		)
	);
	$code = is_wp_error( $response ) ? $response->get_error_message() : wp_remote_retrieve_response_code( $response );
	ic_core_log( "revalidate ({$reason}): {$code}" );
}

/* ---------------------------------------------------------------- preview and view links */

add_filter( 'preview_post_link', 'ic_core_preview_link', 10, 2 );
function ic_core_preview_link( $link, $post ) {
	$secret = ic_core_setting( 'PREVIEW_SECRET' );
	if ( ! ic_core_frontend_url() || ! $secret ) {
		return $link;
	}
	return add_query_arg(
		array(
			'secret' => rawurlencode( $secret ),
			'id'     => $post->ID,
			'type'   => $post->post_type,
			'path'   => rawurlencode( ic_core_frontend_path( $post ) ),
		),
		ic_core_frontend_url() . '/api/draft'
	);
}

add_filter( 'post_type_link', 'ic_core_view_link', 10, 2 );
add_filter( 'page_link', 'ic_core_view_link', 10, 2 );
function ic_core_view_link( $link, $post ) {
	if ( ! ic_core_frontend_url() || is_preview() ) {
		return $link;
	}
	$post = get_post( $post );
	if ( ! $post || ! in_array( $post->post_type, ic_core_content_types(), true ) ) {
		return $link;
	}
	return ic_core_frontend_url() . ic_core_frontend_path( $post );
}

/* ---------------------------------------------------------------- WordPress's own pages */

add_action( 'template_redirect', 'ic_core_redirect_front_end' );
function ic_core_redirect_front_end() {
	if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( function_exists( 'is_graphql_http_request' ) && is_graphql_http_request() ) ) {
		return;
	}
	$url = ic_core_frontend_url();
	if ( ! $url ) {
		return;
	}
	$path = is_singular() ? ic_core_frontend_path( get_queried_object() ) : '/';
	wp_redirect( $url . $path, 301 ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- the website is another host
	exit;
}

// Keep the CMS out of search engines.
add_filter( 'wp_robots', 'wp_robots_no_robots' );
