<?php
/**
 * A Site Health check (Tools, Site Health): whether scheduled posts and tasks
 * run on time here. It says what is wrong, never that a service is missing.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CronEngine_Site_Health {

	public static function boot() {
		add_filter( 'site_status_tests', array( __CLASS__, 'register' ) );
	}

	public static function register( $tests ) {
		$tests['direct']['cronengine'] = array(
			'label' => __( 'Scheduled posts and tasks', 'cronengine' ),
			'test'  => array( __CLASS__, 'test' ),
		);

		return $tests;
	}

	public static function test() {
		// Without a request: WordPress has its own test for that on this screen.
		$verdict = CronEngine_Health::verdict();
		$missed  = count( CronEngine_Posts::missed() );
		$good    = 'good' === $verdict['level'] && 0 === $missed;

		$text = '';
		if ( $missed > 0 ) {
			$text .= '<p>' . esc_html(
				sprintf(
					/* translators: %s: number of posts */
					_n( '%s scheduled post missed its time and is still not published.', '%s scheduled posts missed their time and are still not published.', $missed, 'cronengine' ),
					number_format_i18n( $missed )
				)
			) . '</p>';
		}
		$text .= '<p>' . esc_html( trim( $verdict['text'] . ' ' . $verdict['fix'] ) ) . '</p>';

		return array(
			'test'        => 'cronengine',
			'badge'       => array(
				'label' => __( 'Performance', 'cronengine' ),
				'color' => $good ? 'blue' : 'orange',
			),
			'status'      => $good ? 'good' : 'recommended',
			'label'       => $missed > 0 ? __( 'Scheduled posts missed their time', 'cronengine' ) : $verdict['title'],
			'description' => $text,
			'actions'     => $good ? '' : sprintf(
				'<p><a href="%s">%s</a></p>',
				esc_url( add_query_arg( 'page', 'cronengine', admin_url( 'tools.php' ) ) ),
				esc_html__( 'See the details', 'cronengine' )
			),
		);
	}
}
