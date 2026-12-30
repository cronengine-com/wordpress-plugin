<?php
/**
 * Tools, CronEngine: connect, see how cron is running, change the interval,
 * disconnect. What works without an account (the verdict, missed posts and
 * scheduled tasks) is in class-cronengine-tools.php.
 *
 * Connecting works like "sign in with" on other sites. The admin is sent to
 * CronEngine with a random `state` and a PKCE challenge, signs in or signs up
 * there, and comes back here with a one-time code. The code and the PKCE
 * verifier (which never leaves this server) are traded for the site key.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CronEngine_Admin {

	const PAGE        = 'cronengine';
	const CAPABILITY  = 'manage_options';
	const PENDING     = 'cronengine_connect_';
	const MESSAGE     = 'cronengine_message_';

	/** @var string */
	private static $hook = '';

	public static function boot() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );

		add_action( 'admin_post_cronengine_connect', array( __CLASS__, 'start_connect' ) );
		add_action( 'admin_post_cronengine_interval', array( __CLASS__, 'change_interval' ) );
		add_action( 'admin_post_cronengine_disconnect', array( __CLASS__, 'disconnect' ) );
		add_action( 'admin_post_cronengine_moved', array( __CLASS__, 'moved' ) );
		add_action( 'admin_post_cronengine_forget', array( __CLASS__, 'forget' ) );

		add_filter( 'allowed_redirect_hosts', array( __CLASS__, 'allow_cronengine_redirect' ) );
		// WordPress strips these from the address bar after the page loads, so
		// a notice shows once and not again on refresh.
		add_filter( 'removable_query_args', array( __CLASS__, 'removable_args' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( CRONENGINE_FILE ), array( __CLASS__, 'action_links' ) );
	}

	// ---------------------------------------------------------------------
	// Wiring
	// ---------------------------------------------------------------------

	public static function menu() {
		self::$hook = (string) add_management_page(
			__( 'CronEngine', 'cronengine' ),
			__( 'CronEngine', 'cronengine' ),
			self::CAPABILITY,
			self::PAGE,
			array( __CLASS__, 'render' )
		);

		add_action( 'load-' . self::$hook, array( __CLASS__, 'handle_return' ) );
	}

	public static function assets( $hook ) {
		if ( $hook !== self::$hook ) {
			return;
		}

		wp_enqueue_style( 'cronengine-admin', plugins_url( 'assets/admin.css', CRONENGINE_FILE ), array(), CRONENGINE_VERSION );
		wp_enqueue_script( 'cronengine-admin', plugins_url( 'assets/admin.js', CRONENGINE_FILE ), array(), CRONENGINE_VERSION, true );
	}

	public static function allow_cronengine_redirect( $hosts ) {
		$hosts[] = (string) wp_parse_url( CRONENGINE_APP_URL, PHP_URL_HOST );

		return $hosts;
	}

	public static function removable_args( $args ) {
		$args[] = 'cronengine_notice';

		return $args;
	}

	public static function action_links( $links ) {
		array_unshift(
			$links,
			sprintf( '<a href="%s">%s</a>', esc_url( self::page_url() ), esc_html__( 'Open', 'cronengine' ) )
		);

		return $links;
	}

	public static function page_url( $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'tools.php' ) );
	}

	// ---------------------------------------------------------------------
	// Actions
	// ---------------------------------------------------------------------

	/**
	 * Connect: remember a state and a verifier, and send the admin to CronEngine.
	 *
	 * On a copied site the connection it carries is dropped first. It belongs
	 * to the address it was copied from, which keeps it.
	 */
	public static function start_connect() {
		self::guard( 'cronengine_connect' );

		if ( CronEngine_State::is_copy() ) {
			CronEngine_State::forget();
		}

		self::send_to_connect();
	}

	/**
	 * The site was moved, not copied: delete the old address's connection in
	 * CronEngine, so it stops calling an address that is gone, then connect
	 * this one.
	 */
	public static function moved() {
		self::guard( 'cronengine_moved' );

		if ( ! CronEngine_State::is_copy() ) {
			self::back( '' );
		}

		$result = CronEngine_Api::disconnect_old_address();

		// Already gone on CronEngine's side is as good as deleted.
		if ( ! $result['ok'] && 401 !== $result['status'] ) {
			self::back( 'moved_failed', $result['message'] );
		}

		CronEngine_State::forget();
		self::send_to_connect();
	}

	private static function send_to_connect() {
		$site_url = CronEngine_State::current_url();
		$state    = wp_generate_password( 40, false );
		$verifier = wp_generate_password( 64, false );

		set_transient(
			self::PENDING . get_current_user_id(),
			array(
				'state'    => $state,
				'verifier' => $verifier,
				'site_url' => $site_url,
			),
			30 * MINUTE_IN_SECONDS
		);

		wp_safe_redirect(
			CronEngine_Api::connect_url(
				array(
					'site_url'              => $site_url,
					'return_url'            => self::page_url(),
					'state'                 => $state,
					'code_challenge'        => rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' ),
					'code_challenge_method' => 'S256',
					'site_name'             => get_bloginfo( 'name' ),
					'plugin_version'        => CRONENGINE_VERSION,
				)
			)
		);
		exit;
	}

	/**
	 * Back from CronEngine, with a code or a cancellation.
	 *
	 * Runs before the page renders, and always ends in a redirect to the bare
	 * page, so the code never stays in the address bar, the history, or a
	 * Referer header.
	 */
	public static function handle_return() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- `state` is the check here: it was generated for this admin and only CronEngine has it.
		if ( ! isset( $_GET['cronengine_code'] ) && ! isset( $_GET['cronengine_error'] ) ) {
			return;
		}
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to connect this site.', 'cronengine' ) );
		}

		$pending = get_transient( self::PENDING . get_current_user_id() );
		$state   = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$code    = isset( $_GET['cronengine_code'] ) ? sanitize_text_field( wp_unslash( $_GET['cronengine_code'] ) ) : '';
		$error   = isset( $_GET['cronengine_error'] ) ? sanitize_key( wp_unslash( $_GET['cronengine_error'] ) ) : '';
		// phpcs:enable

		if ( ! is_array( $pending ) || '' === $state || ! hash_equals( (string) $pending['state'], $state ) ) {
			self::back( 'expired' );
		}

		delete_transient( self::PENDING . get_current_user_id() );

		if ( '' !== $error ) {
			self::back( 'cancelled' );
		}

		$result = CronEngine_Api::exchange( $code, (string) $pending['verifier'], (string) $pending['site_url'] );
		if ( ! $result['ok'] || empty( $result['data']['key'] ) ) {
			self::back( 'error', $result['message'] );
		}

		CronEngine_State::connect(
			sanitize_text_field( (string) $result['data']['key'] ),
			(string) $pending['site_url'],
			isset( $result['data']['site'] ) && is_array( $result['data']['site'] ) ? $result['data']['site'] : null
		);

		self::back( 'connected' );
	}

	public static function change_interval() {
		self::guard( 'cronengine_interval' );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() checked it.
		$minutes = isset( $_POST['minutes'] ) ? absint( wp_unslash( $_POST['minutes'] ) ) : 0;
		$result  = CronEngine_Api::set_interval( $minutes );

		if ( $result['ok'] ) {
			if ( isset( $result['data']['site'] ) && is_array( $result['data']['site'] ) ) {
				CronEngine_State::remember_status( $result['data']['site'] );
			} else {
				delete_transient( CronEngine_State::STATUS_CACHE );
			}
			self::back( 'saved' );
		}

		self::handle_failure( $result );
	}

	public static function disconnect() {
		self::guard( 'cronengine_disconnect' );

		// A copy only lets go of what it carries. The original stays connected.
		if ( CronEngine_State::is_copy() ) {
			CronEngine_State::forget();
			self::back( 'copy_cleared' );
		}

		$result = CronEngine_Api::disconnect();

		// Already gone on CronEngine's side is as good as disconnected.
		if ( $result['ok'] || 401 === $result['status'] ) {
			CronEngine_State::forget();
			self::back( 'disconnected' );
		}

		self::back( 'disconnect_failed', $result['message'] );
	}

	/** Forget the connection on this site only, for when CronEngine cannot be reached. */
	public static function forget() {
		self::guard( 'cronengine_forget' );

		CronEngine_State::forget();
		self::back( 'forgotten' );
	}

	/** Capability and nonce, for every form on the page. */
	public static function guard( $action ) {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to manage CronEngine.', 'cronengine' ) );
		}
		check_admin_referer( $action );
	}

	/** A failed call. A 401 means the key is gone, so the plugin lets go too. */
	private static function handle_failure( array $result ) {
		if ( 401 === $result['status'] ) {
			CronEngine_State::forget();
			self::back( 'revoked' );
		}

		self::back( 'error', $result['message'] );
	}

	/** Back to the page with a notice, and an optional message to show in it. */
	public static function back( $notice, $message = '' ) {
		if ( '' !== $message ) {
			set_transient( self::MESSAGE . get_current_user_id(), $message, MINUTE_IN_SECONDS );
		}

		wp_safe_redirect( self::page_url( array( 'cronengine_notice' => $notice ) ) );
		exit;
	}

	// ---------------------------------------------------------------------
	// Page
	// ---------------------------------------------------------------------

	public static function render() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$status  = null;
		$error   = '';
		$revoked = false;

		if ( CronEngine_State::is_connected() ) {
			$status = CronEngine_State::cached_status();

			if ( null === $status ) {
				$result = CronEngine_Api::site();

				if ( $result['ok'] && isset( $result['data']['site'] ) && is_array( $result['data']['site'] ) ) {
					$status = $result['data']['site'];
					CronEngine_State::remember_status( $status );
				} elseif ( 401 === $result['status'] ) {
					// Disconnected from CronEngine's side, or the account is gone.
					CronEngine_State::forget();
					$revoked = true;
				} else {
					$error = $result['message'];
				}
			}
		}

		echo '<div class="wrap cronengine">';
		echo '<h1 class="cronengine-title">' . self::logo() . esc_html__( 'CronEngine', 'cronengine' ) . '</h1>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- logo() is a fixed SVG.

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only, a fixed list of notices.
		$notice = isset( $_GET['cronengine_notice'] ) ? sanitize_key( wp_unslash( $_GET['cronengine_notice'] ) ) : '';
		if ( $revoked ) {
			self::notice( 'revoked' );
		} elseif ( '' !== $notice ) {
			self::notice( $notice );
		}

		echo '<div class="cronengine-sheet">';

		if ( CronEngine_State::is_connected() ) {
			self::render_connected( $status, $error );
		} elseif ( CronEngine_State::is_copy() ) {
			self::render_copy();
		} else {
			CronEngine_Tools::render_verdict();
		}

		// Connecting is offered last, or earlier when it solves what is wrong here.
		$offer = '' === CronEngine_State::stored_key();
		$early = $offer && CronEngine_Health::verdict()['cure'];

		CronEngine_Tools::render_posts();
		if ( $early ) {
			self::render_intro();
		}
		CronEngine_Tools::render_events();
		if ( $offer && ! $early ) {
			self::render_intro();
		}
		if ( CronEngine_State::is_connected() ) {
			self::render_account( $status );
		}

		echo '</div></div>';
	}

	// ---------------------------------------------------------------------
	// The sheet: one answer on top, then a row per subject
	// ---------------------------------------------------------------------

	/** @param string $level good, warning, problem or neutral. */
	public static function status_open( $level, $title ) {
		$icons = array(
			'good'    => 'yes-alt',
			'warning' => 'warning',
			'problem' => 'dismiss',
			'neutral' => 'info',
		);
		?>
		<div class="cronengine-status is-<?php echo esc_attr( $level ); ?>">
			<span class="dashicons dashicons-<?php echo esc_attr( $icons[ $level ] ); ?>" aria-hidden="true"></span>
			<div>
				<h2><?php echo esc_html( $title ); ?></h2>
		<?php
	}

	public static function status_close() {
		echo '</div></div>';
	}

	public static function row_open( $label ) {
		echo '<section class="cronengine-row"><h3>' . esc_html( $label ) . '</h3><div>';
	}

	public static function row_close() {
		echo '</div></section>';
	}

	/**
	 * A copied or moved site. It carries another address's connection, which
	 * is never used here. Connecting gives it its own; the moved case also
	 * removes the old one, after a clear warning.
	 */
	private static function render_copy() {
		$old = CronEngine_State::connected_label();
		$new = CronEngine_State::label( CronEngine_State::current_url() );

		/* translators: %s: the address of this site */
		self::status_open( 'neutral', sprintf( __( '%s is not connected', 'cronengine' ), $new ) );
		?>
			<p>
				<?php
				printf(
					/* translators: %s: the address the site was copied from, for example "example.com" */
					esc_html__( 'This site was copied from %s, and CronEngine only calls that address. Here, scheduled posts and tasks wait for a visitor.', 'cronengine' ),
					'<strong>' . esc_html( $old ) . '</strong>'
				);
				echo ' ';
				printf(
					/* translators: %s: the address the site was copied from */
					esc_html__( 'Nothing you do here changes %s.', 'cronengine' ),
					esc_html( $old )
				);
				?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="cronengine_connect">
				<?php wp_nonce_field( 'cronengine_connect' ); ?>
				<button type="submit" class="cronengine-button"><?php esc_html_e( 'Connect this site', 'cronengine' ); ?></button>
			</form>
		<?php
		self::status_close();

		self::row_open( __( 'Moved, not copied?', 'cronengine' ) );
		?>
			<p>
				<?php
				printf(
					/* translators: %s: the old address */
					esc_html__( 'If %s no longer exists, remove its connection too, so CronEngine stops calling the old address. Then this site is connected.', 'cronengine' ),
					esc_html( $old )
				);
				?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
				data-cronengine-confirm="<?php echo esc_attr( sprintf( /* translators: %s: the old address */ __( 'Only do this if %s is gone or no longer uses CronEngine. Its cron job in CronEngine is deleted. Continue?', 'cronengine' ), $old ) ); ?>">
				<input type="hidden" name="action" value="cronengine_moved">
				<?php wp_nonce_field( 'cronengine_moved' ); ?>
				<button type="submit" class="button"><?php esc_html_e( 'Remove the old connection and connect this site', 'cronengine' ); ?></button>
			</form>
		<?php
		self::row_close();
	}

	private static function render_intro() {
		self::row_open( __( 'Always on time', 'cronengine' ) );
		?>
			<p class="cronengine-answer"><?php esc_html_e( 'Stop depending on visitors', 'cronengine' ); ?></p>
			<p>
				<?php esc_html_e( 'CronEngine can call your site every few minutes, day and night. Posts, emails and backups then go out on time, even when nobody visits.', 'cronengine' ); ?>
			</p>
			<p>
				<?php esc_html_e( 'You also get an email when your site stops answering. If CronEngine ever stops calling, WordPress takes over again by itself.', 'cronengine' ); ?>
			</p>
			<form class="cronengine-connect" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="cronengine_connect">
				<?php wp_nonce_field( 'cronengine_connect' ); ?>
				<button type="submit" class="cronengine-button"><?php esc_html_e( 'Connect to CronEngine', 'cronengine' ); ?></button>
				<span class="cronengine-muted"><?php esc_html_e( 'Optional. Free account, no card needed.', 'cronengine' ); ?></span>
			</form>
			<p class="cronengine-muted">
				<?php
				printf(
					/* translators: 1: privacy policy link, 2: terms link */
					esc_html__( 'Connecting sends this site\'s address and name to CronEngine. See the %1$s and %2$s.', 'cronengine' ),
					'<a href="' . esc_url( CRONENGINE_APP_URL . '/privacy-policy' ) . '" target="_blank" rel="noopener">' . esc_html__( 'privacy policy', 'cronengine' ) . '</a>',
					'<a href="' . esc_url( CRONENGINE_APP_URL . '/terms' ) . '" target="_blank" rel="noopener">' . esc_html__( 'terms', 'cronengine' ) . '</a>'
				);
				?>
			</p>
		<?php
		self::row_close();
	}

	/**
	 * @param array|null $status What CronEngine reported, or null if it could not be asked.
	 * @param string     $error  Why it could not be asked.
	 */
	private static function render_connected( $status, $error ) {
		$job   = is_array( $status ) && isset( $status['job'] ) && is_array( $status['job'] ) ? $status['job'] : null;
		$state = CronEngine_State::get();
		$label = CronEngine_State::label( isset( $status['site_url'] ) ? (string) $status['site_url'] : (string) $state['site_url'] );
		$runs  = ! empty( $job['recent_runs'] ) ? $job['recent_runs'] : array();

		if ( CronEngine_State::is_overdue() ) {
			$level = 'warning';
			$title = __( 'CronEngine has stopped calling this site', 'cronengine' );
			$text  = sprintf(
				/* translators: %s: how long ago, for example "2 hours" */
				__( 'The last call was %s ago. Nothing is skipped: until CronEngine calls again, WordPress does the work when someone visits.', 'cronengine' ),
				human_time_diff( (int) $state['last_call'] )
			);
		} elseif ( null === $status ) {
			$level = 'neutral';
			$title = __( 'Connected to CronEngine', 'cronengine' );
			$text  = '';
		} elseif ( null === $job ) {
			$level = 'problem';
			$title = __( 'The cron job of this site is gone', 'cronengine' );
			$text  = __( 'It was deleted in CronEngine. Disconnect and connect again to create a new one.', 'cronengine' );
		} elseif ( 'active' !== $job['status'] ) {
			$level = 'neutral';
			$title = __( 'Paused in CronEngine', 'cronengine' );
			$text  = __( 'CronEngine does not call this site now. Resume the job in CronEngine to run on time again.', 'cronengine' );
		} elseif ( $runs && empty( $runs[0]['ok'] ) ) {
			$level = 'warning';
			$title = __( 'The last call to this site failed', 'cronengine' );
			$text  = __( 'CronEngine tries again at the next time. If it keeps failing, look at the answers below.', 'cronengine' );
		} else {
			$level = 'good';
			$title = __( 'CronEngine keeps this site on time', 'cronengine' );
			if ( empty( $state['called'] ) ) {
				$minutes = max( 1, (int) $state['interval'] );
				/* translators: %d: number of minutes */
				$text = sprintf( _n( 'The first call comes within %d minute.', 'The first call comes within %d minutes.', $minutes, 'cronengine' ), $minutes );
			} else {
				$text = sprintf(
					/* translators: 1: the address of the site, 2: how long ago, for example "3 mins" */
					__( '%1$s was last called %2$s ago. Your posts and tasks no longer wait for a visitor.', 'cronengine' ),
					$label,
					human_time_diff( (int) $state['last_call'] )
				);
			}
		}

		self::status_open( $level, $title );
		foreach ( array_filter( array( $text, $error ) ) as $line ) {
			echo '<p>' . esc_html( $line ) . '</p>';
		}
		if ( CronEngine_Cron::disabled_in_config() ) {
			echo '<p class="cronengine-muted">' . esc_html__( 'Note: wp-config.php contains DISABLE_WP_CRON. While that line is there, WordPress cannot take over if CronEngine stops calling.', 'cronengine' ) . '</p>';
		}
		self::status_close();

		if ( null !== $job ) {
			self::render_interval( $status, $job );
			if ( $runs ) {
				self::render_runs( $runs );
			}
		}
	}

	private static function render_interval( array $status, array $job ) {
		self::row_open( __( 'How often', 'cronengine' ) );

		if ( null !== $job['interval_minutes'] && ! empty( $status['intervals'] ) ) :
			?>
			<form class="cronengine-segments" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="cronengine_interval">
				<?php wp_nonce_field( 'cronengine_interval' ); ?>
				<?php foreach ( $status['intervals'] as $option ) : ?>
					<?php $current = (int) $option['minutes'] === (int) $job['interval_minutes']; ?>
					<button type="submit" name="minutes" value="<?php echo esc_attr( (string) (int) $option['minutes'] ); ?>"
						class="<?php echo $current ? 'is-current' : ''; ?>" aria-pressed="<?php echo $current ? 'true' : 'false'; ?>" <?php disabled( $current ); ?>
						title="<?php echo esc_attr( self::runs_label( (int) $option['minutes'] ) ); ?>">
						<?php echo esc_html( self::interval_label( (int) $option['minutes'] ) ); ?>
					</button>
				<?php endforeach; ?>
			</form>
			<?php
		else :
			echo '<p>' . esc_html__( 'This job\'s schedule was changed in CronEngine, so it is managed there.', 'cronengine' ) . '</p>';
		endif;
		?>
			<p class="cronengine-muted">
				<?php
				/* translators: %s: date and time */
				echo esc_html( sprintf( __( 'Next call: %s.', 'cronengine' ), self::when( $job['next_run_at'], '-' ) ) );
				if ( isset( $status['plan']['name'] ) ) {
					/* translators: %s: the name of the plan, for example "Free" */
					echo ' ' . esc_html( sprintf( __( 'Your plan: %s.', 'cronengine' ), (string) $status['plan']['name'] ) );
				}
				if ( ! empty( $status['plan']['upgrade_url'] ) && ! empty( $status['intervals'] ) && 1 !== (int) $status['intervals'][0]['minutes'] ) :
					?>
					<a href="<?php echo esc_url( (string) $status['plan']['upgrade_url'] ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'See faster plans', 'cronengine' ); ?></a>
				<?php endif; ?>
			</p>
		<?php
		self::row_close();
	}

	private static function render_runs( array $runs ) {
		self::row_open( __( 'Last calls', 'cronengine' ) );
		?>
			<table class="cronengine-table cronengine-runs">
				<thead class="screen-reader-text">
					<tr>
						<th scope="col"><?php esc_html_e( 'Result', 'cronengine' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Time', 'cronengine' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Answer', 'cronengine' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $runs as $run ) : ?>
						<tr>
							<td class="<?php echo ! empty( $run['ok'] ) ? 'cronengine-ok' : 'cronengine-failed'; ?>"><?php echo esc_html( ! empty( $run['ok'] ) ? __( 'Worked', 'cronengine' ) : __( 'Failed', 'cronengine' ) ); ?></td>
							<td><?php echo esc_html( self::when( $run['at'], '-' ) ); ?></td>
							<td class="cronengine-muted">
								<?php
								echo esc_html(
									( null !== $run['http_status'] ? 'HTTP ' . (int) $run['http_status'] : __( 'No answer', 'cronengine' ) )
									. ( null !== $run['duration_ms'] ? ', ' . number_format_i18n( (int) $run['duration_ms'] ) . ' ms' : '' )
								);
								?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php
		self::row_close();
	}

	/** Last on a connected site: more settings, and the way out. */
	private static function render_account( $status ) {
		$manage = isset( $status['job']['manage_url'] ) ? (string) $status['job']['manage_url'] : '';

		self::row_open( __( 'Your CronEngine account', 'cronengine' ) );
		if ( '' !== $manage ) :
			?>
			<p><?php esc_html_e( 'Slack, Discord and webhook alerts, retries and the full history are in CronEngine. Changes you make there show up here.', 'cronengine' ); ?></p>
			<p><a class="button" href="<?php echo esc_url( $manage ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open in CronEngine', 'cronengine' ); ?></a></p>
		<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
				data-cronengine-confirm="<?php esc_attr_e( 'Disconnect this site? Its cron job in CronEngine is deleted, and your posts and tasks wait for a visitor again.', 'cronengine' ); ?>">
				<input type="hidden" name="action" value="cronengine_disconnect">
				<?php wp_nonce_field( 'cronengine_disconnect' ); ?>
				<button type="submit" class="button-link button-link-delete"><?php esc_html_e( 'Disconnect this site', 'cronengine' ); ?></button>
			</form>
		<?php
		self::row_close();
	}

	private static function notice( $key ) {
		$message = get_transient( self::MESSAGE . get_current_user_id() );
		delete_transient( self::MESSAGE . get_current_user_id() );
		$detail = is_string( $message ) ? $message : '';

		$notices = array(
			'connected'         => array( 'success', __( 'Connected. CronEngine now runs your scheduled posts and tasks on time.', 'cronengine' ) ),
			'published'         => array( 'success', '' !== $detail ? $detail : __( 'Published.', 'cronengine' ) ),
			'publish_none'      => array( 'warning', __( 'Nothing was published. The post was published already, or another plugin stopped it.', 'cronengine' ) ),
			'auto_on'           => array( 'success', __( 'Scheduled posts that miss their time are now published automatically.', 'cronengine' ) ),
			'auto_off'          => array( 'success', __( 'Missed posts are no longer published automatically.', 'cronengine' ) ),
			'cron_started'      => array( 'success', __( 'WordPress is working through the late tasks now. Reload this page in a minute.', 'cronengine' ) ),
			'cron_failed'       => array( 'error', '' !== $detail ? $detail : __( 'Could not start the late tasks.', 'cronengine' ) ),
			'checked'           => array( 'success', __( 'Checked again.', 'cronengine' ) ),
			'saved'             => array( 'success', __( 'Interval saved.', 'cronengine' ) ),
			'disconnected'      => array( 'success', __( 'Disconnected. Your posts and tasks wait for a visitor again, as in any WordPress site.', 'cronengine' ) ),
			'forgotten'         => array( 'warning', __( 'The connection was removed from this site. If the cron job still exists in CronEngine, delete it under Settings, Connected sites.', 'cronengine' ) ),
			'cancelled'         => array( 'info', __( 'Nothing was connected.', 'cronengine' ) ),
			'expired'           => array( 'error', __( 'That connection attempt expired or did not start here. Click Connect to CronEngine to try again.', 'cronengine' ) ),
			'revoked'           => array( 'warning', __( 'This site was disconnected in CronEngine, so your posts and tasks wait for a visitor again. Connect again to switch back.', 'cronengine' ) ),
			'error'             => array( 'error', '' !== $detail ? $detail : __( 'Something went wrong. Please try again.', 'cronengine' ) ),
			'disconnect_failed' => array( 'error', '' !== $detail ? $detail : __( 'Could not disconnect. Please try again.', 'cronengine' ) ),
			'copy_cleared'      => array( 'success', __( 'The copied connection was removed from this site. The site it was copied from is still connected.', 'cronengine' ) ),
			'moved_failed'      => array( 'error', '' !== $detail ? $detail : __( 'Could not remove the old connection. Please try again, or use Connect this site.', 'cronengine' ) ),
		);

		if ( ! isset( $notices[ $key ] ) ) {
			return;
		}

		list( $type, $text ) = $notices[ $key ];
		echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( $text ) . '</p>';

		if ( 'disconnect_failed' === $key ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><p>';
			echo '<input type="hidden" name="action" value="cronengine_forget">';
			wp_nonce_field( 'cronengine_forget' );
			echo '<button type="submit" class="button">' . esc_html__( 'Remove the connection from this site only', 'cronengine' ) . '</button>';
			echo '</p></form>';
		}

		echo '</div>';
	}

	/**
	 * What an interval costs from the plan, as CronEngine counts it: a 30-day
	 * month of calls. Shown on hover, for whoever shares one plan across sites.
	 */
	private static function runs_label( $minutes ) {
		$runs = (int) round( 43200 / max( 1, $minutes ) );

		/* translators: %s: number of runs, for example "720" */
		return sprintf( _n( 'About %s run a month', 'About %s runs a month', $runs, 'cronengine' ), number_format_i18n( $runs ) );
	}

	private static function interval_label( $minutes ) {
		if ( 1 === $minutes ) {
			return __( 'Every minute', 'cronengine' );
		}
		if ( 60 === $minutes ) {
			return __( 'Every hour', 'cronengine' );
		}
		if ( $minutes > 60 && 0 === $minutes % 60 ) {
			$hours = intdiv( $minutes, 60 );

			/* translators: %d: number of hours */
			return sprintf( _n( 'Every %d hour', 'Every %d hours', $hours, 'cronengine' ), $hours );
		}

		/* translators: %d: number of minutes */
		return sprintf( _n( 'Every %d minute', 'Every %d minutes', $minutes, 'cronengine' ), $minutes );
	}

	/** A UTC ISO time from CronEngine, in this site's timezone and format. */
	private static function when( $iso, $empty ) {
		$timestamp = is_string( $iso ) ? strtotime( $iso ) : false;
		if ( ! $timestamp ) {
			return $empty;
		}

		return self::date( $timestamp );
	}

	/** A moment, in this site's timezone and format. */
	public static function date( $timestamp ) {
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
	}

	private static function logo() {
		return '<svg class="cronengine-logo" viewBox="0 0 64 64" fill="none" aria-hidden="true" focusable="false">'
			. '<defs>'
			. '<linearGradient id="cronengine-ring" x1="16" y1="8" x2="48" y2="56" gradientUnits="userSpaceOnUse"><stop offset="0" stop-color="#FB923C"/><stop offset="0.58" stop-color="#F97316"/><stop offset="1" stop-color="#EA580C"/></linearGradient>'
			. '<linearGradient id="cronengine-face" x1="22" y1="18" x2="44" y2="48" gradientUnits="userSpaceOnUse"><stop offset="0" stop-color="#1F2937"/><stop offset="1" stop-color="#0F172A"/></linearGradient>'
			. '</defs>'
			. '<path d="M 47.6 14.4 A 23.5 23.5 0 1 1 16.4 14.4" stroke="url(#cronengine-ring)" stroke-width="5.8" stroke-linecap="round"/>'
			. '<circle cx="32" cy="32" r="16.6" fill="url(#cronengine-face)" stroke="#FDBA74" stroke-width="2"/>'
			. '<line x1="32" y1="32" x2="25" y2="27.8" stroke="#FFF7ED" stroke-width="3.8" stroke-linecap="round"/>'
			. '<line x1="32" y1="32" x2="41.2" y2="26.4" stroke="#FFF7ED" stroke-width="3.3" stroke-linecap="round"/>'
			. '<circle cx="32" cy="32" r="3" fill="#FFF7ED"/>'
			. '</svg>';
	}
}
