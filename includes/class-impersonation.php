<?php
/**
 * User Impersonation (Feature 3)
 *
 * "Login as User" for support: an administrator switches into another user's account and back.
 *
 * Rules (2.0.2):
 * - On multisite only super admins can switch, because a site's own administrators can't manage network users.
 * - The impersonator must be able to edit the target user (core `edit_user`), and the target may not hold any
 *   capability the impersonator lacks, so switching never grants more than the impersonator already has.
 * - Administrators, super admins and yourself are never targets.
 * - The original admin's ID is stored only in the new login session (server side), never in user meta.
 *
 * @package User_ID
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class User_ID_Impersonation {

	/**
	 * Session key for storing the original admin ID.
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
	 * Check if a user can be impersonated by the current user.
	 *
	 * @param WP_User $target_user User to be impersonated.
	 * @return bool
	 */
	public function can_impersonate( $target_user ) {
		if ( ! $target_user instanceof WP_User || ! $target_user->exists() ) {
			return false;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return false;
		}

		// On multisite, a site administrator must not be able to step into accounts that may hold roles on other
		// sites of the network: only super admins may switch.
		if ( is_multisite() && ! is_super_admin() ) {
			return false;
		}

		// Never yourself, an administrator or a super admin.
		if ( get_current_user_id() === (int) $target_user->ID ) {
			return false;
		}
		if ( in_array( 'administrator', (array) $target_user->roles, true ) ) {
			return false;
		}
		if ( is_multisite() && is_super_admin( $target_user->ID ) ) {
			return false;
		}

		// Core's own rule for editing this user.
		if ( ! current_user_can( 'edit_user', $target_user->ID ) ) {
			return false;
		}

		// The target may not hold any capability the impersonator lacks (custom roles with high capabilities).
		// Compared on the stored capabilities, because core maps some (manage_links) to "no" for everyone.
		// Super admins can do everything already, so they skip this.
		if ( ! ( is_multisite() && is_super_admin() ) ) {
			$own      = array_filter( (array) wp_get_current_user()->allcaps );
			$wp_roles = wp_roles();
			foreach ( array_keys( array_filter( (array) $target_user->allcaps ) ) as $cap ) {
				if ( $wp_roles->is_role( $cap ) ) {
					continue; // Role names appear in allcaps; they are not capabilities.
				}
				if ( empty( $own[ $cap ] ) ) {
					return false;
				}
			}
		}

		/**
		 * Filters whether the current user may impersonate the target user.
		 *
		 * Can only narrow the checks above: it runs after them.
		 *
		 * @param bool    $allowed     True when every built-in check passed.
		 * @param WP_User $target_user The user to impersonate.
		 */
		return (bool) apply_filters( 'user_id_can_impersonate', true, $target_user );
	}

	/**
	 * Original admin ID if the current login session is an impersonation.
	 *
	 * @return int Original admin ID, or 0 if not impersonating.
	 */
	public function get_original_admin_id() {
		if ( ! is_user_logged_in() ) {
			return 0;
		}

		$token = wp_get_session_token();
		if ( '' === $token ) {
			return 0;
		}

		$session = WP_Session_Tokens::get_instance( get_current_user_id() )->get( $token );

		if ( is_array( $session ) && ! empty( $session[ self::SESSION_KEY ] ) ) {
			return (int) $session[ self::SESSION_KEY ];
		}

		return 0;
	}

	/**
	 * Add row action in Users table.
	 *
	 * @param array   $actions     Row actions.
	 * @param WP_User $user_object User of the row.
	 * @return array
	 */
	public function add_impersonate_row_action( $actions, $user_object ) {
		if ( ! $this->get_original_admin_id() && $this->can_impersonate( $user_object ) ) {
			$url = wp_nonce_url( admin_url( 'users.php?action=user_id_impersonate&user=' . $user_object->ID ), 'user_id_impersonate_' . $user_object->ID );
			$actions['impersonate'] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Login as User', 'user-id' ) . '</a>';
		}
		return $actions;
	}

	/**
	 * Add button to User Inspector page.
	 *
	 * @param WP_User $user Inspected user.
	 */
	public function add_impersonate_button_inspector( $user ) {
		if ( ! $this->get_original_admin_id() && $this->can_impersonate( $user ) ) {
			$url = wp_nonce_url( admin_url( 'tools.php?page=user-id-debug&user_id=' . $user->ID . '&action=user_id_impersonate' ), 'user_id_impersonate_' . $user->ID );
			echo '<a href="' . esc_url( $url ) . '" class="button button-primary">' . esc_html__( 'Login as User', 'user-id' ) . '</a>';
		}
	}

	/**
	 * Start a new login session for a user and set its cookies.
	 *
	 * @param int   $user_id User to log in.
	 * @param array $extra   Extra data stored in the session.
	 */
	private function log_in_as( $user_id, $extra = array() ) {
		// Same lifetime core gives a login without "Remember me" (core's own filter, applied as core does).
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		$expiration = time() + (int) apply_filters( 'auth_cookie_expiration', 2 * DAY_IN_SECONDS, $user_id, false );

		$manager = WP_Session_Tokens::get_instance( $user_id );
		$token   = $manager->create( $expiration );

		if ( $extra ) {
			$session = $manager->get( $token );
			if ( is_array( $session ) ) {
				$manager->update( $token, array_merge( $session, $extra ) );
			}
		}

		wp_clear_auth_cookie();
		wp_set_auth_cookie( $user_id, false, '', $token );
		wp_set_current_user( $user_id );
	}

	/**
	 * Handle the impersonation request.
	 */
	public function handle_impersonation_request() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['action'] ) || 'user_id_impersonate' !== $_GET['action'] ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$target_user_id = isset( $_GET['user'] ) ? absint( $_GET['user'] ) : ( isset( $_GET['user_id'] ) ? absint( $_GET['user_id'] ) : 0 );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! $target_user_id || ! isset( $_GET['_wpnonce'] ) ) {
			return;
		}

		if ( ! wp_verify_nonce( sanitize_key( wp_unslash( $_GET['_wpnonce'] ) ), 'user_id_impersonate_' . $target_user_id ) ) {
			wp_die( esc_html__( 'Security check failed.', 'user-id' ), 403 );
		}

		if ( $this->get_original_admin_id() ) {
			wp_die( esc_html__( 'Return to your own account before logging in as another user.', 'user-id' ), 403 );
		}

		$target_user = get_userdata( $target_user_id );
		if ( ! $target_user || ! $this->can_impersonate( $target_user ) ) {
			wp_die( esc_html__( 'You cannot impersonate this user.', 'user-id' ), 403 );
		}

		$admin_id = get_current_user_id();

		do_action( 'user_id_activity', $target_user_id, 'impersonation_start', sprintf( 'Admin %d started impersonating User %d', $admin_id, $target_user_id ) );

		// End the admin's own session rather than leave it valid in the background.
		wp_destroy_current_session();

		$this->log_in_as( $target_user_id, array( self::SESSION_KEY => $admin_id ) );

		wp_safe_redirect( home_url( '/' ) );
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

		if ( ! wp_verify_nonce( sanitize_key( wp_unslash( $_GET['_wpnonce'] ) ), 'user_id_return_admin' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'user-id' ), 403 );
		}

		$admin_id = $this->get_original_admin_id();
		$admin    = $admin_id ? get_userdata( $admin_id ) : false;

		if ( ! $admin ) {
			wp_die( esc_html__( 'No valid admin session found.', 'user-id' ), 403 );
		}

		$target_user_id = get_current_user_id();

		// End the impersonation session, then give the admin a fresh one.
		wp_destroy_current_session();
		$this->log_in_as( $admin_id );

		do_action( 'user_id_activity', $target_user_id, 'impersonation_end', sprintf( 'Admin %d stopped impersonating User %d', $admin_id, $target_user_id ) );

		wp_safe_redirect( admin_url( 'tools.php?page=user-id-debug&user_id=' . $target_user_id ) );
		exit;
	}

	/**
	 * Return-to-admin URL.
	 *
	 * @return string
	 */
	private function return_url() {
		return wp_nonce_url( home_url( '/?user_id_action=return_to_admin' ), 'user_id_return_admin' );
	}

	/**
	 * Add Admin bar warning notice.
	 *
	 * @param WP_Admin_Bar $wp_admin_bar Admin bar.
	 */
	public function add_impersonation_notice_admin_bar( $wp_admin_bar ) {
		if ( ! $this->get_original_admin_id() ) {
			return;
		}

		$current_user = wp_get_current_user();

		$wp_admin_bar->add_node( array(
			'id'    => 'user-id-impersonation-warning',
			/* translators: %s: Username */
			'title' => sprintf( esc_html__( 'Impersonating %s', 'user-id' ), esc_html( $current_user->user_login ) ),
			'href'  => $this->return_url(),
			'meta'  => array( 'class' => 'user-id-warning-menu' ),
		) );

		$wp_admin_bar->add_node( array(
			'id'     => 'user-id-impersonation-return',
			'parent' => 'user-id-impersonation-warning',
			'title'  => esc_html__( 'Return to Admin Account', 'user-id' ),
			'href'   => $this->return_url(),
		) );
	}

	/**
	 * Add floating warning banner.
	 */
	public function impersonation_warning_banner() {
		if ( ! $this->get_original_admin_id() ) {
			return;
		}

		$current_user = wp_get_current_user();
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
				printf( esc_html__( 'You are logged in as %s.', 'user-id' ), esc_html( $current_user->user_login ) );
				?>
				<a href="<?php echo esc_url( $this->return_url() ); ?>"><?php esc_html_e( 'Return to Admin Account', 'user-id' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Remove what 2.0.1 left behind: the `_user_id_impersonated_by` user meta flag (trusted by its return handler)
	 * and session rows it wrote without an expiration (they cause PHP warnings in core).
	 */
	public static function cleanup_legacy_data() {
		global $wpdb;

		delete_metadata( 'user', 0, '_user_id_impersonated_by', '', true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$user_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = 'session_tokens' AND meta_value LIKE %s",
				'%' . $wpdb->esc_like( self::SESSION_KEY ) . '%'
			)
		);

		foreach ( $user_ids as $user_id ) {
			$sessions = get_user_meta( (int) $user_id, 'session_tokens', true );
			if ( ! is_array( $sessions ) ) {
				continue;
			}
			$clean = array_filter(
				$sessions,
				function ( $session ) {
					return is_array( $session ) && isset( $session['expiration'] );
				}
			);
			if ( count( $clean ) !== count( $sessions ) ) {
				if ( $clean ) {
					update_user_meta( (int) $user_id, 'session_tokens', $clean );
				} else {
					delete_user_meta( (int) $user_id, 'session_tokens' );
				}
			}
		}
	}
}

new User_ID_Impersonation();
