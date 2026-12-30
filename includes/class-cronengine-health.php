<?php
/**
 * How well cron runs on this site, and why not.
 *
 * Works without a CronEngine account. The only request it makes is to this
 * site's own wp-cron.php, the same one WordPress makes to start cron.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CronEngine_Health {

	const DELAYS_OPTION  = 'cronengine_delays';
	const LOOPBACK_CACHE = 'cronengine_loopback';

	/** Sent instead of a cron lock, so wp-cron.php answers without running anything. */
	const CHECK = 'cronengine-check';

	/** An event is overdue from here on. */
	const OVERDUE_AFTER = 5 * MINUTE_IN_SECONDS;

	/** Cron that ran this late in the last days is worth a warning. */
	const LATE_AFTER = 15 * MINUTE_IN_SECONDS;

	const DAYS = 7;

	public static function boot() {
		if ( defined( 'DOING_CRON' ) && DOING_CRON && ! self::is_check() ) {
			add_action( 'init', array( __CLASS__, 'record_delay' ), 0 );
		}
	}

	/** Whether this request is our own test of wp-cron.php. */
	public static function is_check() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- compared with a fixed word, nothing is done with it.
		return isset( $_GET['doing_wp_cron'] ) && self::CHECK === $_GET['doing_wp_cron'];
	}

	// ---------------------------------------------------------------------
	// How late cron runs
	// ---------------------------------------------------------------------

	/**
	 * Cron is starting: remember how long the oldest task had been waiting.
	 *
	 * Looking at the list is not enough. Opening any admin page starts cron, so
	 * by the time somebody looks, last night's delay is gone.
	 */
	public static function record_delay() {
		// CronEngine's own interval is a choice, not a delay.
		if ( CronEngine_Cron::is_ours() ) {
			return;
		}

		$due   = array_filter( array_keys( self::crons() ), 'is_int' );
		$delay = $due ? time() - min( $due ) : 0;
		if ( $delay < self::OVERDUE_AFTER ) {
			return;
		}

		$delays = self::delays();
		$today  = gmdate( 'Y-m-d' );
		if ( isset( $delays[ $today ] ) && $delays[ $today ] >= $delay ) {
			return;
		}

		$delays[ $today ] = $delay;
		update_option( self::DELAYS_OPTION, $delays, false );
	}

	/** The longest wait in the last days, in seconds. */
	public static function worst_delay() {
		$delays = self::delays();

		return $delays ? max( $delays ) : 0;
	}

	/** @return array<string,int> Day => the longest wait, for the last days only. */
	private static function delays() {
		$delays = get_option( self::DELAYS_OPTION, array() );
		$oldest = gmdate( 'Y-m-d', time() - self::DAYS * DAY_IN_SECONDS );

		return array_filter(
			is_array( $delays ) ? array_map( 'intval', $delays ) : array(),
			static function ( $day ) use ( $oldest ) {
				return (string) $day > $oldest;
			},
			ARRAY_FILTER_USE_KEY
		);
	}

	// ---------------------------------------------------------------------
	// What is scheduled
	// ---------------------------------------------------------------------

	/**
	 * Every scheduled event, first due first.
	 *
	 * @return array<int, array{hook:string, at:int, schedule:string, overdue:bool}>
	 */
	public static function events() {
		$after  = self::OVERDUE_AFTER + self::patience();
		$events = array();

		foreach ( self::crons() as $timestamp => $hooks ) {
			if ( ! is_int( $timestamp ) || ! is_array( $hooks ) ) {
				continue;
			}
			foreach ( $hooks as $hook => $entries ) {
				foreach ( (array) $entries as $entry ) {
					$events[] = array(
						'hook'     => (string) $hook,
						'at'       => $timestamp,
						'schedule' => ! empty( $entry['schedule'] ) ? (string) $entry['schedule'] : '',
						'overdue'  => time() - $timestamp > $after,
					);
				}
			}
		}

		usort(
			$events,
			static function ( $a, $b ) {
				return $a['at'] - $b['at'];
			}
		);

		return $events;
	}

	public static function overdue_count() {
		return count( wp_list_filter( self::events(), array( 'overdue' => true ) ) );
	}

	/**
	 * How long a task may wait without being late, because cron is called on an
	 * interval: CronEngine's own, or up to an hour for a cron job at the host.
	 */
	private static function patience() {
		if ( CronEngine_Cron::is_ours() ) {
			return (int) CronEngine_State::get()['interval'] * MINUTE_IN_SECONDS;
		}

		return CronEngine_Cron::disabled_in_config() ? HOUR_IN_SECONDS : 0;
	}

	private static function crons() {
		$crons = _get_cron_array();

		return is_array( $crons ) ? $crons : array();
	}

	// ---------------------------------------------------------------------
	// Whether the site can start its own cron
	// ---------------------------------------------------------------------

	/**
	 * Whether this site can reach its own wp-cron.php, which is how a page view
	 * starts cron. Kept for an hour.
	 *
	 * @param bool $ask Make the request when there is no answer yet.
	 * @return array{ok:bool, reason:string, detail:string}|null Null when not known.
	 */
	public static function loopback( $ask = false ) {
		$known = get_transient( self::LOOPBACK_CACHE );
		if ( is_array( $known ) && isset( $known['ok'], $known['reason'], $known['detail'] ) ) {
			return $known;
		}
		if ( ! $ask ) {
			return null;
		}

		$result = self::read( self::call_cron( self::CHECK, 5 ) );
		set_transient( self::LOOPBACK_CACHE, $result, HOUR_IN_SECONDS );

		return $result;
	}

	/** Start cron now, whatever turned the visitor trigger off. */
	public static function run_now() {
		$result = self::read( self::call_cron( '', 10 ) );

		// A slow answer means it is working through the tasks, so that says
		// nothing about whether the site can be reached.
		if ( 'timeout' !== $result['reason'] ) {
			set_transient( self::LOOPBACK_CACHE, $result, HOUR_IN_SECONDS );
		}

		return $result;
	}

	/** The request WordPress makes itself, but waiting for the answer. */
	private static function call_cron( $key, $timeout ) {
		// WordPress's own filter: a site behind a password sets it here.
		$request = apply_filters(
			'cron_request', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- not ours to name.
			array(
				'url'  => add_query_arg( 'doing_wp_cron', $key, site_url( 'wp-cron.php' ) ),
				'key'  => $key,
				'args' => array(
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter.
					'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
				),
			),
			$key
		);

		return wp_remote_post(
			$request['url'],
			array_merge(
				$request['args'],
				array(
					'timeout'  => $timeout,
					'blocking' => true,
				)
			)
		);
	}

	private static function read( $response ) {
		$result = static function ( $reason, $detail = '' ) {
			return array(
				'ok'     => '' === $reason,
				'reason' => $reason,
				'detail' => $detail,
			);
		};

		if ( is_wp_error( $response ) ) {
			$message = $response->get_error_message();

			return $result( preg_match( '/timed? ?out|cURL error 28/i', $message ) ? 'timeout' : 'network', $message );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 401 === $status ) {
			return $result( 'password', 'HTTP 401' );
		}
		if ( $status < 200 || $status >= 300 ) {
			return $result( 403 === $status ? 'blocked' : 'status', 'HTTP ' . $status );
		}

		// wp-cron.php answers with an empty page. A web page means that
		// something else answered, such as a login or maintenance page.
		if ( false !== stripos( (string) wp_remote_retrieve_body( $response ), '<html' ) ) {
			return $result( 'other_page', 'HTTP ' . $status );
		}

		return $result( '' );
	}

	// ---------------------------------------------------------------------
	// The verdict
	// ---------------------------------------------------------------------

	/**
	 * One plain answer: does cron run on time here, and if not, why.
	 *
	 * level  good, warning or problem
	 * cure   whether calling the site from outside solves it
	 *
	 * @param bool $ask Test wp-cron.php when that was not done in the last hour.
	 * @return array{level:string, title:string, text:string, fix:string, cure:bool}
	 */
	public static function verdict( $ask = false ) {
		$verdict = static function ( $level, $title, $text, $fix = '', $cure = false ) {
			return compact( 'level', 'title', 'text', 'fix', 'cure' );
		};

		if ( CronEngine_Cron::is_ours() ) {
			return $verdict(
				'good',
				__( 'CronEngine keeps this site on time', 'cronengine' ),
				__( 'It calls this site on a schedule, so posts and tasks do not wait for a visitor.', 'cronengine' )
			);
		}

		if ( CronEngine_State::is_connected() ) {
			return $verdict(
				'warning',
				__( 'CronEngine has stopped calling this site', 'cronengine' ),
				__( 'Nothing is skipped: until it calls again, WordPress does the work when someone visits.', 'cronengine' ),
				__( 'Check the job in CronEngine, and that this site answers requests to wp-cron.php.', 'cronengine' )
			);
		}

		$overdue = self::overdue_count();
		$worst   = self::worst_delay();
		$is_late = $overdue > 0 || $worst >= self::LATE_AFTER + self::patience();

		if ( CronEngine_Cron::disabled_in_config() ) {
			if ( ! $is_late ) {
				return $verdict(
					'good',
					__( 'Your scheduled posts and tasks run on time', 'cronengine' ),
					__( 'They do not depend on visitors: something else, such as a cron job at your host, starts them (DISABLE_WP_CRON in wp-config.php).', 'cronengine' )
				);
			}

			return $verdict(
				'problem',
				__( 'Nothing starts your scheduled posts and tasks on time', 'cronengine' ),
				__( 'Visitors no longer start them, because wp-config.php contains the line DISABLE_WP_CRON. The cron job that should do it instead is missing or runs too rarely.', 'cronengine' ),
				__( 'Remove that line from wp-config.php, or have wp-cron.php called on a schedule.', 'cronengine' ),
				true
			);
		}

		// ALTERNATE_WP_CRON runs cron inside the visit, without a request to itself.
		$loopback = defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON ? null : self::loopback( $ask );
		if ( null !== $loopback && ! $loopback['ok'] ) {
			return self::unreachable( $verdict, $loopback );
		}

		if ( $is_late ) {
			return $verdict(
				'warning',
				__( 'Your scheduled posts and tasks run late', 'cronengine' ),
				$worst >= self::LATE_AFTER
					? sprintf(
						/* translators: %s: a length of time, for example "3 hours" */
						__( 'WordPress only looks at the clock when someone visits. In the last 7 days something waited up to %s, because nobody came by or because a page cache answered instead.', 'cronengine' ),
						human_time_diff( 0, $worst )
					)
					: __( 'WordPress only looks at the clock when someone visits, and some tasks are waiting for that now.', 'cronengine' ),
				__( 'Let something call your site on a schedule, so nothing waits for a visitor.', 'cronengine' ),
				true
			);
		}

		return $verdict(
			'good',
			__( 'Your scheduled posts and tasks run on time', 'cronengine' ),
			__( 'Nothing has run late so far. WordPress only looks at the clock when someone visits, so in quiet hours a post can still be late.', 'cronengine' )
		);
	}

	/** The site cannot call itself, so a visit cannot start cron. */
	private static function unreachable( $verdict, array $loopback ) {
		$title = __( 'Your site cannot start its scheduled posts and tasks', 'cronengine' );

		switch ( $loopback['reason'] ) {
			case 'password':
				return $verdict(
					'problem',
					$title,
					__( 'WordPress does that by calling its own file wp-cron.php, but a password protects this site (HTTP 401).', 'cronengine' ),
					__( 'Leave wp-cron.php out of the password protection. An outside service needs the same, or the user name and password.', 'cronengine' )
				);
			case 'blocked':
				return $verdict(
					'problem',
					$title,
					__( 'WordPress does that by calling its own file wp-cron.php, but a firewall or security plugin refuses it (HTTP 403).', 'cronengine' ),
					__( 'Allow requests to wp-cron.php in your security plugin, or ask your host.', 'cronengine' )
				);
			case 'other_page':
				return $verdict(
					'problem',
					$title,
					__( 'WordPress does that by calling its own file wp-cron.php, but another page answers, such as a login or maintenance page.', 'cronengine' ),
					__( 'Leave wp-cron.php out of your login, maintenance or coming soon page.', 'cronengine' )
				);
			case 'status':
				return $verdict(
					'problem',
					$title,
					sprintf(
						/* translators: %s: the answer of the server, for example "HTTP 500" */
						__( 'WordPress does that by calling its own file wp-cron.php, but that answers with an error (%s).', 'cronengine' ),
						$loopback['detail']
					),
					__( 'Look in the error log of your site, or ask your host.', 'cronengine' )
				);
			default:
				// The server cannot reach itself. From outside it often works.
				return $verdict(
					'problem',
					$title,
					sprintf(
						/* translators: %s: the error WordPress reported */
						__( 'WordPress does that by calling its own file wp-cron.php, but this server could not reach it: %s', 'cronengine' ),
						$loopback['detail']
					),
					__( 'Ask your host to allow the site to call itself, or have wp-cron.php called from outside.', 'cronengine' ),
					true
				);
		}
	}
}
