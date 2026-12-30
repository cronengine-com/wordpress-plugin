<?php
/**
 * Scheduled posts that missed their time ("Missed schedule").
 *
 * WordPress publishes a scheduled post from a cron event. When cron does not
 * run, or that one event got lost, the post stays scheduled in the past. This
 * finds those posts, publishes them when an admin asks, and does it by itself
 * when that is switched on.
 *
 * Works without a CronEngine account and sends nothing anywhere.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CronEngine_Posts {

	const OPTION = 'cronengine_posts';

	/** A post counts as missed from here on, so WordPress gets its turn first. */
	const LATE_AFTER = 2 * MINUTE_IN_SECONDS;

	/** How often a page view looks for missed posts. */
	const CHECK_EVERY = 5 * MINUTE_IN_SECONDS;

	/** Most posts one page view publishes; the next check takes the rest. */
	const PER_CHECK = 5;

	/** A lock this old was left behind by a request that died. */
	const LOCK_TIMEOUT = 5 * MINUTE_IN_SECONDS;

	public static function boot() {
		add_action( 'shutdown', array( __CLASS__, 'publish_automatically' ), 100 );

		// Around WordPress's own publishing (priority 10), see before_wordpress().
		add_action( 'publish_future_post', array( __CLASS__, 'before_wordpress' ), 9 );
		add_action( 'publish_future_post', array( __CLASS__, 'after_wordpress' ), 11 );
	}

	/**
	 * auto       publish missed posts without being asked
	 * since      only posts due after this moment, so a post that was forgotten
	 *            years ago never appears by surprise
	 * checked    when a page view last looked
	 * published  how many posts were published automatically, `last` is when
	 *
	 * @return array{auto:bool, since:int, checked:int, published:int, last:int}
	 */
	public static function settings() {
		$settings = get_option( self::OPTION, array() );

		return wp_parse_args(
			is_array( $settings ) ? $settings : array(),
			array(
				'auto'      => false,
				'since'     => 0,
				'checked'   => 0,
				'published' => 0,
				'last'      => 0,
			)
		);
	}

	/** On for a fresh install. A site that already used the plugin keeps what it had. */
	public static function activate() {
		if ( false === get_option( self::OPTION ) && '' === CronEngine_State::stored_key() ) {
			self::set_auto( true );
		}
	}

	public static function set_auto( $on ) {
		$settings = self::settings();
		if ( $on && ! $settings['auto'] ) {
			$settings['since'] = time();
		}
		$settings['auto'] = (bool) $on;

		// Autoloaded: every request reads it.
		update_option( self::OPTION, $settings, true );
	}

	// ---------------------------------------------------------------------
	// Finding
	// ---------------------------------------------------------------------

	/**
	 * Missed posts, oldest first.
	 *
	 * @param int $limit Most to return.
	 * @param int $since Only posts due after this timestamp.
	 * @return int[]
	 */
	public static function missed( $limit = 20, $since = 0 ) {
		global $wpdb;

		$types = self::types();
		if ( ! $types ) {
			return array();
		}

		$in = implode( ',', array_fill( 0, count( $types ), '%s' ) );

		// phpcs:disable WordPress.DB, PluginCheck.Security.DirectDB -- $in holds placeholders only, and a cached answer could publish a post twice.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_status = 'future' AND post_type IN ($in) AND post_date_gmt > %s AND post_date_gmt <= %s ORDER BY post_date_gmt ASC, ID ASC LIMIT %d",
				array_merge( $types, array( gmdate( 'Y-m-d H:i:s', max( 0, $since ) ), gmdate( 'Y-m-d H:i:s', time() - self::LATE_AFTER ), $limit ) )
			)
		);
		// phpcs:enable

		return array_map( 'intval', $ids );
	}

	/**
	 * The post types WordPress publishes on their date.
	 *
	 * Asked through the hook that does it, because a plugin that wants to keep
	 * future posts as they are (an event calendar, for example) removes it.
	 *
	 * @return string[]
	 */
	private static function types() {
		return array_values(
			array_filter(
				get_post_types(),
				static function ( $type ) {
					return false !== has_action( 'future_' . $type, '_future_post_hook' );
				}
			)
		);
	}

	// ---------------------------------------------------------------------
	// Publishing
	// ---------------------------------------------------------------------

	/**
	 * Publish one missed post, exactly as WordPress would have.
	 *
	 * @return bool Whether this call published it.
	 */
	public static function publish( $post_id ) {
		if ( ! self::lock( $post_id ) ) {
			return false;
		}

		// In cron nobody sees what a plugin prints here. In a page it would end
		// up in the output, or stop the redirect after a click.
		ob_start();

		try {
			// Somebody may have published it since the list was made.
			wp_cache_delete( $post_id, 'posts' );
			if ( 'future' !== get_post_status( $post_id ) ) {
				return false;
			}

			check_and_publish_future_post( $post_id );

			return 'publish' === get_post_status( $post_id );
		} finally {
			ob_end_clean();
			self::unlock( $post_id );
		}
	}

	/** At the end of a request, once every few minutes, when switched on. */
	public static function publish_automatically() {
		$settings = self::settings();
		if ( ! $settings['auto'] || time() - (int) $settings['checked'] < self::CHECK_EVERY ) {
			return;
		}
		if ( wp_installing() || ( defined( 'WP_CLI' ) && WP_CLI ) || CronEngine_Health::is_check() ) {
			return;
		}

		// Noted first, so other visitors do not start the same search.
		$settings['checked'] = time();
		update_option( self::OPTION, $settings, true );

		$ids = self::missed( self::PER_CHECK, (int) $settings['since'] );
		if ( ! $ids ) {
			return;
		}

		// The visitor has the page already where the server can do that, and a
		// closed tab does not stop a post halfway.
		ignore_user_abort( true );
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		}

		// As in cron: nobody is signed in.
		$user = get_current_user_id();
		wp_set_current_user( 0 );

		$published = 0;
		foreach ( $ids as $id ) {
			$published += self::publish( $id ) ? 1 : 0;
		}

		wp_set_current_user( $user );

		if ( $published > 0 ) {
			$settings               = self::settings();
			$settings['published'] += $published;
			$settings['last']       = time();
			update_option( self::OPTION, $settings, true );
		}
	}

	// ---------------------------------------------------------------------
	// One at a time
	// ---------------------------------------------------------------------

	/*
	 * A late visitor starts WordPress's cron and our check at the same moment,
	 * and both would publish the same post. That sends its emails and social
	 * posts twice. So both take the same lock first.
	 */

	/** WordPress is about to publish this post: wait if we are doing it. */
	public static function before_wordpress( $post_id ) {
		$post_id = (int) $post_id;
		$until   = microtime( true ) + 10;

		while ( ! self::lock( $post_id ) && microtime( true ) < $until ) {
			usleep( 200000 );
		}

		// WordPress skips the post when it sees that it is published already.
		wp_cache_delete( $post_id, 'posts' );
	}

	public static function after_wordpress( $post_id ) {
		self::unlock( (int) $post_id );
	}

	/** A row that only one request can insert, the way WordPress locks updates. */
	private static function lock( $post_id ) {
		global $wpdb;

		$name = self::lock_name( $post_id );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- a lock has to reach the database, not a cache.
		$insert = $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, (string) time() );
		if ( $wpdb->query( $insert ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
			return true;
		}

		$held = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
		if ( null === $held || (int) $held > time() - self::LOCK_TIMEOUT ) {
			return false;
		}

		// Left behind. Only the request that removes this exact row may go on.
		$removed = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $held ) );

		return $removed && $wpdb->query( $insert ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
		// phpcs:enable
	}

	private static function unlock( $post_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- see lock().
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", self::lock_name( $post_id ) ) );
	}

	private static function lock_name( $post_id ) {
		return 'cronengine_publish_' . (int) $post_id;
	}
}
