<?php
/**
 * AJAX handlers for Tebuto plugin.
 *
 * @package Tebuto
 */

defined( 'ABSPATH' ) || exit;

/**
 * Send a JSON error for failed Tebuto API calls.
 *
 * @param Tebuto_API $api API client.
 * @param WP_Error   $error API error.
 * @return void
 */
function tebuto_send_ajax_api_error( Tebuto_API $api, WP_Error $error ): void {
	if ( $error->get_error_code() === 'session_expired' ) {
		wp_send_json_error(
			array(
				'code'    => 'session_expired',
				'message' => $error->get_error_message(),
			),
			401
		);
	}

	$tebuto_last_error = $api->get_last_error();
	wp_send_json_error( $tebuto_last_error ? $tebuto_last_error : $error->get_error_message(), 500 );
}

/**
 * Register AJAX handlers.
 *
 * @return void
 */
function tebuto_register_ajax_handlers(): void {
	add_action( 'wp_ajax_tebuto_get_events', 'tebuto_ajax_get_events' );
	add_action( 'wp_ajax_tebuto_booking_action', 'tebuto_ajax_booking_action' );
	add_action( 'wp_ajax_tebuto_get_categories', 'tebuto_ajax_get_categories' );
	add_action( 'wp_ajax_tebuto_get_seminars', 'tebuto_ajax_get_seminars' );
	add_action( 'wp_ajax_tebuto_get_seminar_occurrences', 'tebuto_ajax_get_seminar_occurrences' );
	add_action( 'wp_ajax_tebuto_seminar_occurrence_action', 'tebuto_ajax_seminar_occurrence_action' );
}
add_action( 'init', 'tebuto_register_ajax_handlers' );

/**
 * Require a connected Tebuto API client for AJAX handlers.
 *
 * @return Tebuto_API|null
 */
function tebuto_ajax_require_api(): ?Tebuto_API {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( __( 'Keine Berechtigung.', 'tebuto-online-terminbuchung' ), 403 );
	}

	$api = new Tebuto_API();

	if ( ! $api->is_connected() ) {
		if ( tebuto_is_session_expired() ) {
			wp_send_json_error(
				array(
					'code'    => 'session_expired',
					'message' => __( 'Deine Tebuto-Sitzung ist abgelaufen. Bitte melde dich erneut an.', 'tebuto-online-terminbuchung' ),
				),
				401
			);
		}

		wp_send_json_error( __( 'Nicht mit Tebuto verbunden.', 'tebuto-online-terminbuchung' ), 401 );
	}

	return $api;
}

/**
 * AJAX handler: list seminars for the block/widget picker.
 *
 * @return void
 */
function tebuto_ajax_get_seminars(): void {
	check_ajax_referer( 'tebuto_admin', 'nonce' );

	if ( ! tebuto_seminars_feature_enabled_for_account() ) {
		wp_send_json_error(
			array(
				'message' => __( 'Seminare sind für dieses Konto nicht aktiviert.', 'tebuto-online-terminbuchung' ),
			)
		);
	}

	$api = tebuto_ajax_require_api();
	if ( $api === null ) {
		return;
	}

	$seminars = $api->get_seminars();
	if ( is_wp_error( $seminars ) ) {
		tebuto_send_ajax_api_error( $api, $seminars );
	}

	$result = array();
	if ( is_array( $seminars ) ) {
		foreach ( $seminars as $seminar ) {
			$result[] = array(
				'id'                => absint( $seminar['id'] ?? 0 ),
				'slug'              => (string) ( $seminar['slug'] ?? '' ),
				'title'             => (string) ( $seminar['title'] ?? __( 'Unbenannt', 'tebuto-online-terminbuchung' ) ),
				'publicPageEnabled' => ! empty( $seminar['publicPageEnabled'] ),
				'isInherited'       => ! empty( $seminar['isInherited'] ),
			);
		}
	}

	wp_send_json_success( $result );
}

