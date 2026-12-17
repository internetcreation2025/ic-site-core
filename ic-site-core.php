<?php
/**
 * Plugin Name:       IC Site Core
 * Plugin URI:        https://github.com/internetcreation2025/ic-site-core
 * Description:       The shared core of Internet Creation's headless WordPress sites: the connection to the Next.js website (refresh on save, Preview, view links), website enquiries, email sending, and the Website performance page.
 * Version:           1.0.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            Internet Creation
 * Author URI:        https://internetcreation.net
 * License:           GPL-2.0-or-later
 *
 * Each client site also runs its own small site plugin: content types, fields, and the filters that
 * tell this plugin about them (see README.md). Settings go in wp-config.php, never in the code:
 *   define( 'IC_CORE_FRONTEND_URL', 'https://example.co.uk' );  // the Next.js site, no trailing slash
 *   define( 'IC_CORE_REVALIDATE_SECRET', '...' );               // same value as REVALIDATE_SECRET in Vercel
 *   define( 'IC_CORE_PREVIEW_SECRET', '...' );                  // same value as PREVIEW_SECRET in Vercel
 *   define( 'IC_CORE_VERCEL_BYPASS', '...' );                   // optional: Vercel protection bypass
 *   define( 'IC_CORE_SMTP_LOGIN', '...' ); define( 'IC_CORE_SMTP_KEY', '...' ); // optional: else Settings > Email
 */

defined( 'ABSPATH' ) || exit;

define( 'IC_CORE_VERSION', '1.0.0' );
define( 'IC_CORE_FILE', __FILE__ );
define( 'IC_CORE_DIR', __DIR__ . '/' );

require_once IC_CORE_DIR . 'includes/settings.php';
require_once IC_CORE_DIR . 'includes/class-ic-core-updater.php';

// Updates come from GitHub releases. Hooked straight away so WordPress's own update checks see it.
( new IC_Core_Updater( IC_CORE_FILE, IC_CORE_VERSION ) )->hooks();

/**
 * Load the features once every plugin is loaded. Waiting lets us spot a site whose own plugin
 * still contains these features (an older all-in-one site plugin). Then this plugin stands by and
 * says so, instead of loading the same features twice.
 */
add_action( 'plugins_loaded', 'ic_core_boot', 1 );
function ic_core_boot() {
	if ( ic_core_old_site_plugin() ) {
		add_action( 'admin_notices', 'ic_core_standby_notice' );
		return;
	}
	require_once IC_CORE_DIR . 'includes/frontend.php';
	require_once IC_CORE_DIR . 'includes/preview.php';
	require_once IC_CORE_DIR . 'includes/roles.php';
	require_once IC_CORE_DIR . 'includes/enquiries.php';
	require_once IC_CORE_DIR . 'includes/email.php';
	require_once IC_CORE_DIR . 'includes/insights.php';
	do_action( 'ic_core_loaded' );
}

/** True while the site's own plugin still has the features this plugin provides. */
function ic_core_old_site_plugin() {
	return function_exists( 'yeates_revalidate' ) || function_exists( 'ic_insights_page' );
}

function ic_core_standby_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	echo '<div class="notice notice-warning"><p><strong>IC Site Core is standing by.</strong> This site\'s own plugin still contains the same features, so they keep running from there. Update the site plugin to its slim version and IC Site Core takes over automatically.</p></div>';
}
