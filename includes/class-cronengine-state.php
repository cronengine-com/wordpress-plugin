<?php
/**
 * What the plugin remembers about its connection.
 *
 * Two options. The site key on its own and never autoloaded, because nothing
 * but an API call needs it. Everything else in one small autoloaded array,
 * because the safety net reads it on every request.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CronEngine_State {

	const KEY_OPTION   = 'cronengine_key';
	const STATE_OPTION = 'cronengine_state';
	const STATUS_CACHE = 'cronengine_status';

	/** Last calls are written at most this often, not on every cron run. */
	const CALL_RESOLUTION = 30;

	/**
	 * `called` is false until CronEngine's first call arrives. Until then
	 * `last_call` holds the moment of connecting, so the safety net counts
	 * from there.
	 *
	 * @return array{connected_at:int, last_call:int, called:bool, interval:int, site_url:string}
	 */
	public static function get() {
		$state = get_option( self::STATE_OPTION, array() );

		return wp_parse_args(
			is_array( $state ) ? $state : array(),
			array(
				'connected_at' => 0,
				'last_call'    => 0,
				'called'       => false,
				'interval'     => 15,
				'site_url'     => '',
			)
		);
	}

	/**
	 * The site key, or '' when there is none or it belongs to another site.
	 *
	 * A copied site carries the original's key in its database. That key is
	 * never handed out here, so nothing on the copy can act for the original.
	 */
	public static function key() {
		return self::is_copy() ? '' : self::stored_key();
	}

	/** The key as stored, whichever site it belongs to. */
	public static function stored_key() {
		$key = get_option( self::KEY_OPTION, '' );

		return is_string( $key ) && 0 === strpos( $key, 'cew_' ) ? $key : '';
	}

	/** Connected, and this is the site that was connected. */
	public static function is_connected() {
		return '' !== self::stored_key() && ! self::is_copy();
	}

	/**
	 * Whether this site carries the connection of another address.
	 *
	 * That happens when a site is copied (to staging, or as the start of a new
	 * site) or moved to another address. CronEngine only calls the address that
	 * was connected, so here WordPress keeps running cron on visits.
	 */
	public static function is_copy() {
		if ( '' === self::stored_key() ) {
			return false;
		}

		$connected = (string) self::get()['site_url'];
		if ( '' === $connected ) {
			return false;
		}

		// The raw option as well as the filtered address, so a plugin that
		// rewrites site_url() per language or domain is not taken for a copy.
		foreach ( array( self::current_url(), (string) get_option( 'siteurl' ) ) as $address ) {
			if ( self::same_address( $connected, $address ) ) {
				return false;
			}
		}

		return true;
	}

	/** The address that was connected, without the scheme. */
	public static function connected_label() {
		return self::label( (string) self::get()['site_url'] );
	}

	/**
	 * This site's address, as CronEngine should call it.
	 *
	 * The scheme follows the admin: CronEngine only sends the connect code back
	 * to an admin page on the same scheme, host and port as the site, and with
	 * FORCE_SSL_ADMIN on an http site the admin is https.
	 */
	public static function current_url() {
		return set_url_scheme( untrailingslashit( site_url() ), (string) wp_parse_url( admin_url(), PHP_URL_SCHEME ) );
	}

	/** An address for display: no scheme, no trailing slash. */
	public static function label( $url ) {
		return untrailingslashit( (string) preg_replace( '#^https?://#i', '', (string) $url ) );
	}

	/**
	 * Whether two addresses are the same site.
	 *
	 * http and https, a leading "www." and a trailing slash do not count: a
	 * site that moved to https is still the same site. Another host, port or
	 * folder does: that is a staging copy, a new site, or a move.
	 */
	private static function same_address( $a, $b ) {
		$normalise = static function ( $url ) {
			$url = strtolower( self::label( trim( (string) $url ) ) );

			return 0 === strpos( $url, 'www.' ) ? substr( $url, 4 ) : $url;
		};

		return '' !== $normalise( $b ) && $normalise( $a ) === $normalise( $b );
	}

	/**
	 * Store a fresh connection.
	 *
	 * @param string     $key      The site key from CronEngine.
	 * @param string     $site_url The address that was connected.
	 * @param array|null $status   The status that came with the key, if any.
	 */
	public static function connect( $key, $site_url, $status = null ) {
		update_option( self::KEY_OPTION, $key, false );
		update_option(
			self::STATE_OPTION,
			array(
				'connected_at' => time(),
				// Counted from now, so the safety net gives the first call
				// the same grace as any other.
				'last_call'    => time(),
				'called'       => false,
				'interval'     => self::interval_from( $status, 15 ),
				'site_url'     => $site_url,
			),
			true
		);
		self::cache_status( $status );
	}

	/** Forget the connection. WP-Cron's visitor trigger comes back on the next request. */
	public static function forget() {
		delete_option( self::KEY_OPTION );
		delete_option( self::STATE_OPTION );
		delete_transient( self::STATUS_CACHE );
	}

	/** Note that CronEngine just called wp-cron.php. */
	public static function record_call() {
		if ( ! self::is_connected() ) {
			return;
		}

		$state = self::get();
		if ( $state['called'] && time() - (int) $state['last_call'] < self::CALL_RESOLUTION ) {
			return;
		}

		$state['last_call'] = time();
		$state['called']    = true;
		update_option( self::STATE_OPTION, $state, true );
	}

	/** Keep the interval in step with what CronEngine reports. */
	public static function remember_status( $status ) {
		self::cache_status( $status );

		$interval = self::interval_from( $status, 0 );
		$state    = self::get();
		if ( $interval > 0 && $interval !== (int) $state['interval'] ) {
			$state['interval'] = $interval;
			update_option( self::STATE_OPTION, $state, true );
		}
	}

	public static function cached_status() {
		$status = get_transient( self::STATUS_CACHE );

		return is_array( $status ) ? $status : null;
	}

	/**
	 * How long without a call before the safety net turns WP-Cron back on.
	 *
	 * Two missed calls plus half an hour, and never under an hour, so a slow
	 * interval or one late run never trips it.
	 */
	public static function grace_seconds() {
		$interval = max( 1, (int) self::get()['interval'] );

		return max( HOUR_IN_SECONDS, ( 2 * $interval + 30 ) * MINUTE_IN_SECONDS );
	}

	/** Whether CronEngine has been quiet for too long. */
	public static function is_overdue() {
		if ( ! self::is_connected() ) {
			return false;
		}

		return time() - (int) self::get()['last_call'] > self::grace_seconds();
	}

	private static function cache_status( $status ) {
		if ( is_array( $status ) ) {
			set_transient( self::STATUS_CACHE, $status, MINUTE_IN_SECONDS );
		}
	}

	private static function interval_from( $status, $fallback ) {
		$minutes = isset( $status['job']['interval_minutes'] ) ? (int) $status['job']['interval_minutes'] : 0;

		return $minutes > 0 ? $minutes : $fallback;
	}
}
