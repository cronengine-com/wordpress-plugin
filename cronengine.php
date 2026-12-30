<?php
/**
 * Plugin Name:       CronEngine: Missed Schedule Fix and Cron Scheduler
 * Plugin URI:        https://cronengine.com/wordpress-cron
 * Description:       Publishes scheduled posts that missed their time, shows which cron tasks are late and why, and can run WP-Cron on a real schedule.
 * Version:           1.1.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            CronEngine
 * Author URI:        https://cronengine.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       cronengine
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CRONENGINE_VERSION', '1.1.0' );
define( 'CRONENGINE_FILE', __FILE__ );
define( 'CRONENGINE_DIR', plugin_dir_path( __FILE__ ) );

// The CronEngine address. Only ever changed for testing against another copy.
if ( ! defined( 'CRONENGINE_APP_URL' ) ) {
	define( 'CRONENGINE_APP_URL', 'https://cronengine.com' );
}

require_once CRONENGINE_DIR . 'includes/class-cronengine-state.php';
require_once CRONENGINE_DIR . 'includes/class-cronengine-api.php';
require_once CRONENGINE_DIR . 'includes/class-cronengine-cron.php';
require_once CRONENGINE_DIR . 'includes/class-cronengine-health.php';
require_once CRONENGINE_DIR . 'includes/class-cronengine-posts.php';

// Runs on every request, as early as a plugin can, because the visitor
// trigger it removes is hooked to `init`.
CronEngine_Cron::boot();
CronEngine_Health::boot();
CronEngine_Posts::boot();

register_activation_hook( __FILE__, array( 'CronEngine_Posts', 'activate' ) );

if ( is_admin() ) {
	require_once CRONENGINE_DIR . 'includes/class-cronengine-admin.php';
	require_once CRONENGINE_DIR . 'includes/class-cronengine-tools.php';
	CronEngine_Admin::boot();
	CronEngine_Tools::boot();
}

require_once CRONENGINE_DIR . 'includes/class-cronengine-site-health.php';
CronEngine_Site_Health::boot();
