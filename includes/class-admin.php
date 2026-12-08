<?php
/**
 * Admin Features
 *
 * @package User_ID
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class User_ID_Admin {

	/**
	 * Constructor.
	 */
	public function __construct() {
		// User list columns
		add_filter( 'manage_users_columns', array( $this, 'add_user_id_column' ) );
		add_filter( 'manage_users_custom_column', array( $this, 'show_user_id_column_content' ), 10, 3 );
		add_filter( 'manage_users_sortable_columns', array( $this, 'make_user_id_column_sortable' ) );

		// User profile display
		add_action( 'show_user_profile', array( $this, 'display_user_id_on_profile' ) );
		add_action( 'edit_user_profile', array( $this, 'display_user_id_on_profile' ) );

		// Enqueue scripts and styles
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );

		// Settings page
		add_action( 'admin_menu', array( $this, 'add_settings_page' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );

		// Support Mode admin bar
		add_action( 'admin_bar_menu', array( $this, 'add_support_mode_admin_bar' ), 999 );
		
		// Handle specific sorting sorting
		add_action( 'pre_get_users', array( $this, 'handle_user_id_column_sorting' ) );
	}

	/**
	 * Add User ID column.
	 *
	 * @param array $columns Existing columns.
	 * @return array
	 */
	public function add_user_id_column( $columns ) {
		$columns['user_id'] = esc_html__( 'User ID', 'user-id' );
		return $columns;
	}

	/**
	 * Show User ID column content.
	 *
	 * @param string $val       Empty string.
	 * @param string $column_name Column name.
	 * @param int    $user_id   User ID.
	 * @return string
	 */
	public function show_user_id_column_content( $val, $column_name, $user_id ) {
		if ( 'user_id' === $column_name ) {
			$val = sprintf(
				'<span class="user-id-value">%d</span> <button type="button" class="button button-small user-id-copy-btn" data-clipboard-text="%d" title="%s"><span class="dashicons dashicons-clipboard"></span></button>',
				$user_id,
				$user_id,
				esc_attr__( 'Copy ID', 'user-id' )
			);
		}
		return $val;
	}

	/**
	 * Make User ID column sortable.
	 *
	 * @param array $columns Sortable columns.
	 * @return array
	 */
	public function make_user_id_column_sortable( $columns ) {
		$columns['user_id'] = 'ID';
		return $columns;
	}

	/**
	 * Handle sorting behavior for User ID.
	 *
	 * @param WP_User_Query $query The current user query object.
	 */
	public function handle_user_id_column_sorting( $query ) {
		if ( ! is_admin() || ! function_exists( 'get_current_screen' ) ) {
			return;
		}

		$screen = get_current_screen();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $screen && 'users' === $screen->id && isset( $_GET['orderby'] ) && 'ID' === $_GET['orderby'] ) {
			$query->set( 'orderby', 'ID' );
		}
	}

	/**
	 * Display User ID on profile edit pages.
	 *
	 * @param WP_User $user The WP_User object.
	 */
	public function display_user_id_on_profile( $user ) {
		?>
		<h2><?php esc_html_e( 'User ID Info', 'user-id' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th><label><?php esc_html_e( 'WordPress User ID', 'user-id' ); ?></label></th>
				<td>
					<strong><?php echo esc_html( $user->ID ); ?></strong>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Enqueue admin scripts and styles.
	 */
	public function enqueue_assets( $hook ) {
		// We enqueue these globally in admin for the admin bar, users table, and profile pages.
		wp_enqueue_style( 'user-id-admin', USER_ID_URL . 'assets/admin.css', array(), USER_ID_VERSION );
		wp_enqueue_script( 'user-id-admin', USER_ID_URL . 'assets/admin.js', array( 'jquery' ), USER_ID_VERSION, true );
		
		wp_localize_script( 'user-id-admin', 'userIdOpts', array(
			'copiedMsg' => esc_html__( 'Copied!', 'user-id' )
		) );
	}

	/**
	 * Add Settings page.
	 */
	public function add_settings_page() {
		add_options_page(
			esc_html__( 'User ID Settings', 'user-id' ),
			esc_html__( 'User ID', 'user-id' ),
			'manage_options',
			'user-id-settings',
			array( $this, 'render_settings_page' )
		);
	}

	/**
	 * Register plugin settings.
	 */
	public function register_settings() {
		register_setting( 'user_id_options_group', 'user_id_support_mode', array(
			'type' => 'boolean',
			'sanitize_callback' => 'absint',
			'default' => 0,
		) );

		add_settings_section(
			'user_id_main_section',
			esc_html__( 'Main Settings', 'user-id' ),
			null,
			'user-id-settings'
		);

		add_settings_field(
			'user_id_support_mode',
			esc_html__( 'Enable Support Mode', 'user-id' ),
			array( $this, 'render_support_mode_field' ),
			'user-id-settings',
			'user_id_main_section'
		);
	}

	/**
	 * Render Support Mode field.
	 */
	public function render_support_mode_field() {
		$value = get_option( 'user_id_support_mode', 0 );
		?>
		<label for="user_id_support_mode">
			<input type="checkbox" id="user_id_support_mode" name="user_id_support_mode" value="1" <?php checked( 1, $value ); ?> />
			<?php esc_html_e( 'Adds a "User Debug" menu to the admin bar for quick access to user info and actions.', 'user-id' ); ?>
		</label>
		<?php
	}

	/**
	 * Render settings page.
	 */
	public function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'User ID Settings', 'user-id' ); ?></h1>
			<form action="options.php" method="post">
				<?php
				settings_fields( 'user_id_options_group' );
				do_settings_sections( 'user-id-settings' );
				submit_button();
				?>
			</form>
		</div>
		<?php
	}

	/**
	 * Add Support Mode Admin Bar Menu.
	 *
	 * @param WP_Admin_Bar $wp_admin_bar Admin bar object.
	 */
	public function add_support_mode_admin_bar( $wp_admin_bar ) {
		if ( ! is_user_logged_in() || ! get_option( 'user_id_support_mode', 0 ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return; // Only sensible for admins/support staff
		}

		$current_user = wp_get_current_user();
		$debug_url    = admin_url( 'tools.php?page=user-id-debug&user_id=' . $current_user->ID );
		$edit_url     = get_edit_user_link( $current_user->ID );
		
		// If we are looking at a specific user in the admin, use that user instead
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( is_admin() && isset( $_GET['user_id'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$viewed_user_id = intval( $_GET['user_id'] );
			$user_obj = get_userdata( $viewed_user_id );
			if ( $user_obj ) {
				$current_user = $user_obj;
				$debug_url    = admin_url( 'tools.php?page=user-id-debug&user_id=' . $current_user->ID );
				$edit_url     = get_edit_user_link( $current_user->ID );
			}
		}

		$wp_admin_bar->add_node( array(
			'id'    => 'user-id-support',
			'title' => '<span class="ab-icon"></span><span class="ab-label">' . esc_html__( 'User Debug', 'user-id' ) . '</span>',
			'href'  => $debug_url,
			'meta'  => array(
				'class' => 'user-id-support-menu',
			),
		) );

		$wp_admin_bar->add_node( array(
			'id'     => 'user-id-support-id',
			'parent' => 'user-id-support',
			/* translators: %d: User ID */
			'title'  => sprintf( esc_html__( 'User ID: %d', 'user-id' ), $current_user->ID ),
		) );

		$roles = implode( ', ', $current_user->roles );
		$wp_admin_bar->add_node( array(
			'id'     => 'user-id-support-role',
			'parent' => 'user-id-support',
			/* translators: %s: User Roles */
			'title'  => sprintf( esc_html__( 'Role(s): %s', 'user-id' ), $roles ?: 'None' ),
		) );

		$wp_admin_bar->add_node( array(
			'id'     => 'user-id-support-debug',
			'parent' => 'user-id-support',
			'title'  => esc_html__( 'User Debug Page', 'user-id' ),
			'href'   => $debug_url,
		) );

		$wp_admin_bar->add_node( array(
			'id'     => 'user-id-support-edit',
			'parent' => 'user-id-support',
			'title'  => esc_html__( 'Edit User', 'user-id' ),
			'href'   => $edit_url,
		) );
	}
}

new User_ID_Admin();
