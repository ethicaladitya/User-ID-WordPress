<?php
/**
 * User Impersonation (Feature 3)
 *
 * "Login as User" for support: an administrator switches into another user's account and back.
 *
 * Rules (2.0.2):
 * - On multisite only super admins can switch, because a site's own administrators can't manage network users.
 * - The impersonator must be able to edit the target user (core `edit_user`), and the target may not have any
 *   capability the impersonator lacks, so switching never grants more than the impersonator already has.
 * - Administrators, super admins and yourself are never targets.
 * - The admin's own login session is kept. Its token stays only in the admin's browser (an HttpOnly cookie);
 *   the impersonation session stores the admin's ID and a hash of that token. Return works only while that
 *   admin session is still valid, so a password reset or "log out everywhere" also ends the way back.
 * - Impersonation sessions are short (2 hours by default).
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
	 * Session key for the hash of the admin's own session token.
	 */
	const TOKEN_HASH_KEY = 'user_id_original_admin_token';

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_filter( 'user_row_actions', array( $this, 'add_impersonate_row_action' ), 10, 2 );
		add_action( 'user_id_debug_user_actions', array( $this, 'add_impersonate_button_inspector' ) );

		add_action( 'admin_init', array( $this, 'handle_impersonation_request' ) );
		add_action( 'init', array( $this, 'handle_return_request' ) );

		add_action( 'admin_bar_menu', array( $this, 'add_impersonation_notice_admin_bar' ), 999 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_banner_style' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_banner_style' ) );
		add_action( 'wp_footer', array( $this, 'impersonation_warning_banner' ) );
		add_action( 'admin_notices', array( $this, 'impersonation_warning_banner' ) );
	}

	/**
	 * Name of the cookie that holds the admin's own session token while impersonating.
	 *
	 * @return string
	 */
	private static function return_cookie_name() {
		return 'user_id_return_' . COOKIEHASH;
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

		// The target may not have any capability the impersonator lacks (custom roles with high capabilities).
		// Both sides go through core's capability checks, so meta-capability mapping and user_has_cap filters
		// apply to them alike. Super admins can do everything already, so they skip this.
		if ( ! ( is_multisite() && is_super_admin() ) ) {
			$wp_roles = wp_roles();
			foreach ( array_keys( array_filter( (array) $target_user->allcaps ) ) as $cap ) {
				if ( $wp_roles->is_role( $cap ) ) {
					continue; // Role names appear in allcaps; they are not capabilities.
				}
				if ( user_can( $target_user, $cap ) && ! current_user_can( $cap ) ) {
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
	 * The current login session, if the current user is logged in.
	 *
	 * @return array|null
	 */
	private function current_session() {
		if ( ! is_user_logged_in() ) {
			return null;
		}
		$token = wp_get_session_token();
		if ( '' === $token ) {
			return null;
		}
		$session = WP_Session_Tokens::get_instance( get_current_user_id() )->get( $token );
		return is_array( $session ) ? $session : null;
	}

	/**
	 * Original admin ID if the current login session is an impersonation.
	 *
	 * @return int Original admin ID, or 0 if not impersonating.
	 */
	public function get_original_admin_id() {
		$session = $this->current_session();
		if ( $session && ! empty( $session[ self::SESSION_KEY ] ) ) {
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
	 * Set or clear the cookie holding the admin's own session token.
	 *
	 * @param string $token Admin session token, or '' to clear.
	 */
	private function set_return_cookie( $token ) {
		// Respect sites that stop core's auth cookies (core filter, same arguments core passes where it can).
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		if ( ! apply_filters( 'send_auth_cookies', true, 0, 0, get_current_user_id(), '', $token ) ) {
			return;
		}
		$secure = is_ssl();
		if ( '' === $token ) {
			setcookie( self::return_cookie_name(), ' ', time() - YEAR_IN_SECONDS, COOKIEPATH, COOKIE_DOMAIN, $secure, true );
			if ( COOKIEPATH !== SITECOOKIEPATH ) {
				setcookie( self::return_cookie_name(), ' ', time() - YEAR_IN_SECONDS, SITECOOKIEPATH, COOKIE_DOMAIN, $secure, true );
			}
			return;
		}
		setcookie( self::return_cookie_name(), $token, 0, COOKIEPATH, COOKIE_DOMAIN, $secure, true );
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

		$admin_id    = get_current_user_id();
		$admin_token = wp_get_session_token();
		if ( '' === $admin_token ) {
			wp_die( esc_html__( 'No valid admin session found.', 'user-id' ), 403 );
		}

		do_action( 'user_id_activity', $target_user_id, 'impersonation_start', sprintf( 'Admin %d started impersonating User %d', $admin_id, $target_user_id ) );

		/**
		 * Filters how long a Login as User session lasts, in seconds.
		 *
		 * @param int $lifetime Default 2 hours.
		 */
		$lifetime = max( 60, (int) apply_filters( 'user_id_impersonation_lifetime', 2 * HOUR_IN_SECONDS ) );

		$manager = WP_Session_Tokens::get_instance( $target_user_id );
		$token   = $manager->create( time() + $lifetime );
		$session = $manager->get( $token );
		if ( ! is_array( $session ) ) {
			wp_die( esc_html__( 'Could not start the session.', 'user-id' ), 500 );
		}
		$session[ self::SESSION_KEY ]    = $admin_id;
		$session[ self::TOKEN_HASH_KEY ] = hash( 'sha256', $admin_token );
		$manager->update( $token, $session );

		// The admin's own session stays valid; only its token goes into an HttpOnly cookie for the way back.
		$this->set_return_cookie( $admin_token );
		wp_clear_auth_cookie();
		wp_set_auth_cookie( $target_user_id, false, '', $token );
		wp_set_current_user( $target_user_id );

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

		$session  = $this->current_session();
		$admin_id = ( $session && ! empty( $session[ self::SESSION_KEY ] ) ) ? (int) $session[ self::SESSION_KEY ] : 0;
		$admin    = $admin_id ? get_userdata( $admin_id ) : false;

		$cookie      = self::return_cookie_name();
		$admin_token = isset( $_COOKIE[ $cookie ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ $cookie ] ) ) : '';

		// The admin's own session must still be valid: a password reset or "log out everywhere" ends the way back.
		$valid = $admin
			&& '' !== $admin_token
			&& ! empty( $session[ self::TOKEN_HASH_KEY ] )
			&& hash_equals( (string) $session[ self::TOKEN_HASH_KEY ], hash( 'sha256', $admin_token ) )
			&& WP_Session_Tokens::get_instance( $admin_id )->verify( $admin_token );

		$target_user_id = get_current_user_id();

		// The impersonation session ends either way.
		wp_destroy_current_session();
		wp_clear_auth_cookie();
		$this->set_return_cookie( '' );

		if ( ! $valid ) {
			wp_die( esc_html__( 'Your admin session has ended, so you have been logged out. Log in again.', 'user-id' ), 403 );
		}

		wp_set_auth_cookie( $admin_id, false, '', $admin_token );
		wp_set_current_user( $admin_id );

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
	 * Styles for the impersonation banner, only while impersonating.
	 */
	public function enqueue_banner_style() {
		if ( ! $this->get_original_admin_id() ) {
			return;
		}
		wp_register_style( 'user-id-impersonation', false, array(), USER_ID_VERSION );
		wp_enqueue_style( 'user-id-impersonation' );
		wp_add_inline_style(
			'user-id-impersonation',
			'#user-id-impersonation-banner{position:fixed;bottom:0;left:0;right:0;background:#d63638;color:#fff;text-align:center;padding:10px;z-index:999999;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Oxygen-Sans,Ubuntu,Cantarell,"Helvetica Neue",sans-serif}'
			. '#user-id-impersonation-banner p{margin:0;font-size:14px;font-weight:600}'
			. '#user-id-impersonation-banner a{color:#fff;text-decoration:underline;margin-left:15px}'
			. '#wpadminbar .user-id-warning-menu{background:#d63638!important}'
			. '#wpadminbar .user-id-warning-menu .ab-item{color:#fff!important}'
		);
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
	 * Remove what 2.0.1 left behind, once per network: the `_user_id_impersonated_by` user meta flag (trusted by
	 * its return handler) and its impersonation markers on sessions. Rows 2.0.1 wrote without an expiration are
	 * dropped (they cause PHP warnings in core); from any other session the 2.0.1 marker is removed, since 2.0.2
	 * only trusts sessions it started itself.
	 */
	public static function cleanup_legacy_data() {
		global $wpdb;

		if ( get_site_option( 'user_id_legacy_cleanup_202' ) ) {
			return;
		}
		update_site_option( 'user_id_legacy_cleanup_202', 1 );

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
			$clean = array();
			foreach ( $sessions as $verifier => $session ) {
				if ( ! is_array( $session ) || ! isset( $session['expiration'] ) ) {
					continue;
				}
				if ( isset( $session[ self::SESSION_KEY ] ) && ! isset( $session[ self::TOKEN_HASH_KEY ] ) ) {
					unset( $session[ self::SESSION_KEY ] );
				}
				$clean[ $verifier ] = $session;
			}
			if ( $clean !== $sessions ) {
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