/**
 * AJAX handler: lazy-load occurrences for a seminar accordion row.
 *
 * @return void
 */
function tebuto_ajax_get_seminar_occurrences(): void {
	check_ajax_referer( 'tebuto_admin', 'nonce' );

	$api = tebuto_ajax_require_api();
	if ( $api === null ) {
		return;
	}

	$seminar_id = isset( $_POST['seminar_id'] ) ? absint( $_POST['seminar_id'] ) : 0;
	if ( $seminar_id < 1 ) {
		wp_send_json_error( __( 'Ungültige Seminar-ID.', 'tebuto-online-terminbuchung' ), 400 );
	}

	$occurrences = $api->get_seminar_occurrences( $seminar_id );
	if ( is_wp_error( $occurrences ) ) {
		tebuto_send_ajax_api_error( $api, $occurrences );
	}

	wp_send_json_success( is_array( $occurrences ) ? $occurrences : array() );
}

/**
 * AJAX handler: publish / unpublish / cancel / reorder occurrences.
 *
 * @return void
 */
function tebuto_ajax_seminar_occurrence_action(): void {
	check_ajax_referer( 'tebuto_admin', 'nonce' );

	$api = tebuto_ajax_require_api();
	if ( $api === null ) {
		return;
	}

	$action        = isset( $_POST['occurrence_action'] ) ? sanitize_text_field( wp_unslash( $_POST['occurrence_action'] ) ) : '';
	$occurrence_id = isset( $_POST['occurrence_id'] ) ? absint( $_POST['occurrence_id'] ) : 0;
	$seminar_id    = isset( $_POST['seminar_id'] ) ? absint( $_POST['seminar_id'] ) : 0;

	$result = tebuto_ajax_run_occurrence_action( $api, $action, $occurrence_id, $seminar_id );

	if ( is_wp_error( $result ) ) {
		tebuto_send_ajax_api_error( $api, $result );
	}

	wp_send_json_success( $result );
}

/**
 * Dispatch a seminar occurrence AJAX action.
 *
 * @param Tebuto_API $api           API instance.
 * @param string     $action        Action name.
 * @param int        $occurrence_id Occurrence ID.
 * @param int        $seminar_id    Seminar ID.
 * @return array|WP_Error
 */
function tebuto_ajax_run_occurrence_action( Tebuto_API $api, string $action, int $occurrence_id, int $seminar_id ) {
	switch ( $action ) {
		case 'publish':
			return tebuto_ajax_run_occurrence_publish( $api, $occurrence_id );
		case 'unpublish':
			return tebuto_ajax_run_occurrence_unpublish( $api, $occurrence_id );
		case 'cancel':
			return tebuto_ajax_run_occurrence_cancel( $api, $occurrence_id );
		case 'reorder':
			return tebuto_ajax_run_occurrence_reorder( $api, $seminar_id );
		default:
			wp_send_json_error( __( 'Unbekannte Aktion.', 'tebuto-online-terminbuchung' ), 400 );
	}
}

/**
 * Publish an occurrence via AJAX.
 *
 * @param Tebuto_API $api           API instance.
 * @param int        $occurrence_id Occurrence ID.
 * @return array|WP_Error
 */
function tebuto_ajax_run_occurrence_publish( Tebuto_API $api, int $occurrence_id ) {
	if ( $occurrence_id < 1 ) {
		wp_send_json_error( __( 'Fehlende Parameter.', 'tebuto-online-terminbuchung' ), 400 );
	}
	return $api->set_seminar_occurrence_status( $occurrence_id, 'published' );
}

/**
 * Unpublish an occurrence via AJAX.
 *
 * @param Tebuto_API $api           API instance.
 * @param int        $occurrence_id Occurrence ID.
 * @return array|WP_Error
 */
