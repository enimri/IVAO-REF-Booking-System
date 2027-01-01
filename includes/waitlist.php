<?php
declare(strict_types=1);

/**
 * Flight waitlist: pilots queue for a slot that is already booked.
 * When the booking is cancelled, the first pilot in line gets the slot
 * automatically and is emailed.
 *
 * Requires config.php and includes/email.php to be loaded first.
 */

/**
 * Create the waitlist table if it does not exist yet (once per request).
 */
function ensure_waitlist_table(PDO $pdo): void {
	static $done = false;
	if ($done) { return; }
	$pdo->exec("CREATE TABLE IF NOT EXISTS flight_waitlist (
		id INT AUTO_INCREMENT PRIMARY KEY,
		flight_id INT NOT NULL,
		vid VARCHAR(10) NOT NULL,
		created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
		UNIQUE KEY uniq_waitlist (flight_id, vid),
		KEY idx_waitlist_vid (vid),
		CONSTRAINT fk_waitlist_flight FOREIGN KEY (flight_id) REFERENCES flights (id) ON DELETE CASCADE
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
	$done = true;
}

/**
 * Add a pilot to a flight's waitlist. Returns true if added, false if already on it.
 */
function waitlist_join(PDO $pdo, int $flightId, string $vid): bool {
	ensure_waitlist_table($pdo);
	$stmt = $pdo->prepare('INSERT IGNORE INTO flight_waitlist (flight_id, vid) VALUES (?, ?)');
	$stmt->execute([$flightId, $vid]);
	return $stmt->rowCount() > 0;
}

/**
 * Remove a pilot from a flight's waitlist. Returns true if they were on it.
 */
function waitlist_leave(PDO $pdo, int $flightId, string $vid): bool {
	ensure_waitlist_table($pdo);
	$stmt = $pdo->prepare('DELETE FROM flight_waitlist WHERE flight_id = ? AND vid = ?');
	$stmt->execute([$flightId, $vid]);
	return $stmt->rowCount() > 0;
}

/**
 * Waitlist size per flight, keyed by flight_id.
 *
 * @return array<int,int>
 */
function waitlist_counts(PDO $pdo): array {
	ensure_waitlist_table($pdo);
	$out = [];
	foreach ($pdo->query('SELECT flight_id, COUNT(*) AS n FROM flight_waitlist GROUP BY flight_id') as $row) {
		$out[(int)$row['flight_id']] = (int)$row['n'];
	}
	return $out;
}

/**
 * A pilot's place in line per flight (1 = next), keyed by flight_id.
 *
 * @return array<int,int>
 */
function waitlist_positions_for_user(PDO $pdo, string $vid): array {
	ensure_waitlist_table($pdo);
	$stmt = $pdo->prepare('
		SELECT w.flight_id,
			(SELECT COUNT(*) FROM flight_waitlist w2
			 WHERE w2.flight_id = w.flight_id
			   AND (w2.created_at < w.created_at OR (w2.created_at = w.created_at AND w2.id <= w.id))) AS position
		FROM flight_waitlist w
		WHERE w.vid = ?');
	$stmt->execute([$vid]);
	$out = [];
	foreach ($stmt->fetchAll() as $row) {
		$out[(int)$row['flight_id']] = (int)$row['position'];
	}
	return $out;
}

/**
 * If the flight has no booking, give it to the first pilot on its waitlist
 * and email them. Returns the promoted pilot's VID, or null if nobody was.
 */
function waitlist_promote_next(PDO $pdo, int $flightId): ?string {
	ensure_waitlist_table($pdo);

	$pdo->beginTransaction();
	try {
		// Lock the flight row so two cancellations can't promote at once
		$stmt = $pdo->prepare('SELECT * FROM flights WHERE id = ? FOR UPDATE');
		$stmt->execute([$flightId]);
		$flight = $stmt->fetch();
		if (!$flight) { $pdo->rollBack(); return null; }

		$stmt = $pdo->prepare('SELECT id FROM bookings WHERE flight_id = ?');
		$stmt->execute([$flightId]);
		if ($stmt->fetch()) { $pdo->rollBack(); return null; }

		$stmt = $pdo->prepare('SELECT id, vid FROM flight_waitlist WHERE flight_id = ? ORDER BY created_at ASC, id ASC LIMIT 1');
		$stmt->execute([$flightId]);
		$next = $stmt->fetch();
		if (!$next) { $pdo->rollBack(); return null; }

		$pdo->prepare('INSERT INTO bookings (flight_id, booked_by_vid) VALUES (?, ?)')->execute([$flightId, $next['vid']]);
		$pdo->prepare('DELETE FROM flight_waitlist WHERE id = ?')->execute([$next['id']]);
		$pdo->commit();
	} catch (Throwable $e) {
		if ($pdo->inTransaction()) { $pdo->rollBack(); }
		error_log('Waitlist promotion failed for flight ' . $flightId . ': ' . $e->getMessage());
		return null;
	}

	$stmt = $pdo->prepare('SELECT vid, name, email FROM users WHERE vid = ?');
	$stmt->execute([$next['vid']]);
	$promoted = $stmt->fetch();
	if ($promoted) {
		send_waitlist_promotion_email($promoted, $flight);
	}
	return (string)$next['vid'];
}
