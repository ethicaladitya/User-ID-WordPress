<?php
/**
 * User Debug and Advanced Search (Feature 1 & 2)
 *
 * @package User_ID
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class User_ID_User_Debug {

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_debug_page' ) );
	}

	/**
	 * Register Tools -> User Debug page.
	 */
	public function register_debug_page() {
		add_management_page(
			esc_html__( 'User Debug', 'user-id' ),
			esc_html__( 'User Debug', 'user-id' ),
			'manage_options',
			'user-id-debug',
			array( $this, 'render_page' )
		);
	}

	/**
	 * Render the User Debug page.
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$search_query = isset( $_GET['user_search_query'] ) ? sanitize_text_field( wp_unslash( $_GET['user_search_query'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$target_user_id = isset( $_GET['user_id'] ) ? intval( wp_unslash( $_GET['user_id'] ) ) : 0;
		$user_list = false;

		// Perform deep search if query provided and no distinct target yet OR target provided
		if ( ! empty( $search_query ) && ! $target_user_id ) {
			$user_list = $this->perform_deep_search( $search_query );
			
			// If only 1 user found, auto select them
			if ( count( $user_list ) === 1 ) {
				$target_user_id = $user_list[0]->ID;
				$user_list = false; // clear list mode since we mapped to a single user
			}
		}

		echo '<div class="wrap user-id-debug-wrap">';
		echo '<h1>' . esc_html__( 'User Debug & Support', 'user-id' ) . '</h1>';

		$this->render_search_form( $search_query );

		// Show List if multiple users found, otherwise show specific user
		if ( $user_list !== false ) {
			$this->render_search_results( $user_list );
		} elseif ( $target_user_id ) {
			$user = get_userdata( $target_user_id );
			if ( $user ) {
				$this->render_user_inspector( $user );
			} else {
				echo '<div class="notice notice-error"><p>' . esc_html__( 'User not found.', 'user-id' ) . '</p></div>';
			}
		} else {
			echo '<p>' . esc_html__( 'Enter a user ID, email, username, or search term to discover users.', 'user-id' ) . '</p>';
		}
		
		echo '</div>';
	}

	/**
	 * Perform deep search across ID, email, username, and user meta.
	 *
	 * @param string $query Query string.
	 * @return WP_User[]
	 */
	private function perform_deep_search( $query ) {
		// If query is an ID
		if ( is_numeric( $query ) ) {
			$user = get_userdata( intval( $query ) );
			if ( $user ) {
				return array( $user );
			}
		}

		// WP_User_Query using search
		$args = array(
			'search'         => '*' . $query . '*',
			'search_columns' => array(
				'user_login',
				'user_email',
				'user_nicename',
			),
			'number'         => 50,
		);
		
		$user_query = new WP_User_Query( $args );
		$results = $user_query->get_results();

		// If nothing found in standard fields, deep dive into meta
		if ( empty( $results ) ) {
			global $wpdb;
			// Warning: potentially heavy query, limited to 50
			$like = '%' . $wpdb->esc_like( $query ) . '%';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$sql = $wpdb->prepare( "
				SELECT DISTINCT user_id 
				FROM " . $wpdb->usermeta . " 
				WHERE meta_value LIKE %s 
				LIMIT 50
			", $like );
			
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$meta_user_ids = $wpdb->get_col( $sql );
			
			if ( ! empty( $meta_user_ids ) ) {
				$meta_args = array(
					'include' => $meta_user_ids,
					'number'  => 50,
				);
				$meta_query = new WP_User_Query( $meta_args );
				$results = $meta_query->get_results();
			}
		}

		return $results;
	}

	/**
	 * Render search form UI.
	 */
	private function render_search_form( $current_query ) {
		?>
		<div class="user-id-search-box">
			<h2><?php esc_html_e( 'Deep User Search', 'user-id' ); ?></h2>
			<form method="get" id="user-id-deep-search-form">
				<input type="hidden" name="page" value="user-id-debug">
				<div class="user-id-search-input-group">
					<input type="text" name="user_search_query" id="user_search_query" class="regular-text" placeholder="<?php esc_attr_e( 'Search by ID, email, username, or meta values', 'user-id' ); ?>" value="<?php echo esc_attr( $current_query ); ?>">
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Search', 'user-id' ); ?></button>
					<?php 
					// phpcs:ignore WordPress.Security.NonceVerification.Recommended
					if ( ! empty( $current_query ) || isset( $_GET['user_id'] ) ) : 
					?>
						<a href="<?php echo esc_url( admin_url('tools.php?page=user-id-debug') ); ?>" class="button button-secondary"><?php esc_html_e( 'Clear', 'user-id' ); ?></a>
					<?php endif; ?>
				</div>
			</form>
		</div>
		<?php
	}

	/**
	 * Render user list from search results.
	 *
	 * @param WP_User[] $users Array of user objects.
	 */
	private function render_search_results( $users ) {
		if ( empty( $users ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'No users found matching that query.', 'user-id' ) . '</p></div>';
			return;
		}

		echo '<h2>' . esc_html__( 'Search Results', 'user-id' ) . '</h2>';
		echo '<table class="wp-list-table widefat fixed striped table-view-list users">';
		echo '<thead><tr>';
		echo '<th>' . esc_html__( 'ID', 'user-id' ) . '</th>';
		echo '<th>' . esc_html__( 'Username', 'user-id' ) . '</th>';
		echo '<th>' . esc_html__( 'Email', 'user-id' ) . '</th>';
		echo '<th>' . esc_html__( 'Roles', 'user-id' ) . '</th>';
		echo '<th>' . esc_html__( 'Actions', 'user-id' ) . '</th>';
		echo '</tr></thead>';
		echo '<tbody>';
		foreach ( $users as $u ) {
			$inspect_url = admin_url( 'tools.php?page=user-id-debug&user_id=' . $u->ID );
			$roles = ! empty( $u->roles ) ? implode( ', ', $u->roles ) : '-';
			echo '<tr>';
			echo '<td>' . esc_html( $u->ID ) . '</td>';
			echo '<td>' . esc_html( $u->user_login ) . '</td>';
			echo '<td>' . esc_html( $u->user_email ) . '</td>';
			echo '<td>' . esc_html( $roles ) . '</td>';
			echo '<td><a href="' . esc_url( $inspect_url ) . '" class="button button-small">' . esc_html__( 'Inspect User', 'user-id' ) . '</a></td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Render specific user inspector.
	 *
	 * @param WP_User $user Target user object.
	 */
	private function render_user_inspector( $user ) {
		$roles = ! empty( $user->roles ) ? implode( ', ', $user->roles ) : 'None';
		$edit_link = get_edit_user_link( $user->ID );
		?>
		<div class="user-id-card">
			<h3 class="user-id-card-header"><?php esc_html_e( 'Basic Info', 'user-id' ); ?></h3>
			<div class="user-id-card-body">
				<table class="form-table" role="presentation">
					<tbody>
						<tr>
							<th scope="row"><?php esc_html_e( 'User ID', 'user-id' ); ?></th>
							<td>
								<span class="user-id-value"><?php echo esc_html( $user->ID ); ?></span>
								<button type="button" class="button button-small user-id-copy-btn" data-clipboard-text="<?php echo esc_attr( $user->ID ); ?>" title="<?php esc_attr_e( 'Copy ID', 'user-id' ); ?>"><span class="dashicons dashicons-clipboard"></span></button>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Username', 'user-id' ); ?></th>
							<td><?php echo esc_html( $user->user_login ); ?></td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Email', 'user-id' ); ?></th>
							<td><?php echo esc_html( $user->user_email ); ?></td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Role(s)', 'user-id' ); ?></th>
							<td><?php echo esc_html( $roles ); ?></td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Registration Date', 'user-id' ); ?></th>
							<td><?php echo esc_html( $user->user_registered ); ?></td>
						</tr>
					</tbody>
				</table>

				<p>
					<a href="<?php echo esc_url( $edit_link ); ?>" class="button button-secondary"><?php esc_html_e( 'Edit Profile', 'user-id' ); ?></a>
					
					<?php
					// Provide hook for Impersonation button integration
					do_action( 'user_id_debug_user_actions', $user );
					?>
				</p>
			</div>
		</div>

		<div class="user-id-card">
			<h3 class="user-id-card-header"><?php esc_html_e( 'Capabilities', 'user-id' ); ?></h3>
			<div class="user-id-card-body">
				<p>
				<?php 
				$caps = ! empty( $user->allcaps ) ? array_keys( array_filter( $user->allcaps ) ) : array();
				if ( empty( $caps ) ) {
					esc_html_e( 'No specific capabilities.', 'user-id' );
				} else {
					$caps_list = array_map(function($cap) { return '<code>' . esc_html($cap) . '</code>'; }, $caps);
					echo wp_kses_post( implode( ', ', $caps_list ) );
				}
				?>
				</p>
			</div>
		</div>

		<div class="user-id-card">
			<h3 class="user-id-card-header"><?php esc_html_e( 'User Meta Inspector', 'user-id' ); ?></h3>
			<div class="user-id-card-body">
				<?php $this->render_meta_table( $user->ID ); ?>
			</div>
		</div>

		<?php
		// Hook for Login Tracker and Activity Logger UI components
		do_action( 'user_id_debug_user_panes', $user->ID );
	}

	/**
	 * Render safe meta table block.
	 */
	private function render_meta_table( $user_id ) {
		$all_meta = get_user_meta( $user_id );
		
		/**
		 * Filter user_meta keys to be retrieved.
		 * By default empty allows all.
		 * 
		 * @param array $meta_keys Array of valid meta keys.
		 */
		$allowed_keys = apply_filters( 'user_id_meta_keys', array() );

		if ( empty( $all_meta ) ) {
			echo '<p>' . esc_html__( 'No meta found.', 'user-id' ) . '</p>';
			return;
		}

		echo '<table class="wp-list-table widefat striped user-id-meta-table" style="table-layout: fixed;">';
		echo '<thead><tr><th>' . esc_html__( 'Meta Key', 'user-id' ) . '</th><th>' . esc_html__( 'Meta Value / Data', 'user-id' ) . '</th></tr></thead>';
		echo '<tbody>';

		ksort( $all_meta );

		foreach ( $all_meta as $key => $values ) {
			if ( ! empty( $allowed_keys ) && ! in_array( $key, $allowed_keys, true ) ) {
				continue;
			}
			
			$value = maybe_unserialize( $values[0] );
			
			// Attempt to decode JSON strings
			if ( is_string( $value ) && isset( $value[0] ) && in_array( $value[0], array( '{', '[' ), true ) ) {
				$json = json_decode( $value, true );
				if ( json_last_error() === JSON_ERROR_NONE ) {
					$value = $json;
				}
			}

			if ( is_array( $value ) || is_object( $value ) ) {
				$display_value = '<pre>' . esc_html( wp_json_encode( $value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) . '</pre>';
			} elseif ( is_bool( $value ) || $value === 'true' || $value === 'false' ) {
				$is_true = is_bool( $value ) ? $value : ( $value === 'true' );
				$badge_color = $is_true ? '#00a32a' : '#d63638';
				$display_value = '<span style="background:' . $badge_color . ';color:#fff;padding:2px 6px;border-radius:3px;font-size:11px;font-weight:600;">' . ( $is_true ? 'true' : 'false' ) . '</span>';
			} elseif ( $value === '' ) {
				$display_value = '<em style="color:#8c8f94;">(' . esc_html__( 'empty', 'user-id' ) . ')</em>';
			} else {
				$display_value = esc_html( $value );
			}

			echo '<tr>';
			echo '<td class="meta-key">' . esc_html( $key ) . '</td>';
			echo '<td class="meta-value">' . wp_kses_post( $display_value ) . '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
	}
}

new User_ID_User_Debug();
