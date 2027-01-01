<?php
declare(strict_types=1);

/**
 * Calendar (.ics) export helpers.
 *
 * Flights only store a departure time (HH:MM, UTC), so the date is worked
 * out from the current event.
 */

/** Length of the calendar block. Flights have no arrival time to use instead. */
const CALENDAR_BLOCK_MINUTES = 60;

/** How long before departure the reminder goes off. */
const CALENDAR_REMINDER_MINUTES = 60;

/**
 * Get the current event, or null if there is none with valid dates.
 */
function calendar_current_event(PDO $pdo): ?array {
	$event = $pdo->query('SELECT title, start_zulu, end_zulu FROM events ORDER BY id DESC LIMIT 1')->fetch();
	if (!$event || (int)substr((string)$event['start_zulu'], 0, 4) === 0 || (int)substr((string)$event['end_zulu'], 0, 4) === 0) {
		return null;
	}
	return $event;
}

/**
 * Work out the full departure date and time (UTC) for an HH:MM time.
 *
 * Tries each day from the day before the event to the day it ends, and picks
 * the departure inside the event window, or else the one closest to it. This
 * handles events that cross midnight and arrivals that leave before the start.
 */
function calendar_departure(string $timeZulu, array $event): ?DateTimeImmutable {
	if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $timeZulu, $m)) {
		return null;
	}
	$utc = new DateTimeZone('UTC');
	$start = new DateTimeImmutable((string)$event['start_zulu'], $utc);
	$end = new DateTimeImmutable((string)$event['end_zulu'], $utc);
	if ($end < $start) {
		$end = $start;
	}

	$best = null;
	$bestDistance = PHP_INT_MAX;
	$day = $start->modify('-1 day')->setTime((int)$m[1], (int)$m[2]);
	$lastDay = $end->setTime(23, 59, 59);
	for (; $day <= $lastDay; $day = $day->modify('+1 day')) {
		$distance = max(0, $start->getTimestamp() - $day->getTimestamp(), $day->getTimestamp() - $end->getTimestamp());
		if ($distance < $bestDistance) {
			$best = $day;
			$bestDistance = $distance;
		}
		if ($distance === 0) {
			break;
		}
	}
	return $best;
}

/**
 * Escape a text value for use in an .ics file.
 */
function calendar_escape(string $text): string {
	$text = str_replace(["\r\n", "\r"], "\n", $text);
	return str_replace(['\\', ';', ',', "\n"], ['\\\\', '\\;', '\\,', '\\n'], $text);
}

/**
 * Wrap a line at 75 bytes, as the format requires, without splitting characters.
 */
function calendar_fold(string $line): string {
	$chars = preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY);
	if ($chars === false) {
		$chars = str_split($line); // Not valid UTF-8
	}
	$out = '';
	$length = 0;
	foreach ($chars as $char) {
		if ($length + strlen($char) > 75) {
			$out .= "\r\n ";
			$length = 1;
		}
		$out .= $char;
		$length += strlen($char);
	}
	return $out;
}

/**
 * Build an .ics file.
 *
 * @param array $entries Each has 'uid', 'start' (DateTimeImmutable, UTC), 'summary', 'location' and 'description'
 */
function calendar_build(array $entries): string {
	$lines = [
		'BEGIN:VCALENDAR',
		'VERSION:2.0',
		'PRODID:-//IVAO REF Booking System//Bookings//EN',
		'CALSCALE:GREGORIAN',
		'METHOD:PUBLISH',
	];
	foreach ($entries as $entry) {
		$end = $entry['start']->modify('+' . CALENDAR_BLOCK_MINUTES . ' minutes');
		array_push(
			$lines,
			'BEGIN:VEVENT',
			'UID:' . $entry['uid'],
			'DTSTAMP:' . gmdate('Ymd\THis\Z'),
			'DTSTART:' . $entry['start']->format('Ymd\THis\Z'),
			'DTEND:' . $end->format('Ymd\THis\Z'),
			'SUMMARY:' . calendar_escape($entry['summary']),
			'LOCATION:' . calendar_escape($entry['location']),
			'DESCRIPTION:' . calendar_escape($entry['description']),
			'BEGIN:VALARM',
			'ACTION:DISPLAY',
			'DESCRIPTION:' . calendar_escape('Departure soon: ' . $entry['summary']),
			'TRIGGER:-PT' . CALENDAR_REMINDER_MINUTES . 'M',
			'END:VALARM',
			'END:VEVENT'
		);
	}
	$lines[] = 'END:VCALENDAR';
	return implode("\r\n", array_map('calendar_fold', $lines)) . "\r\n";
}

/**
 * Turn a booked flight or an approved private slot request into a calendar entry.
 * Returns null if its departure time is not valid.
 */
function calendar_entry(string $uidPrefix, array $row, array $event): ?array {
	$start = calendar_departure((string)$row['departure_time_zulu'], $event);
	if ($start === null) {
		return null;
	}
	$details = [
		'Event' => $event['title'] ?? '',
		'Flight' => $row['flight_number'],
		'Airline' => $row['airline_name'] ?? '',
		'Aircraft' => $row['aircraft'] ?? $row['aircraft_type'] ?? '',
		'Departure' => $row['origin_icao'] . ' at ' . $row['departure_time_zulu'] . ' UTC',
		'Destination' => $row['destination_icao'],
		'Gate' => $row['gate'] ?? '',
		'Route' => $row['route'] ?? '',
	];
	$description = '';
	foreach ($details as $label => $value) {
		if (trim((string)$value) !== '') {
			$description .= $label . ': ' . trim((string)$value) . "\n";
		}
	}
	$description .= 'The end time is a placeholder, not the arrival time.' . "\n" . base_url('my_bookings.php');

	return [
		'uid' => $uidPrefix . '-' . (int)$row['id'] . '@ivao-ref-booking',
		'start' => $start,
		'summary' => $row['flight_number'] . ' ' . $row['origin_icao'] . '-' . $row['destination_icao'],
		'location' => (string)$row['origin_icao'],
		'description' => $description,
	];
}
