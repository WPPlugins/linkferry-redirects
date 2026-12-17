<?php
/**
 * Plugin Name: LinkFerry Redirects
 * Description: Redirect old addresses to new ones with 301, 302, 307 or 410, also while the old page still exists, and clear the cached copy of the old page for rules of single addresses.
 * Version: 1.1.3
 * Requires at least: 6.5
 * Requires PHP: 8.1
 * Author: Commerce Consulting Services
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: linkferry-redirects
 * Domain Path: /languages
 */

namespace CommerceConsulting\LinkFerry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const VERSION    = '1.1.3';
const DB_VERSION = '2';

define( 'LINKFERRY_DIR', plugin_dir_path( __FILE__ ) );

require_once LINKFERRY_DIR . 'includes/keys.php';
require_once LINKFERRY_DIR . 'includes/graph.php';
require_once LINKFERRY_DIR . 'includes/regex.php';
require_once LINKFERRY_DIR . 'includes/validate.php';
require_once LINKFERRY_DIR . 'includes/csv.php';
require_once LINKFERRY_DIR . 'includes/log404.php';
require_once LINKFERRY_DIR . 'includes/schema.php';
require_once LINKFERRY_DIR . 'includes/cache.php';
require_once LINKFERRY_DIR . 'includes/rules.php';
require_once LINKFERRY_DIR . 'includes/slugs.php';
require_once LINKFERRY_DIR . 'includes/redirect.php';

if ( is_admin() ) {
	require_once LINKFERRY_DIR . 'includes/admin.php';
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once LINKFERRY_DIR . 'includes/cli.php';
}

register_activation_hook( __FILE__, __NAMESPACE__ . '\install' );
register_deactivation_hook(
	__FILE__,
	static function () {
		wp_clear_scheduled_hook( LOG_CRON );
	}
);
