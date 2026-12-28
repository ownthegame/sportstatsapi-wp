<?php
/**
 * What the connected account has: plan, views and what its key opens
 * (/api/widget/v1/site), asked by this server with the site's private token.
 * The token comes with Connect and never reaches the pages of the site.
 *
 * @package SportStatsAPI_Widgets
 */

defined( 'ABSPATH' ) || exit;

/**
 * Removes the private token and what was read with it.
 */
function sportstatsapi_forget_account() {
	delete_option( 'sportstatsapi_token' );
	delete_option( 'sportstatsapi_status' );
	delete_option( 'sportstatsapi_plan_ended' );
	delete_transient( 'sportstatsapi_status_failed' );
}

/**
 * Connect, last step: the one-time code and the secret behind its challenge
 * for the private token. Without one the site works as before, only without
 * the overview.
 *
 * @param string $code     One-time code from the way back.
 * @param string $verifier The secret made when Connect started.
 */
function sportstatsapi_redeem_code( $code, $verifier ) {
	sportstatsapi_forget_account();
	if ( '' === $code || '' === $verifier ) {
		return;
	}
	$res  = wp_remote_post(
		SPORTSTATSAPI_API . '/api/widget/v1/site/token',
		array(
			'timeout' => 8,
			'body'    => array(
				'code'     => $code,
				'verifier' => $verifier,
			),
		)
	);
	$body = is_wp_error( $res ) || 200 !== wp_remote_retrieve_response_code( $res ) ? null : json_decode( wp_remote_retrieve_body( $res ), true );
	if ( isset( $body['data']['token'] ) && is_string( $body['data']['token'] ) && preg_match( '/^ssw_site_[A-Za-z0-9_-]{20,60}$/', $body['data']['token'] ) ) {
		// In an array: wp-admin/options.php shows plain texts, not arrays.
		update_option( 'sportstatsapi_token', array( 'token' => $body['data']['token'] ), false );
	}
}

/**
 * The account's status as last read; read again when older than $max_age.
 * An answer that did not come keeps the last one; a page asks again after 5 minutes.
 *
 * @param int $max_age Seconds; -1: only what is stored.
 * @return array|null Null: not connected with a token, or never read.
 */
function sportstatsapi_status( $max_age = -1 ) {
	$token = get_option( 'sportstatsapi_token' );
	if ( empty( $token['token'] ) ) {
		return null;
	}
	$saved = get_option( 'sportstatsapi_status' );
	$saved = is_array( $saved ) && isset( $saved['at'], $saved['data'] ) && is_array( $saved['data'] ) ? $saved : null;
	if ( $max_age < 0 || ( $saved && time() - $saved['at'] < $max_age ) || ( $max_age > 0 && get_transient( 'sportstatsapi_status_failed' ) ) ) {
		return $saved ? $saved['data'] : null;
	}
	$res  = wp_remote_get(
		SPORTSTATSAPI_API . '/api/widget/v1/site',
		array(
			'timeout' => 8,
			'headers' => array( 'Authorization' => 'Bearer ' . $token['token'] ),
		)
	);
	$code = is_wp_error( $res ) ? 0 : wp_remote_retrieve_response_code( $res );
	if ( 401 === $code ) { // Disconnected on the account page, or connected again elsewhere.
		sportstatsapi_forget_account();
		return null;
	}
	$body = 200 === $code ? json_decode( wp_remote_retrieve_body( $res ), true ) : null;
	if ( ! isset( $body['data']['views'], $body['data']['sports'] ) || ! is_array( $body['data']['views'] ) || ! is_array( $body['data']['sports'] ) ) {
		set_transient( 'sportstatsapi_status_failed', 1, 5 * MINUTE_IN_SECONDS );
		return $saved ? $saved['data'] : null;
	}
	if ( ! empty( $body['data']['plans'] ) ) {
		delete_option( 'sportstatsapi_plan_ended' );
	} elseif ( ! empty( $saved['data']['plans'] ) ) { // There was one at the last answer: say it (sportstatsapi_key_notices).
		update_option( 'sportstatsapi_plan_ended', time(), false );
	}
	update_option(
		'sportstatsapi_status',
		array(
			'at'   => time(),
			'data' => $body['data'],
		),
		false
	);
	return $body['data'];
}

/**
 * Daily, with the key check: reads the status, and takes the account's new key
 * when the saved one was replaced there.
 */
function sportstatsapi_daily_status() {
	$status   = sportstatsapi_status( 0 );
	$settings = sportstatsapi_settings();
	$key      = isset( $status['key'] ) ? sportstatsapi_clean( 'key', $status['key'] ) : '';
	if ( '' !== $key && $key !== $settings['key'] && 'UNKNOWN_KEY' === sportstatsapi_key_error( $settings['key'] ) ) {
		$settings['key'] = $key;
		update_option( 'sportstatsapi_settings', $settings );
	}
}
add_action( 'sportstatsapi_check_key', 'sportstatsapi_daily_status', 20 );

