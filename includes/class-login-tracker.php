<?php
/**
 * Login Tracker (Feature 4)
 *
 * @package User_ID
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class User_ID_Login_Tracker {

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'wp_login', array( $this, 'record_login' ), 10, 2 );
		// Hooked to load before Activity logger
		add_action( 'user_id_debug_user_panes', array( $this, 'render_login_history_pane' ), 15 );

		// Daily DB Cleanup Routine
		add_action( 'user_id_daily_cleanup', array( $this, 'cleanup_old_logins' ) );
	}

	/**
	 * Record a successful login.
	 *
	 * @param string  $user_login The username used.
	 * @param WP_User $user       The WP_User object.
	 */
	public function record_login( $user_login, $user ) {
		global $wpdb;

		$table_name_login = $wpdb->prefix . 'user_id_login_history';

		// Skip if table isn't there
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table_name_login ) ) !== $table_name_login ) {
			return;
		}

		$ip_address = $this->get_client_ip();
		$user_agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert(
			$table_name_login,
			array(
				'user_id'    => $user->ID,
				'ip_address' => $ip_address,
				'user_agent' => $user_agent,
			),
			array( '%d', '%s', '%s' )
		);
	}

	/**
	 * Deletes login history records older than 30 days.
	 */
	public function cleanup_old_logins() {
		global $wpdb;

		$table_name_login = $wpdb->prefix . 'user_id_login_history';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table_name_login ) ) === $table_name_login ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$wpdb->query( "DELETE FROM " . $table_name_login . " WHERE login_time < DATE_SUB(NOW(), INTERVAL 30 DAY)" );
		}
	}

	/**
	 * Retrieve most reliable client IP address.
	 *
	 * @return string IP Address.
	 */
	private function get_client_ip() {
		$ip = 'Unknown';
		$server_headers = array( 'REMOTE_ADDR' );

		/**
		 * Filters whether to read the visitor IP from proxy headers (X-Forwarded-For and similar).
		 *
		 * Off by default: any visitor can send these headers, so they are only trustworthy when the site sits
		 * behind a proxy or CDN that sets them. Return true on such a site.
		 *
		 * @param bool $trust Default false.
		 */
		if ( apply_filters( 'user_id_trust_proxy_headers', false ) ) {
			$server_headers = array(
				'HTTP_CLIENT_IP',
				'HTTP_X_FORWARDED_FOR',
				'HTTP_X_FORWARDED',
				'HTTP_X_CLUSTER_CLIENT_IP',
				'HTTP_FORWARDED_FOR',
				'HTTP_FORWARDED',
				'REMOTE_ADDR',
			);
		}
		foreach ( $server_headers as $header ) {
			if ( ! empty( $_SERVER[ $header ] ) ) {
				$ip_list = explode( ',', sanitize_text_field( wp_unslash( $_SERVER[ $header ] ) ) );
				$ip = trim( $ip_list[0] );
				// Basic fallback sanitization
				if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
					break;
				} else {
					$ip = 'Unknown';
				}
			}
		}
		return sanitize_text_field( $ip );
	}

	/**
	 * Render login history pane for user.
	 *
	 * @param int $user_id The user ID.
	 */
	public function render_login_history_pane( $user_id ) {
		global $wpdb;
		$table_name_login = $wpdb->prefix . 'user_id_login_history';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table_name_login ) ) !== $table_name_login ) {
			return;
		}

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$logins = $wpdb->get_results( $wpdb->prepare( "
			SELECT * FROM " . $table_name_login . " 
			WHERE user_id = %d 
			ORDER BY login_time DESC 
			LIMIT 10
		", $user_id ) );
		// phpcs:enable

		?>
		<div class="user-id-card">
			<h3 class="user-id-card-header"><?php esc_html_e( 'Recent Logins (Last 10)', 'user-id' ); ?></h3>
			<div class="user-id-card-body">
				<?php if ( empty( $logins ) ) : ?>
					<p><?php esc_html_e( 'No login history recorded.', 'user-id' ); ?></p>
				<?php else : ?>
					<table class="wp-list-table widefat striped" style="table-layout: fixed;">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Date/Time', 'user-id' ); ?></th>
								<th><?php esc_html_e( 'IP Address', 'user-id' ); ?></th>
								<th><?php esc_html_e( 'User Agent', 'user-id' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $logins as $login ) : ?>
								<tr>
									<td><?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( get_date_from_gmt( $login->login_time ) ) ) ); ?></td>
									<td><?php echo esc_html( $login->ip_address ); ?></td>
									<td style="word-break: break-all; font-size: 11px;"><?php echo esc_html( $login->user_agent ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}
}

new User_ID_Login_Tracker();
