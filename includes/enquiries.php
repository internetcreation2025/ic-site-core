<?php
/**
 * Website enquiries.
 *
 * POST /wp-json/<ic_core_enquiry_namespace()>/enquiries  (Basic auth: the enquiries robot user + application password)
 * Only the website's server calls this (it has already checked the honeypot and the spam check).
 * Rate limited here too, per visitor and per day, so a flood of spam can't fill the inbox.
 *
 * Each enquiry is saved as a private "enquiry" post, emailed to the client, and deleted
 * automatically after the number of days set in Site settings (ACF option enquiry_retention_days, default 90).
 * Enquiries can hold health or other personal information: never in GraphQL or the public REST API.
 */

defined( 'ABSPATH' ) || exit;

/* ---------------------------------------------------------------- the private content type */

add_action( 'init', 'ic_core_register_enquiry_type' );
function ic_core_register_enquiry_type() {
	register_post_type(
		'enquiry',
		array(
			'labels'          => array(
				'name'          => 'Enquiries',
				'singular_name' => 'Enquiry',
				'edit_item'     => 'Enquiry',
				'view_item'     => 'View enquiry',
				'search_items'  => 'Search enquiries',
				'not_found'     => 'No enquiries found',
				'all_items'     => 'All enquiries',
				'menu_name'     => 'Enquiries',
			),
			'public'          => false,
			'show_ui'         => true,
			'show_in_menu'    => true,
			'menu_icon'       => 'dashicons-email-alt',
			'menu_position'   => 3,
			'supports'        => array( 'title' ),
			'rewrite'         => false,
			'query_var'       => false,
			'show_in_rest'    => false,
			'show_in_graphql' => false,
			'capability_type' => array( 'enquiry', 'enquiries' ),
			'map_meta_cap'    => true,
			'capabilities'    => array( 'create_posts' => 'do_not_allow' ), // only the website form creates them
		)
	);
}

/* ---------------------------------------------------------------- the form's address */

add_action( 'rest_api_init', 'ic_core_register_enquiry_route' );
function ic_core_register_enquiry_route() {
	register_rest_route(
		ic_core_enquiry_namespace(),
		'/enquiries',
		array(
			'methods'             => 'POST',
			'callback'            => 'ic_core_create_enquiry',
			'permission_callback' => function () {
				return current_user_can( 'submit_enquiries' );
			},
		)
	);
}

function ic_core_create_enquiry( WP_REST_Request $request ) {
	ic_core_log( 'enquiry: request received' );

	$fields = ic_core_enquiry_fields();
	$data   = array();
	$errors = array();
	foreach ( $fields as $key => list( $label, $max, $required ) ) {
		$value = $request->get_param( $key );
		$value = is_string( $value ) ? trim( $value ) : '';
		$value = 'message' === $key ? sanitize_textarea_field( $value ) : sanitize_text_field( $value );
		$value = mb_substr( $value, 0, $max );
		if ( $required && '' === $value ) {
			$errors[] = $key;
		}
		$data[ $key ] = $value;
	}
	// Reply by phone needs a phone number; reply by email needs an email address.
	if ( isset( $fields['contact_by'] ) ) {
		$data['contact_by'] = 'email' === $data['contact_by'] ? 'email' : 'phone';
		if ( isset( $data[ $data['contact_by'] ] ) && '' === $data[ $data['contact_by'] ] ) {
			$errors[] = $data['contact_by'];
		}
	}
	if ( isset( $data['email'] ) && '' !== $data['email'] && ! is_email( $data['email'] ) ) {
		$errors[] = 'email';
	}
	if ( true !== $request->get_param( 'consent' ) ) {
		$errors[] = 'consent';
	}
	if ( $errors ) {
		$errors = array_values( array_unique( $errors ) );
		ic_core_log( 'enquiry: rejected, invalid fields: ' . implode( ',', $errors ) );
		return new WP_Error( 'invalid_enquiry', 'Some fields are missing or invalid.', array( 'status' => 400, 'fields' => $errors ) );
	}

	$limited = ic_core_enquiry_rate_limited( (string) $request->get_param( 'client' ) );
	if ( $limited ) {
		ic_core_log( "enquiry: rejected, rate limit ({$limited})" );
		return new WP_Error( 'too_many_enquiries', 'Too many enquiries. Please phone instead.', array( 'status' => 429 ) );
	}

	$name    = isset( $data['name'] ) && '' !== $data['name'] ? $data['name'] : 'Website enquiry';
	$post_id = wp_insert_post(
		array(
			'post_type'   => 'enquiry',
			'post_status' => 'private',
			'post_title'  => sprintf( '%s – %s', $name, wp_date( 'j M Y, H:i' ) ),
		),
		true
	);
	if ( is_wp_error( $post_id ) ) {
		ic_core_log( 'enquiry: could not save – ' . $post_id->get_error_message() );
		return new WP_Error( 'save_failed', 'Could not save the enquiry.', array( 'status' => 500 ) );
	}
	foreach ( $data as $key => $value ) {
		update_post_meta( $post_id, "_enquiry_{$key}", $value );
	}

	$emailed = ic_core_email_enquiry( $post_id, $data, $name );
	update_post_meta( $post_id, '_enquiry_emailed', $emailed ? 'yes' : 'no' );

	ic_core_log( "enquiry: saved #{$post_id}, emailed: " . ( $emailed ? 'yes' : 'no' ) );
	return rest_ensure_response( array( 'ok' => true ) );
}