/**
 * How far the month's views are used: '' (below 80 %, or no limit), 'near',
 * 'over' (the included ones are used) or 'stopped'.
 *
 * @param array $views The status's views.
 * @return string
 */
function sportstatsapi_views_level( $views ) {
	if ( empty( $views['limited'] ) || empty( $views['included'] ) || empty( $views['max'] ) ) {
		return '';
	}
	$used = isset( $views['used'] ) ? (int) $views['used'] : 0;
	if ( $used >= (int) $views['max'] ) {
		return 'stopped';
	}
	if ( $used >= (int) $views['included'] ) {
		return 'over';
	}
	return $used >= 0.8 * (int) $views['included'] ? 'near' : '';
}

/**
 * The notice for that level, '' for none.
 *
 * @param array $views The status's views.
 * @return string
 */
function sportstatsapi_views_text( $views ) {
	$level = sportstatsapi_views_level( $views );
	if ( '' === $level ) {
		return '';
	}
	$max   = number_format_i18n( (int) $views['max'] );
	$reset = sportstatsapi_date( isset( $views['resets'] ) ? $views['resets'] : '' );
	if ( 'stopped' === $level ) {
		/* translators: %s: date */
		return sprintf( __( 'SportStatsAPI: this month’s widget views are used. Widgets show no new data until %s.', 'sportstatsapi-live-scores' ), $reset );
	}
	if ( 'over' === $level ) {
		/* translators: 1: number of views, 2: date */
		return sprintf( __( 'SportStatsAPI: the included widget views of this month are used. Widgets keep working up to %1$s views, then they show no new data until %2$s.', 'sportstatsapi-live-scores' ), $max, $reset );
	}
	/* translators: 1: number of views, 2: number of views */
	return sprintf( __( 'SportStatsAPI: more than 80%% of this month’s %1$s widget views are used. Widgets keep working up to %2$s views.', 'sportstatsapi-live-scores' ), number_format_i18n( (int) $views['included'] ), $max );
}

/**
 * A day of the API (2027-03-01) in the site's date format.
 *
 * @param string $day Day.
 * @return string
 */
function sportstatsapi_date( $day ) {
	$time = strtotime( (string) $day . ' 12:00:00 UTC' );
	return $time ? wp_date( get_option( 'date_format' ), $time, new DateTimeZone( 'UTC' ) ) : (string) $day;
}

/**
 * "Your plan and views" on the settings page.
 */
