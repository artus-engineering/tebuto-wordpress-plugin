<?php
/**
 * Helper functions for Tebuto plugin.
 *
 * @package Tebuto
 */

defined( 'ABSPATH' ) || exit;

/**
 * Get Tebuto OAuth authorization URL.
 *
 * @return string Authorization URL.
 */
function tebuto_get_authorize_url(): string {
	if ( ! current_user_can( 'manage_options' ) ) {
		return '';
	}

	$auth_url     = TEBUTO_AUTH_URL . '/realms/tebuto-therapists/protocol/openid-connect/auth';
	$redirect_uri = admin_url( 'admin.php?page=tebuto-integration' );
	$state        = wp_create_nonce( 'tebuto_auth' );

	list($code_verifier, $code_challenge) = tebuto_generate_pkce_challenge();
	set_transient( 'tebuto_pkce_' . get_current_user_id(), $code_verifier, 300 );

	$params = array(
		'client_id'             => TEBUTO_CLIENT_ID,
		'scope'                 => 'openid offline_access',
		'response_type'         => 'code',
		'redirect_uri'          => $redirect_uri,
		'state'                 => $state,
		'code_challenge'        => $code_challenge,
		'code_challenge_method' => 'S256',
	);

	return $auth_url . '?' . http_build_query( $params );
}

/**
 * Generate PKCE code verifier and challenge.
 *
 * @return array Array containing [code_verifier, code_challenge].
 */
function tebuto_generate_pkce_challenge(): array {
	$code_verifier = wp_generate_password( 64, false );
	$hash          = hash( 'sha256', $code_verifier, true );
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Required for OAuth PKCE S256 code_challenge (RFC 7636).
	$code_challenge = rtrim( strtr( base64_encode( $hash ), '+/', '-_' ), '=' );

	return array( $code_verifier, $code_challenge );
}

/**
 * Get user meta value with Tebuto prefix.
 *
 * @param int    $user_id        User ID.
 * @param string $key            Meta key without prefix.
 * @param mixed  $default_value  Default value if not found.
 * @return mixed Meta value or default.
 */
function tebuto_get_user_meta( int $user_id, string $key, $default_value = '' ) {
	$value = get_user_meta( $user_id, TEBUTO_META_PREFIX . $key, true );
	return $value !== '' ? $value : $default_value;
}

/**
 * Update user meta value with Tebuto prefix.
 *
 * @param int    $user_id User ID.
 * @param string $key     Meta key without prefix.
 * @param mixed  $value   Meta value.
 * @return bool|int Meta ID on success, false on failure.
 */
function tebuto_update_user_meta( int $user_id, string $key, $value ) {
	return update_user_meta( $user_id, TEBUTO_META_PREFIX . $key, $value );
}

/**
 * Delete user meta value with Tebuto prefix.
 *
 * @param int    $user_id User ID.
 * @param string $key     Meta key without prefix.
 * @return bool True on success, false on failure.
 */
function tebuto_delete_user_meta( int $user_id, string $key ): bool {
	return delete_user_meta( $user_id, TEBUTO_META_PREFIX . $key );
}

/**
 * Check if current user is connected to Tebuto.
 *
 * @return bool True if connected, false otherwise.
 */
function tebuto_is_connected(): bool {
	$refresh_token = tebuto_get_user_meta( get_current_user_id(), 'refresh_token' );
	return ! empty( $refresh_token );
}

/**
 * Whether the user previously connected but tokens were cleared (session expired).
 *
 * @param int|null $user_id WordPress user ID. Defaults to current user.
 * @return bool
 */
function tebuto_is_session_expired( ?int $user_id = null ): bool {
	$user_id = $user_id ?? get_current_user_id();
	if ( $user_id <= 0 || tebuto_is_connected() ) {
		return false;
	}

	return ! empty( tebuto_get_user_meta( $user_id, 'therapist_uuid' ) );
}

