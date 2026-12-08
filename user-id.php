<?php
/**
 * Plugin Name: User ID
 * Plugin URI: https://wordpress.org/plugins/user-id/
 * Description: A powerful developer and support toolkit to inspect users, track logins, securely impersonate users, and display user IDs.
 * Author: Aditya Shah
 * Version: 2.0.1
 * Author URI: https://theadityashah.com
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: user-id
 *
 * @package User_ID
 */

// Exit if accessed directly.
if (!defined('ABSPATH')) {
	exit;
}

// Define plugin constants.
define('USER_ID_VERSION', '2.0.1');
define('USER_ID_FILE', __FILE__);
define('USER_ID_DIR', plugin_dir_path(__FILE__));
define('USER_ID_URL', plugin_dir_url(__FILE__));

// Include the main plugin class.
require_once USER_ID_DIR . 'includes/class-plugin.php';

// Initialize the plugin.
function user_id_init()
{
	return User_ID_Plugin::get_instance();
}
add_action('plugins_loaded', 'user_id_init');

// Database setup on activation.
register_activation_hook(__FILE__, array('User_ID_Plugin', 'activate'));

// Cleanup scheduled crons on deactivation.
function user_id_deactivate() {
	wp_clear_scheduled_hook( 'user_id_daily_cleanup' );
}
register_deactivation_hook( __FILE__, 'user_id_deactivate' );

// Legacy shortcode support (DO NOT BREAK existing functionality).
function user_id_legacy_shortcode()
{
	$chosen = get_current_user_id();
	return "<p id='UID'>$chosen</p>";
}
// Note: Keeping the original casing for the shortcode callback.
add_shortcode('user-id', 'user_id_legacy_shortcode');