<?php
/**
 * Plugin Name:       W3PIE Roster Manager
 * Plugin URI:        https://github.com/pastorhudson/w3pie-callsigns
 * Description:       Shows the weekly FCC check of the W3PIE membership roster (new call signs, upgrades, GMRS calls, expiring licenses) on a private page, applies its changes to the roster page when you choose, adds, removes and marks members, and prints the roster as a PDF handout. The FCC work runs on GitHub; this plugin only fetches the results.
 * Version:           0.1.0
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Update URI:        https://github.com/pastorhudson/w3pie-callsigns
 * Author:            W3PIE
 * License:           MIT
 * Text Domain:       w3pie-roster-check
 *
 * @package W3PIE_Roster_Check
 */

defined( 'ABSPATH' ) || exit;

define( 'W3PIE_ROSTER_CHECK_VERSION', '0.1.0' );
define( 'W3PIE_ROSTER_CHECK_FILE', __FILE__ );

require_once __DIR__ . '/includes/class-roster-table.php';
require_once __DIR__ . '/includes/class-results.php';
require_once __DIR__ . '/includes/class-report-page.php';
require_once __DIR__ . '/includes/class-admin.php';
require_once __DIR__ . '/includes/class-updater.php';

const W3PIE_ROSTER_CHECK_CRON = 'w3pie_roster_check_fetch';

add_action( W3PIE_ROSTER_CHECK_CRON, array( 'W3PIE\RosterCheck\Results', 'fetch' ) );

if ( is_admin() ) {
	W3PIE\RosterCheck\Admin::hooks();
}

( new W3PIE\RosterCheck\Updater( __FILE__, W3PIE_ROSTER_CHECK_VERSION ) )->hooks();

/**
 * On activation: fetch twice a day, starting in a minute. WordPress runs its
 * schedule when someone visits the site, so a fetch can come a little late.
 */
register_activation_hook(
	__FILE__,
	static function () {
		if ( ! wp_next_scheduled( W3PIE_ROSTER_CHECK_CRON ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'twicedaily', W3PIE_ROSTER_CHECK_CRON );
		}
	}
);

register_deactivation_hook(
	__FILE__,
	static function () {
		wp_clear_scheduled_hook( W3PIE_ROSTER_CHECK_CRON );
	}
);

// Keep the schedule if it was lost (for example after a site move).
add_action(
	'init',
	static function () {
		if ( ! wp_next_scheduled( W3PIE_ROSTER_CHECK_CRON ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'twicedaily', W3PIE_ROSTER_CHECK_CRON );
		}
	}
);