/**
 * Resolve auth state for admin UI and the block editor.
 *
 * @param int|null $user_id WordPress user ID. Defaults to current user.
 * @return string disconnected|expired|connected
 */
function tebuto_get_auth_state( ?int $user_id = null ): string {
	$user_id = $user_id ?? get_current_user_id();

	if ( tebuto_is_connected() ) {
		return 'connected';
	}

	if ( tebuto_is_session_expired( $user_id ) ) {
		return 'expired';
	}

	return 'disconnected';
}

/**
 * Clear stored OAuth tokens without removing widget configuration.
 *
 * @param int|null $user_id WordPress user ID. Defaults to current user.
 * @return void
 */
function tebuto_clear_auth_tokens( ?int $user_id = null ): void {
	$user_id = $user_id ?? get_current_user_id();
	if ( $user_id <= 0 ) {
		return;
	}

	tebuto_delete_user_meta( $user_id, 'access_token' );
	tebuto_delete_user_meta( $user_id, 'refresh_token' );
	tebuto_clear_seminars_feature_cache( $user_id );
}

/**
 * Clear the cached seminars feature-access flag.
 *
 * @param int|null $user_id WordPress user ID. Defaults to current user.
 * @return void
 */
function tebuto_clear_seminars_feature_cache( ?int $user_id = null ): void {
	$user_id = $user_id ?? get_current_user_id();
	if ( $user_id <= 0 ) {
		return;
	}

	tebuto_delete_user_meta( $user_id, 'feature_seminars_access' );
	tebuto_delete_user_meta( $user_id, 'feature_seminars_access_checked_at' );
}

/**
 * Whether seminars are enabled for a Tebuto-connected account.
 *
 * Uses the cached therapist feature flag (no API call). Defaults to the
 * connected account so frontend shortcode/block checks work for visitors.
 *
 * @param int|null $user_id WordPress user ID. Defaults to connected account.
 * @return bool
 */
function tebuto_seminars_feature_enabled_for_account( ?int $user_id = null ): bool {
	$user_id = $user_id ?? tebuto_get_connected_user_id();
	if ( $user_id <= 0 ) {
		return false;
	}

	return (string) tebuto_get_user_meta( $user_id, 'feature_seminars_access' ) === '1';
}

/**
 * Whether the current user should see the Seminars admin UI.
 *
 * Uses a cached therapist feature flag (no API call). Refresh via
 * tebuto_refresh_seminars_feature_cache() after connect / on Tebuto admin pages.
 *
 * @return bool
 */
function tebuto_user_can_access_seminars_admin(): bool {
	if ( ! current_user_can( 'manage_options' ) || ! tebuto_is_connected() ) {
		return false;
	}

	return tebuto_seminars_feature_enabled_for_account( get_current_user_id() );
}

/**
 * Persist the seminars feature-access cache from an API result.
 *
 * Access follows the API guard: only `featureSeminarsEnabled` matters.
 * `featureSeminarsAvailable` is a platform env gate for new activations and
 * must not hide the admin for therapists who already have seminars enabled.
 *
 * @param array{enabled?: bool, available?: bool} $feature Feature flags.
 * @param int|null                                $user_id WordPress user ID.
 * @return bool Whether access is allowed.
 */
function tebuto_store_seminars_feature_cache( array $feature, ?int $user_id = null ): bool {
	$user_id = $user_id ?? get_current_user_id();
	if ( $user_id <= 0 ) {
		return false;
	}

	$allowed = ! empty( $feature['enabled'] );
	tebuto_update_user_meta( $user_id, 'feature_seminars_access', $allowed ? '1' : '0' );
	tebuto_update_user_meta( $user_id, 'feature_seminars_access_checked_at', (string) time() );

	return $allowed;
}

/**
 * Refresh the seminars feature-access cache from the Tebuto API.
 *
 * @param Tebuto_API|null $api Optional existing API client.
 * @return bool Whether access is allowed after refresh (previous cache kept on API error).
 */
