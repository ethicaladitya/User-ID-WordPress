<?php
/**
 * User Impersonation (Feature 3)
 *
 * @package User_ID
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class User_ID_Impersonation {

	/**
	 * Meta key for storing original admin ID.
	 */
	const SESSION_KEY = 'user_id_original_admin_id';

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_filter( 'user_row_actions', array( $this, 'add_impersonate_row_action' ), 10, 2 );
		add_action( 'user_id_debug_user_actions', array( $this, 'add_impersonate_button_inspector' ) );
		
		add_action( 'admin_init', array( $this, 'handle_impersonation_request' ) );
		add_action( 'init', array( $this, 'handle_return_request' ) );
		
		add_action( 'admin_bar_menu', array( $this, 'add_impersonation_notice_admin_bar' ), 999 );
		add_action( 'wp_footer', array( $this, 'impersonation_warning_banner' ) );
		add_action( 'admin_notices', array( $this, 'impersonation_warning_banner' ) );
	}

	/**
	 * Check if a user can be impersonated by current user.
	 *
	 * @param WP_User $target_user User to be impersonated.
	 * @return bool
	 */
	private function can_impersonate( $target_user ) {
		// Only manage_options can impersonate
		if ( ! current_user_can( 'manage_options' ) ) {
			return false;
		}

		// Prevent impersonating self
		if ( get_current_user_id() === $target_user->ID ) {
			return false;
		}

		// Prevent impersonating admins
		if ( in_array( 'administrator', $target_user->roles, true ) ) {
			return false;
		}

		// Prevent impersonating super admins on multisite
		if ( is_multisite() && is_super_admin( $target_user->ID ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Check if currently impersonating.
	 *
	 * @return int|false Original admin ID, or false if not impersonating.
	 */
	private function get_original_admin_id() {
		// Native WP sessions via user meta mapped array
		$manager = WP_Session_Tokens::get_instance( get_current_user_id() );
		$session = $manager->get( wp_get_session_token() );
		
		if ( isset( $session[ self::SESSION_KEY ] ) ) {
			return intval( $session[ self::SESSION_KEY ] );
		}
		
		return false;
	}

	/**
	 * Add row action in Users table.
	 */
	public function add_impersonate_row_action( $actions, $user_object ) {
		if ( $this->can_impersonate( $user_object ) && ! $this->get_original_admin_id() ) {
			$url = wp_nonce_url( admin_url( 'users.php?action=user_id_impersonate&user=' . $user_object->ID ), 'user_id_impersonate_' . $user_object->ID );
			$actions['impersonate'] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Login as User', 'user-id' ) . '</a>';
		}
		return $actions;
	}

	/**
	 * Add button to User Inspector page.
	 */
	public function add_impersonate_button_inspector( $user ) {
		if ( $this->can_impersonate( $user ) && ! $this->get_original_admin_id() ) {
			$url = wp_nonce_url( admin_url( 'tools.php?page=user-id-debug&user_id=' . $user->ID . '&action=user_id_impersonate' ), 'user_id_impersonate_' . $user->ID );
			echo '<a href="' . esc_url( $url ) . '" class="button button-primary">' . esc_html__( 'Login as User', 'user-id' ) . '</a>';
		}
	}

	/**
	 * Handle the impersonation request.
	 */
	public function handle_impersonation_request() {
		if ( ! isset( $_GET['action'] ) || 'user_id_impersonate' !== $_GET['action'] ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$target_user_id = isset( $_GET['user'] ) ? intval( $_GET['user'] ) : ( isset( $_GET['user_id'] ) ? intval( $_GET['user_id'] ) : 0 );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! $target_user_id || ! isset( $_GET['_wpnonce'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( ! wp_verify_nonce( sanitize_key( wp_unslash( $_GET['_wpnonce'] ) ), 'user_id_impersonate_' . $target_user_id ) ) {
			wp_die( esc_html__( 'Security check failed.', 'user-id' ) );
		}

		$target_user = get_userdata( $target_user_id );
		if ( ! $target_user || ! $this->can_impersonate( $target_user ) ) {
			wp_die( esc_html__( 'You cannot impersonate this user.', 'user-id' ) );
		}

		$admin_id = get_current_user_id();

		// Log event
		do_action( 'user_id_activity', $target_user_id, 'impersonation_start', sprintf( 'Admin %d started impersonating User %d', $admin_id, $target_user_id ) );

		// Switch user
		wp_clear_auth_cookie();
		wp_set_auth_cookie( $target_user_id, false );
		wp_set_current_user( $target_user_id );

		// Store original admin ID in the new user's session token
		$manager = WP_Session_Tokens::get_instance( $target_user_id );
		$token   = wp_get_session_token(); // will be empty because we just cleared it, actually we need to regenerate
		
		// Workaround to securely set session data onto the newly generated token immediately
		// The standard wp_set_auth_cookie doesn't easily expose the raw token to us directly.
		// Instead, we destroy any existing just to be safe, set cookie, then grab it.
		// BUT easier path: Just store a very short-lived transient or user meta on the admin mapped to the target user.
		// Actually, standard way is to update the current session array.
		
		// To properly attach session meta to auth cookie, we must hook set_auth_cookie or process it right after.
		// Since we just called wp_set_auth_cookie, the token is in $_COOKIE[LOGGED_IN_COOKIE]
		$cookie_elements = wp_parse_auth_cookie( '', 'logged_in' ); // parse from current $_COOKIE
		if ( $cookie_elements && ! empty( $cookie_elements['token'] ) ) {
			$session = $manager->get( $cookie_elements['token'] );
			$session[ self::SESSION_KEY ] = $admin_id;
			$manager->update( $cookie_elements['token'], $session );
		} else {
			// Fallback if token isn't immediately in cookie parse path during identical execution cycle:
			// Just use a specific user_meta flag on target user, though session is much safer.
			update_user_meta( $target_user_id, '_user_id_impersonated_by', $admin_id );
		}

		wp_safe_redirect( home_url() );
		exit;
	}

	/**
	 * Handle return to admin request.
	 */
	public function handle_return_request() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['user_id_action'] ) || 'return_to_admin' !== $_GET['user_id_action'] || ! isset( $_GET['_wpnonce'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( ! wp_verify_nonce( sanitize_key( wp_unslash( $_GET['_wpnonce'] ) ), 'user_id_return_admin' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'user-id' ) );
		}

		$admin_id = $this->get_original_admin_id();
		
		if ( ! $admin_id ) {
			// Fallback check
			$admin_id = get_user_meta( get_current_user_id(), '_user_id_impersonated_by', true );
		}

		if ( ! $admin_id ) {
			wp_die( esc_html__( 'No valid admin session found.', 'user-id' ) );
		}

		$target_user_id = get_current_user_id();

		// Cleanup fallback
		delete_user_meta( $target_user_id, '_user_id_impersonated_by' );

		// Switch back
		wp_clear_auth_cookie();
		wp_set_auth_cookie( $admin_id, false );
		wp_set_current_user( $admin_id );

		// Log event
		do_action( 'user_id_activity', $target_user_id, 'impersonation_end', sprintf( 'Admin %d stopped impersonating User %d', $admin_id, $target_user_id ) );

		wp_safe_redirect( admin_url( 'tools.php?page=user-id-debug&user_id=' . $target_user_id ) );
		exit;
	}

	/**
	 * Add Admin bar warning notice.
	 */
	public function add_impersonation_notice_admin_bar( $wp_admin_bar ) {
		$admin_id = $this->get_original_admin_id();
		if ( ! $admin_id ) {
			$admin_id = get_user_meta( get_current_user_id(), '_user_id_impersonated_by', true );
		}

		if ( ! $admin_id ) {
			return;
		}

		$current_user = wp_get_current_user();
		$return_url = wp_nonce_url( home_url( '?user_id_action=return_to_admin' ), 'user_id_return_admin' );

		$wp_admin_bar->add_node( array(
			'id'    => 'user-id-impersonation-warning',
			/* translators: %s: Username */
			'title' => sprintf( esc_html__( 'Impersonating %s', 'user-id' ), $current_user->user_login ),
			'meta'  => array( 'class' => 'user-id-warning-menu' ),
		) );

		$wp_admin_bar->add_node( array(
			'id'     => 'user-id-impersonation-return',
			'parent' => 'user-id-impersonation-warning',
			'title'  => esc_html__( 'Return to Admin Account', 'user-id' ),
			'href'   => $return_url,
		) );
	}

	/**
	 * Add floating warning banner.
	 */
	public function impersonation_warning_banner() {
		$admin_id = $this->get_original_admin_id();
		if ( ! $admin_id ) {
			$admin_id = get_user_meta( get_current_user_id(), '_user_id_impersonated_by', true );
		}

		if ( ! $admin_id ) {
			return;
		}

		$current_user = wp_get_current_user();
		$return_url = wp_nonce_url( home_url( '?user_id_action=return_to_admin' ), 'user_id_return_admin' );

		?>
		<style>
			#user-id-impersonation-banner {
				position: fixed;
				bottom: 0;
				left: 0;
				right: 0;
				background: #d63638;
				color: #fff;
				text-align: center;
				padding: 10px;
				z-index: 999999;
				font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Oxygen-Sans, Ubuntu, Cantarell, "Helvetica Neue", sans-serif;
			}
			#user-id-impersonation-banner p { margin: 0; font-size: 14px; font-weight: 600; }
			#user-id-impersonation-banner a { color: #fff; text-decoration: underline; margin-left:15px; }
			#wpadminbar .user-id-warning-menu { background: #d63638 !important; }
			#wpadminbar .user-id-warning-menu .ab-item { color: #fff !important; }
		</style>
		<div id="user-id-impersonation-banner">
			<p>
				<?php 
				/* translators: %s: Username */
				printf( esc_html__( 'You are currently impersonating USERNAME: %s', 'user-id' ), esc_html( $current_user->user_login ) ); 
				?>
				<a href="<?php echo esc_url( $return_url ); ?>"><?php esc_html_e( 'Return to Admin Account', 'user-id' ); ?></a>
			</p>
		</div>
		<?php
	}
}

new User_ID_Impersonation();
