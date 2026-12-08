=== User ID ===
Contributors: ethicaladitya
Donate link: https://theadityashah.com
Tags: user id, debug, developer tools, impersonate, activity log
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 2.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Find any user's ID, inspect their meta, logins and activity, and log in as them to see what they see. A support and debug toolkit.

== Description ==

User ID started as a simple column showing user IDs and is now a small support and debug toolkit for WordPress. If you run a site, do support or build on WordPress, it helps you find a user, see what is stored on their account, check their recent logins and activity, and log in as them to reproduce a problem.

While preserving the core lightweight "User ID" column in the Users table and the `[user-id]` shortcode for complete backward compatibility, version 2.0 adds the tools below.

### Core Features

* **User ID Column**: Instantly see and copy User IDs directly from the WordPress Users table. Stop searching for ways to find WordPress user IDs.
* **Deep User Search**: Stop relying on basic wp-admin search. Our advanced search interface is capable of searching users by ID, email, username, and even hidden user meta values inside the `wp_usermeta` table.
* **WordPress User Inspector**: A detailed view of any user account exhibiting basic information, a full list of their capabilities, and a raw User Meta table viewer to debug exactly what custom fields a user has attached.
* **Login as User**: See exactly what a user sees by logging in as them with one click, without their password. A red banner and an admin-bar link take you back to your own account, and every switch is logged. Administrators can't be impersonated, and on multisite only super admins can use it.
* **User Activity Log & Login Tracker**: Keep track of user history. View log entries of when users log in, log out, update their profiles, or change passwords. View the last 10 logins directly on their User Debug pane.
* **Support Mode**: An optional setting that enables a quick-access "User Debug" dropdown in the WordPress Admin Bar, improving support agent efficiency.

### Developer Extensibility

* **WP-CLI Support**: Use `wp user-id inspect <id>` to instantly retrieve user data and capabilities from the command line without opening the dashboard.
* **REST API Endpoints**: Integrates seamlessly with the wp-json endpoints via `/wp-json/user-id/v1/inspect/<id>`.
* **Filters & Actions**: Leverage hooks like `user_id_activity` and `apply_filters('user_id_meta_keys')` to extend the toolkit tracker functionality with your own custom events.

== Installation ==

1. Upload the `user-id` directory to the `/wp-content/plugins/` directory.
2. Activate the plugin through the 'Plugins' menu in WordPress.
3. Access the toolkit under **Tools &rarr; User Debug**, or enable **Support Mode** via Settings &rarr; User ID.

== Frequently Asked Questions ==

= Does the old [user-id] shortcode still work? =

Yes! Backward compatibility is guaranteed. The shortcode `[user-id]` will continue to display the currently logged-in user's ID as it always has.

= How do I search by user meta? =

Navigate to Tools &rarr; User Debug. Use the **Deep User Search** box and simply enter the meta value you're looking for. The system will search standard fields first, and if nothing is found, it will deep-dive into the usermeta table.

= Who can use Login as User, and who can be impersonated? =

On a single site, administrators (users with `manage_options` who can edit the user). On multisite, only super admins. Nobody can impersonate an administrator, a super admin, or a user who has any capability the person switching doesn't have. Each switch and return is recorded in the user's activity log. Developers can narrow this further with the `user_id_can_impersonate` filter.

= How do I get back to my own account? =

Click "Return to Admin Account" in the red banner at the bottom of the page or in the admin bar. Logging out also ends the impersonation, and it ends by itself after 2 hours (change it with the `user_id_impersonation_lifetime` filter); then just log in again. The way back only works while your own login is still valid: if your password is reset or you are logged out everywhere in the meantime, Return logs you out instead.

= How do I show a member's ID on their BuddyPress profile? =

The `[user-id]` shortcode shows the ID of whoever is logged in, not the profile being viewed. To show the profile owner's ID, add this to a small custom plugin or your child theme's functions.php:

`add_action( 'bp_before_member_header_meta', function () { echo '<span class="member-user-id">User ID: ' . (int) bp_displayed_user_id() . '</span>'; } );`

= Why does the login history show my proxy's IP address? =

By default the plugin records the connecting IP address only, because headers like X-Forwarded-For can be set by anyone. If your site is behind a proxy or CDN that sets them, add `add_filter( 'user_id_trust_proxy_headers', '__return_true' );`.

== Changelog ==

= 2.0.2 =
* Security: on multisite, only super admins can use Login as User. Before, a site administrator could log in as a user who was an administrator of another site in the network.
* Security: Login as User now refuses any user who has a capability you don't have.
* Fix: "Return to Admin Account" now appears after Login as User (it was missing, so you had to log out). It takes you back to your own login session, and only while that session is still valid.
* Change: Login as User sessions end after 2 hours (`user_id_impersonation_lifetime` filter).
* Fix: the admin styles and copy-ID button script are included in the plugin again.
* Fix: login history records the connecting IP; proxy headers only with the `user_id_trust_proxy_headers` filter.
* Cleanup: removes leftover impersonation data from 2.0.1 on update.

= 2.0.1 =
* Tested with WordPress 7.1.
* Lowered the minimum PHP requirement to 7.4 (the code does not use PHP 8-only features).

= 2.0.0 =
* Major Feature Update: The plugin has been completely rewritten into an OOP architecture.
* Feature: User Inspector & Deep User Search added under Tools -> User Debug.
* Feature: Secure User Impersonation with quick 'Return to Admin' button.
* Feature: Login History and Activity Tracking tables added.
* Feature: WP-CLI and REST API support added.
* Enhancement: Added copy-to-clipboard functionality for the User ID column.
* Enhancement: Added User ID to the User Profile edit screens.

= 1.0 =
* Initial Release. Shows user ID in front-end using shortcode. Displays User ID in Admin Panel.

== Upgrade Notice ==

= 2.0.2 =
Security fix for Login as User on multisite, and the Return to Admin link works again. Update recommended.

= 2.0.1 =
Maintenance release — tested with WordPress 7.1. The minimum PHP version is now 7.4.

= 2.0.0 =
Major update — introduces the full User Debug toolkit, secure impersonation, activity logging, WP-CLI and REST API. Backward compatible.
