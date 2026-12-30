<?php
/**
 * What the page offers without an account: how cron is doing, posts that
 * missed their time, and the list of scheduled tasks. Plus the notice about
 * missed posts elsewhere in the admin.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CronEngine_Tools {

	const WELCOME_DISMISSED = 'cronengine_notice_dismissed';
	const MISSED_DISMISSED  = 'cronengine_missed_dismissed';

	/** Posts listed, and published by one click on "Publish all". */
	const POSTS = 20;

	/** Upcoming tasks shown before "Show all". */
	const EVENTS = 8;

	public static function boot() {
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );

		add_action( 'admin_post_cronengine_publish', array( __CLASS__, 'publish' ) );
		add_action( 'admin_post_cronengine_auto', array( __CLASS__, 'auto' ) );
		add_action( 'admin_post_cronengine_run', array( __CLASS__, 'run' ) );
		add_action( 'admin_post_cronengine_check', array( __CLASS__, 'check' ) );
		add_action( 'admin_post_cronengine_dismiss', array( __CLASS__, 'dismiss' ) );
	}

	// ---------------------------------------------------------------------
	// Actions
	// ---------------------------------------------------------------------

	/** Publish one missed post, or all of them when no post is named. */
	public static function publish() {
		CronEngine_Admin::guard( 'cronengine_publish' );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() checked it.
		$wanted = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
		$ids    = $wanted > 0 ? array( $wanted ) : CronEngine_Posts::missed( self::POSTS );
		$done   = array();

		foreach ( $ids as $id ) {
			if ( current_user_can( 'publish_post', $id ) && CronEngine_Posts::publish( $id ) ) {
				$done[] = $id;
			}
		}

		if ( ! $done ) {
			CronEngine_Admin::back( 'publish_none' );
		}

		CronEngine_Admin::back(
			'published',
			1 === count( $done )
				/* translators: %s: the title of a post */
				? sprintf( __( 'Published: %s', 'cronengine' ), self::title( $done[0] ) )
				/* translators: %s: number of posts */
				: sprintf( __( 'Published %s posts.', 'cronengine' ), number_format_i18n( count( $done ) ) )
		);
	}

	public static function auto() {
		CronEngine_Admin::guard( 'cronengine_auto' );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() checked it.
		$on = ! empty( $_POST['on'] );
		CronEngine_Posts::set_auto( $on );
		CronEngine_Admin::back( $on ? 'auto_on' : 'auto_off' );
	}

	/** Start cron for the overdue tasks. */
	public static function run() {
		CronEngine_Admin::guard( 'cronengine_run' );

		$result = CronEngine_Health::run_now();
		if ( $result['ok'] || 'timeout' === $result['reason'] ) {
			CronEngine_Admin::back( 'cron_started' );
		}

		CronEngine_Admin::back(
			'cron_failed',
			sprintf(
				/* translators: %s: the reason, for example "HTTP 403" */
				__( 'This site could not start its own cron: %s', 'cronengine' ),
				$result['detail']
			)
		);
	}

	/** Test wp-cron.php again instead of waiting for the hour to pass. */
	public static function check() {
		CronEngine_Admin::guard( 'cronengine_check' );

		delete_transient( CronEngine_Health::LOOPBACK_CACHE );
		CronEngine_Admin::back( 'checked' );
	}

	public static function dismiss() {
		CronEngine_Admin::guard( 'cronengine_dismiss' );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- guard() checked it.
		if ( isset( $_GET['missed'] ) ) {
			// Hides the posts missed so far. A new one shows the notice again.
			update_user_meta( get_current_user_id(), self::MISSED_DISMISSED, time() );
		} else {
			update_user_meta( get_current_user_id(), self::WELCOME_DISMISSED, 1 );
		}

		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url() );
		exit;
	}

	// ---------------------------------------------------------------------
	// Notices elsewhere in the admin
	// ---------------------------------------------------------------------

	/**
	 * Missed posts, on the Dashboard, the Plugins screen and lists of posts.
	 * On the Plugins screen also one line after installing. Nothing else.
	 */
	public static function notices() {
		$screen = get_current_screen();
		if ( ! $screen || ! current_user_can( CronEngine_Admin::CAPABILITY ) ) {
			return;
		}
		if ( ! in_array( $screen->base, array( 'dashboard', 'plugins', 'edit' ), true ) || $screen->in_admin( 'network' ) ) {
			return;
		}

		$seen  = (int) get_user_meta( get_current_user_id(), self::MISSED_DISMISSED, true );
		$count = count( CronEngine_Posts::missed( self::POSTS, $seen > 0 ? $seen - CronEngine_Posts::LATE_AFTER : 0 ) );
		if ( $count > 0 ) {
			self::notice(
				'warning',
				$count < self::POSTS
					/* translators: %s: number of posts */
					? sprintf( _n( '%s scheduled post missed its time and is still not published.', '%s scheduled posts missed their time and are still not published.', $count, 'cronengine' ), number_format_i18n( $count ) )
					/* translators: %s: number of posts */
					: sprintf( __( 'At least %s scheduled posts missed their time and are still not published.', 'cronengine' ), number_format_i18n( $count ) ),
				__( 'See and publish', 'cronengine' ),
				array( 'missed' => 1 )
			);
			return;
		}

		if ( 'plugins' !== $screen->base || get_user_meta( get_current_user_id(), self::WELCOME_DISMISSED, true ) ) {
			return;
		}

		self::notice(
			'info',
			CronEngine_Posts::settings()['auto']
				? __( 'CronEngine is on. A scheduled post that misses its time is now published automatically.', 'cronengine' )
				: __( 'CronEngine can now publish scheduled posts that miss their time, and shows which cron tasks run late.', 'cronengine' ),
			__( 'See how cron runs on this site', 'cronengine' ),
			array()
		);
	}

	private static function notice( $type, $text, $button, array $dismiss ) {
		$url = add_query_arg( array_merge( array( 'action' => 'cronengine_dismiss' ), $dismiss ), admin_url( 'admin-post.php' ) );
		?>
		<div class="notice notice-<?php echo esc_attr( $type ); ?>">
			<p><?php echo esc_html( $text ); ?></p>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( CronEngine_Admin::page_url() ); ?>"><?php echo esc_html( $button ); ?></a>
				<a style="margin-left: 10px;" href="<?php echo esc_url( wp_nonce_url( $url, 'cronengine_dismiss' ) ); ?>"><?php esc_html_e( 'Dismiss', 'cronengine' ); ?></a>
			</p>
		</div>
		<?php
	}

	// ---------------------------------------------------------------------
	// Page
	// ---------------------------------------------------------------------

	/** How cron is doing on a site that is not connected. */
	public static function render_verdict() {
		$verdict = CronEngine_Health::verdict( true );
		$badges  = array(
			'good'    => array( 'success', __( 'Good', 'cronengine' ) ),
			'warning' => array( 'warning', __( 'Late', 'cronengine' ) ),
			'problem' => array( 'error', __( 'Problem', 'cronengine' ) ),
		);
		$badge   = $badges[ $verdict['level'] ];
		?>
		<div class="cronengine-card">
			<div class="cronengine-head">
				<h2><?php echo esc_html( $verdict['title'] ); ?></h2>
				<span class="cronengine-badge cronengine-badge-<?php echo esc_attr( $badge[0] ); ?>"><?php echo esc_html( $badge[1] ); ?></span>
			</div>
			<p class="cronengine-lead"><?php echo esc_html( $verdict['text'] ); ?></p>
			<?php if ( '' !== $verdict['fix'] ) : ?>
				<p class="cronengine-fix"><strong><?php esc_html_e( 'What to do:', 'cronengine' ); ?></strong> <?php echo esc_html( $verdict['fix'] ); ?></p>
			<?php endif; ?>
			<?php if ( $verdict['cure'] ) : ?>
				<p class="cronengine-fix"><?php esc_html_e( 'A cron job at your host can do that. If you do not have one, CronEngine can call it for you, see below.', 'cronengine' ); ?></p>
			<?php endif; ?>
			<form class="cronengine-actions" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="cronengine_check">
				<?php wp_nonce_field( 'cronengine_check' ); ?>
				<button type="submit" class="button"><?php esc_html_e( 'Check again', 'cronengine' ); ?></button>
			</form>
		</div>
		<?php
	}

	public static function render_posts() {
		$settings = CronEngine_Posts::settings();
		$ids      = CronEngine_Posts::missed( self::POSTS + 1 );
		$more     = count( $ids ) > self::POSTS;
		$ids      = array_slice( $ids, 0, self::POSTS );
		?>
		<div class="cronengine-card">
			<div class="cronengine-head">
				<h2><?php esc_html_e( 'Missed scheduled posts', 'cronengine' ); ?></h2>
				<span class="cronengine-badge cronengine-badge-<?php echo $ids ? 'warning' : 'success'; ?>">
					<?php echo esc_html( $ids ? number_format_i18n( count( $ids ) ) . ( $more ? '+' : '' ) : __( 'None', 'cronengine' ) ); ?>
				</span>
			</div>

			<?php if ( $ids ) : ?>
				<p class="cronengine-lead"><?php esc_html_e( 'These should have been published already. They keep the date they were scheduled for.', 'cronengine' ); ?></p>
				<ul class="cronengine-list">
					<?php foreach ( $ids as $id ) : ?>
						<?php self::render_post( $id ); ?>
					<?php endforeach; ?>
				</ul>
				<?php if ( count( $ids ) > 1 ) : ?>
					<form class="cronengine-actions" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
						data-cronengine-confirm="<?php echo esc_attr( $more ? __( 'Publish the posts listed here now? The next ones are listed after that.', 'cronengine' ) : __( 'Publish all posts listed here now?', 'cronengine' ) ); ?>">
						<input type="hidden" name="action" value="cronengine_publish">
						<?php wp_nonce_field( 'cronengine_publish' ); ?>
						<button type="submit" class="button button-primary"><?php esc_html_e( 'Publish all', 'cronengine' ); ?></button>
					</form>
				<?php endif; ?>
			<?php else : ?>
				<p class="cronengine-lead"><?php esc_html_e( 'Every scheduled post was published.', 'cronengine' ); ?></p>
			<?php endif; ?>

			<form class="cronengine-switch" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="cronengine_auto">
				<input type="hidden" name="on" value="<?php echo $settings['auto'] ? '' : '1'; ?>">
				<?php wp_nonce_field( 'cronengine_auto' ); ?>
				<div>
					<h3><?php echo esc_html( $settings['auto'] ? __( 'Automatic publishing is on', 'cronengine' ) : __( 'Automatic publishing is off', 'cronengine' ) ); ?></h3>
					<p class="cronengine-muted">
						<?php
						if ( $settings['auto'] ) {
							esc_html_e( 'A post that misses its time is published on a visit a few minutes later.', 'cronengine' );
							if ( $settings['published'] > 0 ) {
								echo ' ';
								echo esc_html(
									sprintf(
										/* translators: 1: number of posts, 2: how long ago, for example "2 days" */
										_n( '%1$s post so far, the last one %2$s ago.', '%1$s posts so far, the last one %2$s ago.', (int) $settings['published'], 'cronengine' ),
										number_format_i18n( (int) $settings['published'] ),
										human_time_diff( (int) $settings['last'] )
									)
								);
							}
							if ( $ids ) {
								echo ' ' . esc_html__( 'Posts that were due before you turned it on wait for you.', 'cronengine' );
							}
						} else {
							esc_html_e( 'Turn it on to publish a post that misses its time on a visit a few minutes later. Posts that are late already wait for you.', 'cronengine' );
						}
						?>
					</p>
				</div>
				<button type="submit" class="button"><?php echo esc_html( $settings['auto'] ? __( 'Turn off', 'cronengine' ) : __( 'Turn on', 'cronengine' ) ); ?></button>
			</form>
		</div>
		<?php
	}

	private static function render_post( $id ) {
		$type = get_post_type_object( (string) get_post_type( $id ) );
		$due  = (int) get_post_time( 'U', true, $id );
		$link = get_edit_post_link( $id );
		?>
		<li>
			<div>
				<?php if ( $link ) : ?>
					<a href="<?php echo esc_url( $link ); ?>"><?php echo esc_html( self::title( $id ) ); ?></a>
				<?php else : ?>
					<strong><?php echo esc_html( self::title( $id ) ); ?></strong>
				<?php endif; ?>
				<span class="cronengine-muted">
					<?php
					printf(
						/* translators: 1: kind of post, for example "Post", 2: date and time, 3: a length of time, for example "3 hours" */
						esc_html__( '%1$s, due %2$s, %3$s late', 'cronengine' ),
						esc_html( $type ? $type->labels->singular_name : '' ),
						esc_html( CronEngine_Admin::date( $due ) ),
						esc_html( human_time_diff( $due ) )
					);
					?>
				</span>
			</div>
			<?php if ( current_user_can( 'publish_post', $id ) ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="cronengine_publish">
					<input type="hidden" name="post_id" value="<?php echo esc_attr( (string) $id ); ?>">
					<?php wp_nonce_field( 'cronengine_publish' ); ?>
					<button type="submit" class="button" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: the title of a post */ __( 'Publish now: %s', 'cronengine' ), self::title( $id ) ) ); ?>"><?php esc_html_e( 'Publish now', 'cronengine' ); ?></button>
				</form>
			<?php endif; ?>
		</li>
		<?php
	}

	public static function render_events() {
		$events   = CronEngine_Health::events();
		$overdue  = wp_list_filter( $events, array( 'overdue' => true ) );
		$upcoming = wp_list_filter( $events, array( 'overdue' => false ) );
		$first    = array_slice( $upcoming, 0, self::EVENTS );
		$rest     = array_slice( $upcoming, self::EVENTS );
		?>
		<div class="cronengine-card">
			<div class="cronengine-head">
				<h2><?php esc_html_e( 'Scheduled tasks', 'cronengine' ); ?></h2>
				<span class="cronengine-badge cronengine-badge-<?php echo $overdue ? 'warning' : 'success'; ?>">
					<?php
					echo esc_html(
						$overdue
							/* translators: %s: number of tasks */
							? sprintf( _n( '%s overdue', '%s overdue', count( $overdue ), 'cronengine' ), number_format_i18n( count( $overdue ) ) )
							: __( 'None overdue', 'cronengine' )
					);
					?>
				</span>
			</div>
			<p class="cronengine-lead"><?php esc_html_e( 'Everything WordPress and your plugins run through cron.', 'cronengine' ); ?></p>

			<?php if ( $overdue ) : ?>
				<form class="cronengine-actions" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="cronengine_run">
					<?php wp_nonce_field( 'cronengine_run' ); ?>
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Run overdue tasks now', 'cronengine' ); ?></button>
				</form>
			<?php endif; ?>

			<ul class="cronengine-list">
				<?php array_map( array( __CLASS__, 'render_event' ), array_merge( $overdue, $first ) ); ?>
			</ul>
			<?php if ( $rest ) : ?>
				<details class="cronengine-rest">
					<summary>
						<?php
						/* translators: %s: number of tasks */
						echo esc_html( sprintf( _n( 'Show %s more', 'Show %s more', count( $rest ), 'cronengine' ), number_format_i18n( count( $rest ) ) ) );
						?>
					</summary>
					<ul class="cronengine-list">
						<?php array_map( array( __CLASS__, 'render_event' ), $rest ); ?>
					</ul>
				</details>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function render_event( array $event ) {
		$name = self::event_name( $event['hook'] );
		?>
		<li>
			<div>
				<?php if ( '' !== $name ) : ?>
					<strong><?php echo esc_html( $name ); ?></strong>
				<?php endif; ?>
				<code><?php echo esc_html( $event['hook'] ); ?></code>
			</div>
			<div class="cronengine-event-when">
				<span class="<?php echo $event['overdue'] ? 'cronengine-late' : ''; ?>" title="<?php echo esc_attr( CronEngine_Admin::date( $event['at'] ) ); ?>">
					<?php
					if ( $event['overdue'] ) {
						/* translators: %s: a length of time, for example "3 hours" */
						echo esc_html( sprintf( __( '%s late', 'cronengine' ), human_time_diff( $event['at'] ) ) );
					} elseif ( $event['at'] <= time() ) {
						esc_html_e( 'Due now', 'cronengine' );
					} else {
						/* translators: %s: a length of time, for example "3 hours" */
						echo esc_html( sprintf( __( 'In %s', 'cronengine' ), human_time_diff( $event['at'] ) ) );
					}
					?>
				</span>
				<span class="cronengine-muted"><?php echo esc_html( self::schedule_name( $event['schedule'] ) ); ?></span>
			</div>
		</li>
		<?php
	}

	private static function schedule_name( $schedule ) {
		if ( '' === $schedule ) {
			return __( 'Once', 'cronengine' );
		}

		$schedules = wp_get_schedules();

		return isset( $schedules[ $schedule ]['display'] ) ? (string) $schedules[ $schedule ]['display'] : $schedule;
	}

	/** What the most common tasks do, in plain words. */
	private static function event_name( $hook ) {
		$names = array(
			'publish_future_post'                => __( 'Publish a scheduled post', 'cronengine' ),
			'wp_version_check'                   => __( 'Look for WordPress updates', 'cronengine' ),
			'wp_update_plugins'                  => __( 'Look for plugin updates', 'cronengine' ),
			'wp_update_themes'                   => __( 'Look for theme updates', 'cronengine' ),
			'wp_scheduled_delete'                => __( 'Empty the trash', 'cronengine' ),
			'wp_scheduled_auto_draft_delete'     => __( 'Delete old automatic drafts', 'cronengine' ),
			'delete_expired_transients'          => __( 'Clean up temporary data', 'cronengine' ),
			'wp_privacy_delete_old_export_files' => __( 'Delete old personal data exports', 'cronengine' ),
			'wp_site_health_scheduled_check'     => __( 'Site Health check', 'cronengine' ),
			'recovery_mode_clean_expired_keys'   => __( 'Clean up recovery mode keys', 'cronengine' ),
			'wp_https_detection'                 => __( 'Check whether HTTPS works', 'cronengine' ),
			'wp_delete_temp_updater_backups'     => __( 'Delete old update backups', 'cronengine' ),
			'do_pings'                           => __( 'Send pings for new posts', 'cronengine' ),
			'action_scheduler_run_queue'         => __( 'Background tasks of WooCommerce and other plugins', 'cronengine' ),
		);

		return isset( $names[ $hook ] ) ? $names[ $hook ] : '';
	}

	private static function title( $id ) {
		$title = wp_strip_all_tags( html_entity_decode( get_the_title( $id ), ENT_QUOTES, 'UTF-8' ) );

		return '' !== $title ? $title : __( '(no title)', 'cronengine' );
	}
}
