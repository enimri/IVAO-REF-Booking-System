<?php
/**
 * Downloads the logged-in pilot's bookings as an .ics calendar file.
 *
 * ?flight_id=N   one booked flight
 * ?request_id=N  one approved private slot
 * (neither)      everything
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/helpers.php';
require_once __DIR__ . '/includes/calendar.php';

require_login();
$vid = (string)(current_user()['vid'] ?? '');
$pdo = db();
$flightId = (int)($_GET['flight_id'] ?? 0);
$requestId = (int)($_GET['request_id'] ?? 0);

$event = calendar_current_event($pdo);
if ($event === null) {
	redirect_with_message(base_url('my_bookings.php'), 'error', 'The event has no date yet, so there is nothing to add to your calendar.');
}

$entries = [];

// Booked flights. Only the pilot's own bookings are ever returned.
if ($requestId === 0) {
	$sql = 'SELECT f.* FROM bookings b INNER JOIN flights f ON f.id = b.flight_id WHERE b.booked_by_vid = ?';
	$params = [$vid];
	if ($flightId > 0) {
		$sql .= ' AND f.id = ?';
		$params[] = $flightId;
	}
	$stmt = $pdo->prepare($sql);
	$stmt->execute($params);
	foreach ($stmt->fetchAll() as $row) {
		$entries[] = calendar_entry('flight', $row, $event);
	}
}

// Approved private slots
if ($flightId === 0) {
	$sql = "SELECT * FROM private_slot_requests WHERE vid = ? AND status = 'approved'";
	$params = [$vid];
	if ($requestId > 0) {
		$sql .= ' AND id = ?';
		$params[] = $requestId;
	}
	$stmt = $pdo->prepare($sql);
	$stmt->execute($params);
	foreach ($stmt->fetchAll() as $row) {
		$entries[] = calendar_entry('private', $row, $event);
	}
}

$entries = array_values(array_filter($entries));
if (empty($entries)) {
	redirect_with_message(base_url('my_bookings.php'), 'error', 'No booking found to add to your calendar.');
}

$name = count($entries) === 1 ? explode(' ', $entries[0]['summary'])[0] : 'my-bookings';
$name = preg_replace('/[^A-Za-z0-9_-]/', '', $name) ?: 'booking';

header('Content-Type: text/calendar; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $name . '.ics"');
header('Cache-Control: private, no-store');
echo calendar_build($entries);