/**
 * At most 5 enquiries an hour from one visitor and 50 a day in total.
 * $client is an anonymous visitor id sent by the website (a hash, never the raw IP address).
 * Returns false when the enquiry may go ahead, or which limit was hit.
 */
function ic_core_enquiry_rate_limited( $client ) {
	$day_key = 'ic_core_enq_day_' . wp_date( 'Ymd' );
	$day     = (int) get_transient( $day_key );
	if ( $day >= 50 ) {
		return 'daily';
	}
	if ( '' !== $client ) {
		$visitor_key = 'ic_core_enq_' . substr( hash_hmac( 'sha256', $client, wp_salt( 'nonce' ) ), 0, 32 );
		$visitor     = (int) get_transient( $visitor_key );
		if ( $visitor >= 5 ) {
			return 'visitor';
		}
		set_transient( $visitor_key, $visitor + 1, HOUR_IN_SECONDS );
	}
	set_transient( $day_key, $day + 1, DAY_IN_SECONDS );
	return false;
}

function ic_core_email_enquiry( $post_id, $data, $name ) {
	$to = function_exists( 'get_field' ) ? get_field( 'enquiry_email', 'option' ) : '';
	$to = $to ? $to : get_option( 'admin_email' );

	$lines = array();
	foreach ( ic_core_enquiry_fields() as $key => list( $label ) ) {
		if ( isset( $data[ $key ] ) && '' !== $data[ $key ] ) {
			$lines[] = "{$label}: {$data[ $key ]}";
		}
	}
	$lines[] = '';
	$lines[] = 'View in WordPress: ' . admin_url( "post.php?post={$post_id}&action=edit" );

	$headers = ! empty( $data['email'] ) ? array( 'Reply-To: ' . $name . ' <' . $data['email'] . '>' ) : array();
	return wp_mail( $to, 'New website enquiry from ' . $name, implode( "\n", $lines ), $headers );
}

/* ---------------------------------------------------------------- admin screens */

add_action( 'add_meta_boxes_enquiry', 'ic_core_enquiry_meta_box' );
function ic_core_enquiry_meta_box() {
	add_meta_box( 'ic_core_enquiry', 'Enquiry', 'ic_core_render_enquiry', 'enquiry', 'normal', 'high' );
	remove_meta_box( 'submitdiv', 'enquiry', 'side' ); // read-only: no Publish box
}