function tebuto_ajax_run_occurrence_unpublish( Tebuto_API $api, int $occurrence_id ) {
	if ( $occurrence_id < 1 ) {
		wp_send_json_error( __( 'Fehlende Parameter.', 'tebuto-online-terminbuchung' ), 400 );
	}
	return $api->set_seminar_occurrence_status( $occurrence_id, 'draft' );
}

/**
 * Cancel an occurrence via AJAX.
 *
 * @param Tebuto_API $api           API instance.
 * @param int        $occurrence_id Occurrence ID.
 * @return array|WP_Error
 */
function tebuto_ajax_run_occurrence_cancel( Tebuto_API $api, int $occurrence_id ) {
	if ( $occurrence_id < 1 ) {
		wp_send_json_error( __( 'Fehlende Parameter.', 'tebuto-online-terminbuchung' ), 400 );
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by tebuto_ajax_seminar_occurrence_action().
	$reason = isset( $_POST['reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['reason'] ) ) : '';
	return $api->cancel_seminar_occurrence( $occurrence_id, $reason !== '' ? $reason : null );
}

/**
 * Reorder occurrences via AJAX.
 *
 * @param Tebuto_API $api        API instance.
 * @param int        $seminar_id Seminar ID.
 * @return array|WP_Error
 */
function tebuto_ajax_run_occurrence_reorder( Tebuto_API $api, int $seminar_id ) {
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified by tebuto_ajax_seminar_occurrence_action().
	if ( $seminar_id < 1 || empty( $_POST['occurrence_ids'] ) ) {
		wp_send_json_error( __( 'Fehlende Parameter.', 'tebuto-online-terminbuchung' ), 400 );
	}
	$raw_ids = wp_unslash( $_POST['occurrence_ids'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	// phpcs:enable WordPress.Security.NonceVerification.Missing
	if ( is_string( $raw_ids ) ) {
		$decoded = json_decode( $raw_ids, true );
		$raw_ids = is_array( $decoded ) ? $decoded : explode( ',', $raw_ids );
	}
	if ( ! is_array( $raw_ids ) ) {
		wp_send_json_error( __( 'Ungültige Reihenfolge.', 'tebuto-online-terminbuchung' ), 400 );
	}
	$ids = array_map( 'absint', $raw_ids );
	return $api->reorder_seminar_occurrences( $seminar_id, $ids );
}

/**
 * AJAX handler: Get categories for multiselect.
 *
 * @return void
 */
function tebuto_ajax_get_categories(): void {
	check_ajax_referer( 'tebuto_admin', 'nonce' );

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( __( 'Keine Berechtigung.', 'tebuto-online-terminbuchung' ), 403 );
	}

	$api = new Tebuto_API();

	if ( ! $api->is_connected() ) {
		if ( tebuto_is_session_expired() ) {
			wp_send_json_error(
				array(
					'code'    => 'session_expired',
					'message' => __( 'Deine Tebuto-Sitzung ist abgelaufen. Bitte melde dich erneut an.', 'tebuto-online-terminbuchung' ),
				),
				401
			);
		}

		wp_send_json_error( __( 'Nicht mit Tebuto verbunden.', 'tebuto-online-terminbuchung' ), 401 );
	}

	$categories = $api->get_aggregated_event_categories();

	if ( is_wp_error( $categories ) ) {
		tebuto_send_ajax_api_error( $api, $categories );
	}

	$result = array();
	if ( is_array( $categories ) ) {
		foreach ( $categories as $category ) {
			$result[] = array(
				'id'                   => $category['id'] ?? 0,
				'name'                 => $category['displayName'] ?? ( $category['name'] ?? __( 'Unbenannt', 'tebuto-online-terminbuchung' ) ),
				'color'                => $category['color'] ?? TEBUTO_COLOR_FALLBACK,
				'therapistId'          => $category['therapistId'] ?? 0,
				'therapistName'        => $category['therapistName'] ?? '',
				'isFromSubaccount'     => ! empty( $category['isFromSubaccount'] ),
				'bookingAccess'        => $category['bookingAccess'] ?? ( ! empty( $category['publicBookingEnabled'] ) ? 'everyone' : 'restricted' ),
				'publicBookingEnabled' => ! empty( $category['publicBookingEnabled'] ),
				'widgetSelectable'     => ! empty( $category['widgetSelectable'] ),
			);
		}
	}

	wp_send_json_success( $result );
}

/**
 * AJAX handler: Get events for calendar.
 *
 * @return void
 */
function tebuto_ajax_get_events(): void {
	check_ajax_referer( 'tebuto_calendar', 'nonce' );

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( __( 'Keine Berechtigung.', 'tebuto-online-terminbuchung' ), 403 );
	}

	$api = new Tebuto_API();

	if ( ! $api->is_connected() ) {
		if ( tebuto_is_session_expired() ) {
			wp_send_json_error(
				array(
					'code'    => 'session_expired',
					'message' => __( 'Deine Tebuto-Sitzung ist abgelaufen. Bitte melde dich erneut an.', 'tebuto-online-terminbuchung' ),
				),
				401
			);
		}

		wp_send_json_error( __( 'Nicht mit Tebuto verbunden.', 'tebuto-online-terminbuchung' ), 401 );
	}

	$start           = isset( $_POST['start'] ) ? sanitize_text_field( wp_unslash( $_POST['start'] ) ) : '';
	$end             = isset( $_POST['end'] ) ? sanitize_text_field( wp_unslash( $_POST['end'] ) ) : '';
	$category_filter = isset( $_POST['category'] ) ? absint( $_POST['category'] ) : 0;
	$status_filter   = isset( $_POST['status'] ) ? sanitize_text_field( wp_unslash( $_POST['status'] ) ) : '';

	if ( empty( $start ) || empty( $end ) ) {
		wp_send_json_error( __( 'Start- und Enddatum erforderlich.', 'tebuto-online-terminbuchung' ), 400 );
	}

	$events_result = $api->get_events( $start, $end );

	if ( is_wp_error( $events_result ) ) {
		tebuto_send_ajax_api_error( $api, $events_result );
	}

	$calendar_events = tebuto_transform_events_for_calendar( $events_result, $category_filter, $status_filter );

	wp_send_json_success( $calendar_events );
}

/**
 * Transform API events to FullCalendar format.
 *
 * @param array  $events_result   API events response.
 * @param int    $category_filter Category ID filter (0 = all).
 * @param string $status_filter  Status filter.
 * @return array FullCalendar events.
 */
function tebuto_transform_events_for_calendar( array $events_result, int $category_filter, string $status_filter ): array {
	$calendar_events = array();

	if ( ! empty( $events_result['rules'] ) ) {
		foreach ( $events_result['rules'] as $event ) {
			$row = tebuto_calendar_event_from_rule( $event, $category_filter, $status_filter );
			if ( $row !== null ) {
				$calendar_events[] = $row;
			}
		}
	}

	if ( ! empty( $events_result['standalone'] ) ) {
		foreach ( $events_result['standalone'] as $event ) {
			$row = tebuto_calendar_event_from_standalone( $event, $category_filter, $status_filter );
			if ( $row !== null ) {
				$calendar_events[] = $row;
			}
		}
	}

	return $calendar_events;
}

/**
 * Extract booking client display name from details.
 *
 * @param array $details Event details.
 * @return string|null
 */
function tebuto_extract_booking_client_name( array $details ): ?string {
	if ( empty( $details['booking']['client'] ) ) {
		return null;
	}

	$client = $details['booking']['client'];
	return trim( ( $client['firstName'] ?? '' ) . ' ' . ( $client['lastName'] ?? '' ) );
}

/**
 * Map a rule-based API event to a FullCalendar row, or null if filtered out.
 *
 * @param array  $event           Rule event.
 * @param int    $category_filter Category ID filter.
 * @param string $status_filter   Status filter.
 * @return array|null
 */
function tebuto_calendar_event_from_rule( array $event, int $category_filter, string $status_filter ): ?array {
	if ( $category_filter > 0 && ( $event['categoryId'] ?? 0 ) !== $category_filter ) {
		return null;
	}

	if ( $event['isSkipped'] ?? false ) {
		return null;
	}

	$status      = 'available';
	$booking_id  = null;
	$client_name = null;

	if ( ! empty( $event['details'] ) ) {
		$details     = $event['details'];
		$status      = $details['status'] ?? 'available';
		$booking_id  = $details['booking']['id'] ?? null;
		$client_name = tebuto_extract_booking_client_name( $details );
	}

	if ( ! empty( $status_filter ) ) {
		if ( $status_filter === 'available' && $status !== 'open' ) {
			return null;
		}
		if ( $status_filter !== 'available' && $status !== $status_filter ) {
			return null;
		}
	}

	$color = tebuto_get_event_color( $status, $event['color'] ?? TEBUTO_COLOR_FALLBACK );

	return array(
		'id'              => 'rule-' . ( $event['ruleId'] ?? 0 ) . '-' . strtotime( $event['start'] ),
		'title'           => $event['title'] ?? __( 'Termin', 'tebuto-online-terminbuchung' ),
		'start'           => $event['start'],
		'end'             => $event['end'],
		'backgroundColor' => $color,
		'borderColor'     => $color,
		'textColor'       => TEBUTO_COLOR_WHITE,
		'extendedProps'   => array(
			'status'       => $status === 'open' ? 'available' : $status,
			'ruleId'       => $event['ruleId'] ?? null,
			'categoryId'   => $event['categoryId'] ?? null,
			'categoryName' => $event['title'] ?? null,
			'bookingId'    => $booking_id,
			'clientName'   => $client_name,
			'location'     => $event['details']['booking']['locationSelection'] ?? null,
			'duration'     => tebuto_calculate_duration_minutes( $event['start'], $event['end'] ),
		),
	);
}

/**
 * Map a standalone API event to a FullCalendar row, or null if filtered out.
 *
 * @param array  $event           Standalone event.
 * @param int    $category_filter Category ID filter.
 * @param string $status_filter   Status filter.
 * @return array|null
 */
function tebuto_calendar_event_from_standalone( array $event, int $category_filter, string $status_filter ): ?array {
	if ( $category_filter > 0 && ( $event['categoryId'] ?? 0 ) !== $category_filter ) {
		return null;
	}

	$status      = $event['details']['status'] ?? 'booked';
	$booking_id  = $event['details']['id'] ?? null;
	$client_name = ! empty( $event['details'] ) ? tebuto_extract_booking_client_name( $event['details'] ) : null;

	if ( ! empty( $status_filter ) && $status_filter !== $status ) {
		return null;
	}

	$color = tebuto_get_event_color( $status, $event['color'] ?? TEBUTO_COLOR_FALLBACK );

	return array(
		'id'              => 'standalone-' . ( $event['id'] ?? 0 ),
		'title'           => $event['title'] ?? __( 'Termin', 'tebuto-online-terminbuchung' ),
		'start'           => $event['start'],
		'end'             => $event['end'],
		'backgroundColor' => $color,
		'borderColor'     => $color,
		'textColor'       => TEBUTO_COLOR_WHITE,
		'extendedProps'   => array(
			'status'       => $status,
			'eventId'      => $event['id'] ?? null,
			'categoryId'   => $event['categoryId'] ?? null,
			'categoryName' => $event['title'] ?? null,
			'bookingId'    => $booking_id,
			'clientName'   => $client_name,
			'location'     => $event['details']['booking']['locationSelection'] ?? null,
			'duration'     => tebuto_calculate_duration_minutes( $event['start'], $event['end'] ),
		),
	);
}

/**
 * Get event color based on status.
 *
 * @param string $status        Event status.
 * @param string $default_color Default category color.
 * @return string Color hex code.
 */
function tebuto_get_event_color( string $status, string $default_color ): string {
	switch ( $status ) {
		case 'open':
		case 'available':
			return $default_color; // Use category color for available
		case 'booked':
			return '#f0ad4e'; // Warning yellow for pending
		case 'approved':
			return '#28a745'; // Success green for confirmed
		case 'cancelled':
		case 'rejected':
		case 'outage':
			return '#dc3545'; // Danger red for cancelled
		case 'skipped':
			return '#6c757d'; // Gray for skipped
		default:
			return $default_color;
	}
}

/**
 * Calculate duration in minutes between two datetime strings.
 *
 * @param string $start Start datetime.
 * @param string $end   End datetime.
 * @return int Duration in minutes.
 */
function tebuto_calculate_duration_minutes( string $start, string $end ): int {
	$start_ts = strtotime( $start );
	$end_ts   = strtotime( $end );
	return (int) round( ( $end_ts - $start_ts ) / 60 );
}

/**
 * Verify calendar or admin AJAX nonce.
 *
 * @return void
 */
function tebuto_ajax_verify_calendar_or_admin_nonce(): void {
	$valid_nonce = false;
	if ( isset( $_POST['nonce'] ) ) {
		$nonce = sanitize_text_field( wp_unslash( $_POST['nonce'] ) );
		if ( wp_verify_nonce( $nonce, 'tebuto_calendar' ) || wp_verify_nonce( $nonce, 'tebuto_admin' ) ) {
			$valid_nonce = true;
		}
	}

	if ( ! $valid_nonce ) {
		wp_send_json_error( __( 'Ungültige Sicherheitsüberprüfung.', 'tebuto-online-terminbuchung' ), 403 );
	}
}

/**
 * AJAX handler: Perform booking action.
 *
 * @return void
 */
function tebuto_ajax_booking_action(): void {
	tebuto_ajax_verify_calendar_or_admin_nonce();

	$api = tebuto_ajax_require_api();
	if ( $api === null ) {
		return;
	}

	// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified by tebuto_ajax_verify_calendar_or_admin_nonce().
	$action     = isset( $_POST['booking_action'] ) ? sanitize_text_field( wp_unslash( $_POST['booking_action'] ) ) : '';
	$booking_id = isset( $_POST['booking_id'] ) ? absint( $_POST['booking_id'] ) : 0;
	// phpcs:enable WordPress.Security.NonceVerification.Missing

	if ( empty( $action ) || empty( $booking_id ) ) {
		wp_send_json_error( __( 'Fehlende Parameter.', 'tebuto-online-terminbuchung' ), 400 );
	}

	$result = tebuto_ajax_run_booking_action( $api, $action, $booking_id );

	if ( is_wp_error( $result ) ) {
		tebuto_send_ajax_api_error( $api, $result );
	}

	wp_send_json_success( $result );
}

/**
 * Dispatch a booking AJAX action.
 *
 * @param Tebuto_API $api        API instance.
 * @param string     $action     Action name.
 * @param int        $booking_id Booking ID.
 * @return array|WP_Error
 */
function tebuto_ajax_run_booking_action( Tebuto_API $api, string $action, int $booking_id ) {
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified by tebuto_ajax_booking_action().
	switch ( $action ) {
		case 'confirm':
			return $api->confirm_booking( $booking_id );
		case 'reject':
			$message = isset( $_POST['message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['message'] ) ) : '';
			return $api->reject_booking( $booking_id, $message );
		case 'cancel':
			$message        = isset( $_POST['message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['message'] ) ) : '';
			$bookable_again = isset( $_POST['bookable_again'] ) ? (bool) $_POST['bookable_again'] : true;
			return $api->cancel_booking( $booking_id, $message, $bookable_again );
		default:
			wp_send_json_error( __( 'Unbekannte Aktion.', 'tebuto-online-terminbuchung' ), 400 );
	}
	// phpcs:enable WordPress.Security.NonceVerification.Missing
}