function sportstatsapi_overview() {
	$status = sportstatsapi_status( 5 * MINUTE_IN_SECONDS );
	echo '<h2>' . esc_html__( 'Your plan and views', 'sportstatsapi-live-scores' ) . '</h2>';
	if ( ! $status ) {
		$text = '' === sportstatsapi_settings()['key']
			? __( 'Connect this site to see your plan and your widget views here.', 'sportstatsapi-live-scores' )
			: __( 'Connect again to see your plan and your widget views here. Your widgets work without it.', 'sportstatsapi-live-scores' );
		echo '<p class="description">' . esc_html( $text ) . '</p>';
		return;
	}
	$views   = wp_parse_args(
		$status['views'],
		array(
			'used'     => 0,
			'limited'  => true,
			'included' => 0,
			'resets'   => '',
		)
	);
	$plans   = array();
	$upgrade = isset( $status['upgrade_url'] ) ? $status['upgrade_url'] : SPORTSTATSAPI_SITE . '/pricing/';
	foreach ( isset( $status['plans'] ) && is_array( $status['plans'] ) ? $status['plans'] : array() as $plan ) {
		$text = isset( $plan['name'] ) ? (string) $plan['name'] : '';
		if ( ! empty( $plan['sports'] ) && is_array( $plan['sports'] ) ) {
			$text .= ' (' . implode( ', ', $plan['sports'] ) . ')';
		}
		if ( ! empty( $plan['until'] ) ) {
			/* translators: %s: date */
			$text .= ', ' . sprintf( __( 'paid until %s', 'sportstatsapi-live-scores' ), sportstatsapi_date( $plan['until'] ) );
		}
		$plans[] = $text;
	}
	$used = number_format_i18n( (int) $views['used'] );
	?>
	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><?php esc_html_e( 'Plan', 'sportstatsapi-live-scores' ); ?></th>
			<td><?php echo esc_html( $plans ? implode( '; ', $plans ) : __( 'Free widgets', 'sportstatsapi-live-scores' ) ); ?>
			&nbsp; <a href="https://account.sportstatsapi.com/account/widgets" target="_blank" rel="noopener"><?php esc_html_e( 'Your account', 'sportstatsapi-live-scores' ); ?></a></td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Widget views this month', 'sportstatsapi-live-scores' ); ?></th>
			<td>
				<?php if ( $views['limited'] && $views['included'] ) : ?>
					<strong><?php echo esc_html( $used ); ?></strong>
					<?php
					/* translators: %s: number of views */
					echo esc_html( sprintf( __( 'of %s', 'sportstatsapi-live-scores' ), number_format_i18n( (int) $views['included'] ) ) );
					?>
					<br><progress max="<?php echo esc_attr( (int) $views['included'] ); ?>" value="<?php echo esc_attr( min( (int) $views['used'], (int) $views['included'] ) ); ?>" style="width:25em;max-width:100%"></progress>
					<p class="description">
						<?php
						/* translators: 1: number of views, 2: date */
						echo esc_html( '' === $views['resets'] ? '' : sprintf( __( '%1$s left. The count starts again on %2$s.', 'sportstatsapi-live-scores' ), number_format_i18n( max( 0, (int) $views['included'] - (int) $views['used'] ) ), sportstatsapi_date( $views['resets'] ) ) );
						?>
						<?php if ( ! empty( $views['contact'] ) ) : ?>
							<a href="mailto:support@sportstatsapi.com"><?php esc_html_e( 'Need more? Contact us', 'sportstatsapi-live-scores' ); ?></a>
						<?php else : ?>
							<a href="<?php echo esc_url( $upgrade ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Plans with more views', 'sportstatsapi-live-scores' ); ?></a>
						<?php endif; ?>
					</p>
				<?php else : ?>
					<strong><?php echo esc_html( $used ); ?></strong> <?php echo esc_html( $views['limited'] ? '' : __( '(no limit)', 'sportstatsapi-live-scores' ) ); ?>
				<?php endif; ?>
				<p class="description"><?php esc_html_e( 'All websites of your account together. Pages from a cache count too: the widget loads in the visitor’s browser.', 'sportstatsapi-live-scores' ); ?></p>
			</td>
		</tr>
	</table>
	<div style="max-width:60em;overflow-x:auto"><table class="widefat striped">
		<thead><tr>
			<th scope="col"><?php esc_html_e( 'Sport', 'sportstatsapi-live-scores' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Competitions', 'sportstatsapi-live-scores' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Widgets', 'sportstatsapi-live-scores' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Live data', 'sportstatsapi-live-scores' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Credit link', 'sportstatsapi-live-scores' ); ?></th>
			<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Upgrade', 'sportstatsapi-live-scores' ); ?></span></th>
		</tr></thead>
		<tbody>
		<?php
		$labels = sportstatsapi_widgets();
		foreach ( $status['sports'] as $sport ) {
			$sport = wp_parse_args(
				$sport,
				array(
					'name'          => '',
					'open'          => 0,
					'all'           => 0,
					'widgets'       => array(),
					'credit'        => false,
					'delay_minutes' => 0,
				)
			);
			$names = array();
			foreach ( (array) $sport['widgets'] as $slug ) {
				if ( isset( $labels[ $slug ] ) ) {
					$names[] = $labels[ $slug ]['title'];
				}
			}
			$delay = (int) $sport['delay_minutes'];
			$full  = (int) $sport['open'] >= (int) $sport['all'] && ! $sport['credit'] && 0 === $delay;
			echo '<tr><th scope="row">' . esc_html( $sport['name'] ) . '</th><td>';
			/* translators: 1: number, 2: number of all competitions */
			echo esc_html( sprintf( __( '%1$s of %2$s', 'sportstatsapi-live-scores' ), number_format_i18n( (int) $sport['open'] ), number_format_i18n( (int) $sport['all'] ) ) );
			echo '</td><td>' . esc_html( $names ? implode( ', ', $names ) : '–' ) . '</td><td>';
			if ( ! $names ) {
				echo '–';
			} elseif ( $delay ) {
				/* translators: %d: minutes */
				echo esc_html( sprintf( __( 'up to %d minutes late; real-time in the free competitions', 'sportstatsapi-live-scores' ), $delay ) );
			} else {
				esc_html_e( 'real-time', 'sportstatsapi-live-scores' );
			}
			echo '</td><td>' . esc_html( ! $names ? '–' : ( $sport['credit'] ? __( 'shown', 'sportstatsapi-live-scores' ) : __( 'not shown', 'sportstatsapi-live-scores' ) ) ) . '</td><td>';
			if ( ! $full ) {
				echo '<a href="' . esc_url( $upgrade ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open more', 'sportstatsapi-live-scores' ) . '</a>';
			}
			echo '</td></tr>';
		}
		?>
		</tbody>
	</table></div>
	<?php
}