function ic_core_render_enquiry( $post ) {
	echo '<table class="widefat striped"><tbody>';
	foreach ( ic_core_enquiry_fields() as $key => list( $label ) ) {
		$value = get_post_meta( $post->ID, "_enquiry_{$key}", true );
		echo '<tr><th style="width:200px">' . esc_html( $label ) . '</th><td>' . nl2br( esc_html( $value ) ) . '</td></tr>';
	}
	$emailed = get_post_meta( $post->ID, '_enquiry_emailed', true );
	echo '<tr><th>Email sent</th><td>' . esc_html( $emailed ) . '</td></tr>';
	echo '</tbody></table>';
	echo '<p>Received ' . esc_html( get_the_date( 'j F Y, H:i', $post ) ) . '. This enquiry will be deleted automatically after ' . esc_html( ic_core_retention_days() ) . ' days.</p>';
}

/**
 * List columns: the enquiry, how to contact them, any extra questions the site plugin names
 * (filter ic_core_enquiry_list_columns, e.g. array( 'physio' ) ), and when it arrived.
 */
add_filter( 'manage_enquiry_posts_columns', 'ic_core_enquiry_columns' );
function ic_core_enquiry_columns( $cols ) {
	$columns = array(
		'cb'      => $cols['cb'],
		'title'   => 'Enquiry',
		'contact' => 'Contact',
	);
	$fields = ic_core_enquiry_fields();
	foreach ( (array) apply_filters( 'ic_core_enquiry_list_columns', array() ) as $key ) {
		if ( isset( $fields[ $key ] ) ) {
			$columns[ 'enq_' . $key ] = $fields[ $key ][0];
		}
	}
	$columns['date'] = 'Received';
	return $columns;
}

add_action( 'manage_enquiry_posts_custom_column', 'ic_core_enquiry_column', 10, 2 );
function ic_core_enquiry_column( $col, $post_id ) {
	if ( 'contact' === $col ) {
		echo esc_html( trim( get_post_meta( $post_id, '_enquiry_phone', true ) . ' ' . get_post_meta( $post_id, '_enquiry_email', true ) ) );
	} elseif ( 0 === strpos( $col, 'enq_' ) ) {
		echo esc_html( get_post_meta( $post_id, '_enquiry_' . substr( $col, 4 ), true ) );
	}
}

// Enquiries are private: show them in the list without needing the "Private" filter.
add_action( 'pre_get_posts', 'ic_core_enquiry_list_status' );
function ic_core_enquiry_list_status( $query ) {
	if ( is_admin() && $query->is_main_query() && 'enquiry' === $query->get( 'post_type' ) && ! $query->get( 'post_status' ) ) {
		$query->set( 'post_status', array( 'private' ) );
	}
}

/* ---------------------------------------------------------------- automatic deletion */

function ic_core_retention_days() {
	$days = function_exists( 'get_field' ) ? (int) get_field( 'enquiry_retention_days', 'option' ) : 0;
	return $days >= 7 ? $days : 90;
}

add_action( 'init', 'ic_core_schedule_enquiry_cleanup' );
function ic_core_schedule_enquiry_cleanup() {
	if ( ! wp_next_scheduled( 'ic_core_delete_old_enquiries' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'ic_core_delete_old_enquiries' );
	}
}

add_action( 'ic_core_delete_old_enquiries', 'ic_core_delete_old_enquiries' );
function ic_core_delete_old_enquiries() {
	$old = get_posts(
		array(
			'post_type'      => 'enquiry',
			'post_status'    => 'any',
			'posts_per_page' => 200,
			'fields'         => 'ids',
			'date_query'     => array( array( 'before' => ic_core_retention_days() . ' days ago' ) ),
		)
	);
	foreach ( $old as $id ) {
		wp_delete_post( $id, true ); // permanent: no copy left in the bin
	}
	if ( $old ) {
		ic_core_log( 'deleted ' . count( $old ) . ' old enquiries' );
	}
}
