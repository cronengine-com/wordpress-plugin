<?php
/**
 * Removing the plugin: end the connection and leave nothing behind.
 *
 * Deactivating keeps the connection, so turning the plugin off and on again
 * loses nothing. Deleting it tells CronEngine to delete the site's job, so it
 * does not keep calling a site that no longer expects it, and removes every
 * option, transient and user setting the plugin wrote. On a multisite that is
 * done for every site in the network.
 *
 * On a copied site the connection belongs to the address it was copied from,
 * so CronEngine is not told anything: deleting the plugin from a staging copy
 * must never disconnect the live site.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-cronengine-state.php';

/**
 * Clean up the current site.
 *
 * @param bool $tell Whether to tell CronEngine.
 * @return bool Whether CronEngine can be told about the next site too.
 */
function cronengine_uninstall_site( $tell ) {
	global $wpdb;

	// Empty on a copy, so only the site that was connected disconnects.
	$key = CronEngine_State::key();

	if ( $tell && '' !== $key ) {
		$url = defined( 'CRONENGINE_APP_URL' ) ? CRONENGINE_APP_URL : 'https://cronengine.com';

		// Best effort and short: an uninstall must not hang on a slow network.
		// After one failure the other sites of a network are not tried.
		$tell = ! is_wp_error(
			wp_remote_post(
				$url . '/api/v1/wordpress/disconnect',
				array(
					'timeout' => 5,
					'headers' => array(
						'Authorization' => 'Bearer ' . $key,
						'Content-Type'  => 'application/json',
						'Accept'        => 'application/json',
					),
					'body'    => '{}',
				)
			)
		);
	}

	foreach ( array( 'key', 'state', 'posts', 'delays' ) as $option ) {
		delete_option( 'cronengine_' . $option );
	}
	delete_transient( 'cronengine_status' );
	delete_transient( 'cronengine_loopback' );

	// Per-admin transients from an unfinished connect or a pending message, and
	// a lock that a crashed request left behind.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-off cleanup of this plugin's own rows.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_cronengine_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_cronengine_' ) . '%',
			$wpdb->esc_like( 'cronengine_publish_' ) . '%'
		)
	);

	return $tell;
}

if ( is_multisite() ) {
	$cronengine_tell = true;

	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $cronengine_site ) {
		switch_to_blog( $cronengine_site );
		$cronengine_tell = cronengine_uninstall_site( $cronengine_tell );
		restore_current_blog();
	}
} else {
	cronengine_uninstall_site( true );
}

delete_metadata( 'user', 0, 'cronengine_notice_dismissed', '', true );
delete_metadata( 'user', 0, 'cronengine_missed_dismissed', '', true );