function tebuto_refresh_seminars_feature_cache( ?Tebuto_API $api = null ): bool {
	if ( ! tebuto_is_connected() ) {
		tebuto_clear_seminars_feature_cache();
		return false;
	}

	$api     = $api ?? new Tebuto_API();
	$feature = $api->is_seminars_feature_enabled();

	if ( is_wp_error( $feature ) ) {
		return tebuto_user_can_access_seminars_admin();
	}

	return ! empty( $feature['enabled'] );
}

/**
 * Refresh the seminars feature cache when stale (default 15 minutes).
 *
 * @param int $max_age Maximum cache age in seconds.
 * @return void
 */
function tebuto_maybe_refresh_seminars_feature_cache( int $max_age = 900 ): void {
	if ( ! tebuto_is_connected() || ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$checked_at = absint( tebuto_get_user_meta( get_current_user_id(), 'feature_seminars_access_checked_at' ) );
	$cached     = tebuto_get_user_meta( get_current_user_id(), 'feature_seminars_access' );

	if ( $cached !== '' && $checked_at > 0 && ( time() - $checked_at ) < $max_age ) {
		return;
	}

	tebuto_refresh_seminars_feature_cache();
}

/**
 * Get therapist UUID for current user.
 *
 * @return string Therapist UUID or empty string.
 */
function tebuto_get_therapist_uuid(): string {
	return tebuto_get_user_meta( get_current_user_id(), 'therapist_uuid' );
}

/**
 * Find the WordPress user ID that has a Tebuto connection configured.
 *
 * On the frontend, `get_current_user_id()` returns 0 for unauthenticated
 * visitors. The widget settings (UUID, colors, categories, etc.) are stored
 * as user meta on the admin who configured the plugin. This helper resolves
 * that admin user ID so the shortcode can render for all visitors.
 *
 * @return int Connected user ID, or 0 if no user is connected.
 */
function tebuto_get_connected_user_id(): int {
	$current_user_id = get_current_user_id();

	// Only administrators may provide the site's Tebuto connection.
	if ( $current_user_id > 0 && current_user_can( 'manage_options' ) ) {
		$uuid = tebuto_get_user_meta( $current_user_id, 'therapist_uuid' );
		if ( ! empty( $uuid ) ) {
			return $current_user_id;
		}
	}

	// Older connections may belong to users whose administrator access was removed.
	// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Necessary lookup for the connected therapist account.
	$users = get_users(
		array(
			'meta_key'     => TEBUTO_META_PREFIX . 'therapist_uuid',
			'meta_compare' => '!=',
			'meta_value'   => '',
			'fields'       => 'ID',
		)
	);
	// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value

	foreach ( $users as $user_id ) {
		if ( user_can( (int) $user_id, 'manage_options' ) ) {
			return (int) $user_id;
		}
	}

	return 0;
}

/**
 * Resolve widget account capabilities (matches Tebuto webapp WidgetThemeConfigurator).
 *
 * @param int|null $user_id WordPress user ID. Defaults to current user.
 * @return array{has_managed_users: bool, is_managing_user: bool}
 */
function tebuto_get_widget_account_capabilities( ?int $user_id = null ): array {
	$defaults = array(
		'has_managed_users' => false,
		'is_managing_user'  => false,
	);

	$user_id = $user_id ?? get_current_user_id();
	if ( $user_id <= 0 ) {
		return $defaults;
	}

	$api = new Tebuto_API( $user_id );
	if ( ! $api->is_connected() ) {
		return $defaults;
	}

	$who_am_i = $api->who_am_i();
	if ( is_wp_error( $who_am_i ) ) {
		return $defaults;
	}

	$is_managing_user  = ! empty( $who_am_i['isMultiUserManager'] );
	$has_managed_users = false;

	if ( $is_managing_user ) {
		$managed = $api->get_managed_users();
		if ( ! is_wp_error( $managed ) && ! empty( $managed['users'] ) && is_array( $managed['users'] ) ) {
			$has_managed_users = count( $managed['users'] ) > 0;
		}
	}

	return array(
		'has_managed_users' => $has_managed_users,
		'is_managing_user'  => $is_managing_user,
	);
}

/**
 * Normalize a decimal form value to a 2-digit string.
 *
 * @param mixed $value Raw value.
 * @return string
 */
function tebuto_normalize_decimal( $value ): string {
	$number = is_numeric( $value ) ? (float) $value : 0.0;
	return number_format( $number, 2, '.', '' );
}

/**
 * Whether website widgets offer a category.
 *
 * API versions without booking channels only send publicBookingEnabled. With channels that flag also covers booking
 * links, so widgetEnabled takes precedence.
 *
 * @param array $category API category row.
 * @return bool
 */
function tebuto_category_is_widget_enabled( array $category ): bool {
	return ! empty( $category['widgetEnabled'] ?? $category['publicBookingEnabled'] ?? false );
}

/**
 * Whether only assigned clients may book a category in the client portal.
 *
 * The restriction never applies to website widgets or booking links: there the category stays bookable for everyone.
 *
 * @param array $category API category row.
 * @return bool
 */
function tebuto_category_is_portal_restricted( array $category ): bool {
	return 'restricted' === ( $category['bookingAccess'] ?? '' )
		&& ! empty( $category['portalEnabled'] ?? $category['privateBookingEnabled'] ?? false );
}

/**
 * Whether a category is the internal initial appointment ("Ersttermin") of another category.
 *
 * It follows the booking channels of its parent and cannot be selected on its own.
 *
 * @param array $category API category row.
 * @return bool
 */
function tebuto_category_is_initial_appointment( array $category ): bool {
	return ! empty( $category['parentCategoryId'] );
}

/**
 * CSS for the widget loading placeholder. Emitted once per request.
 *
 * @return string CSS rules.
 */
function tebuto_widget_loading_css(): string {
	return '.tebuto-widget-loading{--tebuto-widget-loading-color:#00b4a9;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:12px;box-sizing:border-box;min-height:384px;padding:24px;color:#5d706e}'
		. '.tebuto-widget-loading__spinner{box-sizing:border-box;width:28px;height:28px;border:3px solid var(--tebuto-widget-loading-color);border-right-color:transparent;border-radius:50%;animation:tebuto-widget-loading-spin .8s linear infinite}'
		. '.tebuto-widget-loading__label{font-size:13px;line-height:1.4}'
		. '@keyframes tebuto-widget-loading-spin{to{transform:rotate(360deg)}}'
		. '@media (prefers-reduced-motion:reduce){.tebuto-widget-loading__spinner{animation-duration:2.4s}}';
}

/**
 * Placeholder shown until the external booking or seminars widget mounts.
 *
 * The style block is included only on the first call in a request.
 *
 * @param string $primary_color Optional hex color for the spinner.
 * @return string Placeholder markup.
 */
function tebuto_widget_loading_placeholder_html( string $primary_color = '' ): string {
	static $css_printed = false;

	$html  = '';
	$color = sanitize_hex_color( $primary_color );

	if ( ! $css_printed ) {
		$css_printed = true;
		$html       .= '<style id="tebuto-widget-loading-css">' . tebuto_widget_loading_css() . '</style>';
	}

	$style = $color ? ' style="' . esc_attr( '--tebuto-widget-loading-color:' . $color ) . '"' : '';

	$html .= '<div class="tebuto-widget-loading" role="status"' . $style . '>';
	$html .= '<span class="tebuto-widget-loading__spinner" aria-hidden="true"></span>';
	$html .= '<span class="tebuto-widget-loading__label">' . esc_html__( 'Widget wird geladen…', 'tebuto-online-terminbuchung' ) . '</span>';
	$html .= '</div>';

	return $html;
}
