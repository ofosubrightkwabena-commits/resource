<?php
    require_once __DIR__ . '/../db_connect/config.php';
    require_once __DIR__ . '/../includes/policy.php';
    require_once __DIR__ . '/../../shared/halls.php';

    // A booking rule was broken; the message is safe to show to the rep.
    class BookingError extends RuntimeException{
        public function __construct(string $message, public readonly int $status = 422){
            parent::__construct($message);
        }
    }

    /**
     * Rep bookings. The rules live in backend/shared/booking_rules.php and are the
     * same ones the admin portal uses:
     *   - today only, from BOOKINGS_OPEN_AT; at most MAX_BOOKINGS_PER_DAY per rep; hall free in the timetables
     *   - a period can be booked until BOOKING_CLOSES_AFTER_MINUTES after it starts
     *   - "Start lecture" from START_OPENS_BEFORE_MINUTES before the start until the end
     *   - not started OVERDUE_AFTER_MINUTES after the start: an admin may revoke it
     * Stored statuses: booked, activated (started), revoked (by an admin), cancelled (by the rep).
     */
    class Bookings{
        private const ACTIVE = "('booked','activated')";

        // Books a free hall for one period today, for the course the rep typed. Returns the new booking.
        public static function create(int $repId, int $hallId, int $periodId, string $courseCode, string $courseTitle, ?string $purpose): array {
            $conn = db();
            $today = today();
            $weekday = today_weekday();

            $termId = current_term_id();
            if ($termId === null) {
                throw new BookingError("There is no active semester, so halls can't be booked right now.", 409);
            }

            if (now_time() < BOOKINGS_OPEN_AT . ':00') {
                throw new BookingError("Bookings for today open at " . BOOKINGS_OPEN_AT . ".", 409);
            }

            $period = self::period($periodId);
            if ($period['start_time'] < earliest_bookable_start()) {
                throw new BookingError(
                    "Too late to book {$period['label']}: a period can be booked until "
                    . BOOKING_CLOSES_AFTER_MINUTES . " minutes after it starts."
                );
            }

            $conn->begin_transaction();
            try {
                // Lock the rep's row so two parallel requests can't both pass the daily limit.
                $stmt = $conn->prepare("SELECT id FROM course_reps WHERE id = ? FOR UPDATE");
                $stmt->bind_param("i", $repId);
                $stmt->execute();
                $stmt->get_result()->free(); // read the result, or mysqli is "out of sync"

                // The slot must be free in the timetables and the hall open (not restricted).
                // FOR SHARE: a free-hall rebuild (new timetable, hall restricted...) waits
                // for this booking, or this booking waits for the rebuild and sees its result.
                $stmt = $conn->prepare(
                    "SELECT f.id FROM hall_free_slots f
                     JOIN halls  h  ON h.id = f.hall_id
                     JOIN blocks bl ON bl.id = h.block_id
                     WHERE f.term_id = ? AND f.hall_id = ? AND f.day_of_week = ? AND f.period_id = ?
                       AND " . HALL_IS_OPEN_SQL . "
                     FOR SHARE OF f"
                );
                $stmt->bind_param("iiii", $termId, $hallId, $weekday, $periodId);
                $stmt->execute();
                if ($stmt->get_result()->num_rows === 0) {
                    throw new BookingError("That hall has a scheduled lecture in {$period['label']} today, isn't open for booking, or doesn't exist.", 409);
                }

                $stmt = $conn->prepare(
                    "SELECT COUNT(*) AS n FROM bookings
                     WHERE rep_id = ? AND booking_date = ? AND status IN " . self::ACTIVE
                );
                $stmt->bind_param("is", $repId, $today);
                $stmt->execute();
                if ((int)$stmt->get_result()->fetch_assoc()['n'] >= MAX_BOOKINGS_PER_DAY) {
                    throw new BookingError("You already have " . MAX_BOOKINGS_PER_DAY . " bookings today, which is the daily maximum.", 409);
                }

                $stmt = $conn->prepare(
                    "INSERT INTO bookings (rep_id, hall_id, period_id, booking_date, course_code, course_title, purpose)
                     VALUES (?, ?, ?, ?, ?, ?, ?)"
                );
                $stmt->bind_param("iiissss", $repId, $hallId, $periodId, $today, $courseCode, $courseTitle, $purpose);
                try {
                    $stmt->execute();
                } catch (mysqli_sql_exception $e) {
                    if ($e->getCode() === 1062) { // uq_booking_active_slot
                        throw new BookingError("Someone else has just booked that hall for {$period['label']}.", 409);
                    }
                    throw $e;
                }
                $bookingId = $conn->insert_id;

                $opens = shift_time($period['start_time'], -START_OPENS_BEFORE_MINUTES);
                $overdue = shift_time($period['start_time'], OVERDUE_AFTER_MINUTES);
                self::notify($repId, $bookingId, 'booking_created', 'Booking created',
                    "Press Start lecture from {$opens} when your class begins. If it hasn't started by {$overdue}, "
                    . "an administrator may release the hall.");

                $conn->commit();
            } catch (Throwable $e) {
                $conn->rollback();
                throw $e;
            }

            return self::find($repId, $bookingId);
        }

        // "Start lecture": the rep confirms the class is happening in the hall.
        public static function start(int $repId, int $bookingId): array {
            $conn = db();
            $conn->begin_transaction();
            try {
                $booking = self::lockOwn($repId, $bookingId);
                if ($booking['status'] === 'activated') {
                    $conn->commit();
                    return self::find($repId, $bookingId); // already started
                }
                if ($booking['status'] === 'revoked') {
                    throw new BookingError("An administrator released this hall because the lecture hadn't started in time.", 409);
                }
                if ($booking['status'] !== 'booked') {
                    throw new BookingError("This booking was {$booking['status']} and can't be started.", 409);
                }
                if (!booking_can_start($booking['status'], $booking['booking_date'], $booking['start_time'], $booking['end_time'])) {
                    $t = booking_times($booking['booking_date'], $booking['start_time'], $booking['end_time']);
                    throw new BookingError(
                        campus_now() < $t['opens']
                            ? "You can start this lecture from " . $t['opens']->format('H:i') . "."
                            : "This period has already ended.",
                        409
                    );
                }

                $stmt = $conn->prepare("UPDATE bookings SET status = 'activated', activated_at = NOW() WHERE id = ? AND status = 'booked'");
                $stmt->bind_param("i", $bookingId);
                $stmt->execute();

                self::notify($repId, $bookingId, 'booking_started', 'Lecture started',
                    "{$booking['hall_name']} is in use for {$booking['label']} until " . substr($booking['end_time'], 0, 5) . ".");
                $conn->commit();
            } catch (Throwable $e) {
                $conn->rollback();
                throw $e;
            }
            return self::find($repId, $bookingId);
        }

        // Cancels a booking that hasn't been started; the slot becomes free again.
        public static function cancel(int $repId, int $bookingId): array {
            $conn = db();
            $conn->begin_transaction();
            try {
                $booking = self::lockOwn($repId, $bookingId);
                if ($booking['status'] === 'activated') {
                    throw new BookingError("This lecture has already started and can't be cancelled.", 409);
                }
                if ($booking['status'] !== 'booked') {
                    throw new BookingError("This booking is already {$booking['status']}.", 409);
                }
                $t = booking_times($booking['booking_date'], $booking['start_time'], $booking['end_time']);
                if (campus_now() >= $t['end']) {
                    throw new BookingError("This period has already ended.", 409);
                }

                $stmt = $conn->prepare("UPDATE bookings SET status = 'cancelled', cancelled_at = NOW() WHERE id = ?");
                $stmt->bind_param("i", $bookingId);
                $stmt->execute();

                $stmt = $conn->prepare(
                    "UPDATE equipment_requests SET status = 'rejected', notes = 'Booking cancelled'
                     WHERE booking_id = ? AND status IN ('pending','approved')"
                );
                $stmt->bind_param("i", $bookingId);
                $stmt->execute();
                $withdrawn = $stmt->affected_rows;

                $message = "You cancelled your booking of {$booking['hall_name']} ({$booking['block_name']}) for {$booking['label']} ("
                    . substr($booking['start_time'], 0, 5) . "). The hall is free for others to book.";
                if ($withdrawn > 0) {
                    $message .= " Your equipment " . ($withdrawn === 1 ? "request was" : "requests were") . " withdrawn.";
                }
                self::notify($repId, $bookingId, 'booking_cancelled', 'Booking cancelled', $message);

                $conn->commit();
            } catch (Throwable $e) {
                $conn->rollback();
                throw $e;
            }
            return self::find($repId, $bookingId);
        }

        // The rep's bookings, newest first, each with its equipment requests.
        public static function listForRep(int $repId, int $limit = 100): array {
            $stmt = db()->prepare(self::selectSql() . " WHERE b.rep_id = ? ORDER BY b.booking_date DESC, p.start_time DESC LIMIT ?");
            $stmt->bind_param("ii", $repId, $limit);
            $stmt->execute();
            $bookings = array_map([self::class, 'shape'], $stmt->get_result()->fetch_all(MYSQLI_ASSOC));

            $requests = self::equipmentFor(array_column($bookings, 'id'));
            foreach ($bookings as &$booking) {
                $booking['equipment_requests'] = $requests[$booking['id']] ?? [];
            }
            unset($booking);
            return $bookings;
        }

        // Equipment requests grouped by booking id.
        private static function equipmentFor(array $bookingIds): array {
            if (!$bookingIds) {
                return [];
            }
            $marks = implode(',', array_fill(0, count($bookingIds), '?'));
            $stmt = db()->prepare(
                "SELECT r.id, r.booking_id, t.name AS type, r.quantity, r.status, r.notes, r.created_at
                 FROM equipment_requests r JOIN equipment_types t ON t.id = r.type_id
                 WHERE r.booking_id IN ($marks)
                 ORDER BY r.created_at, r.id"
            );
            $stmt->bind_param(str_repeat('i', count($bookingIds)), ...$bookingIds);
            $stmt->execute();
            $grouped = [];
            foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
                $grouped[(int)$r['booking_id']][] = [
                    "id"         => (int)$r['id'],
                    "type"       => $r['type'],
                    "quantity"   => (int)$r['quantity'],
                    "status"     => $r['status'],     // pending | approved | rejected | fulfilled | returned
                    "notes"      => $r['notes'],
                    "created_at" => $r['created_at'],
                ];
            }
            return $grouped;
        }

        // Withdraws an equipment request the admin hasn't handled yet (deletes it).
        public static function withdrawEquipment(int $repId, int $requestId): void {
            $stmt = db()->prepare(
                "SELECT r.status FROM equipment_requests r JOIN bookings b ON b.id = r.booking_id
                 WHERE r.id = ? AND b.rep_id = ?"
            );
            $stmt->bind_param("ii", $requestId, $repId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            if (!$row) {
                throw new BookingError("Equipment request not found.", 404);
            }
            if ($row['status'] !== 'pending') {
                throw new BookingError("This request has already been {$row['status']} by an administrator, so it can't be withdrawn.", 409);
            }
            // status = 'pending' in WHERE: if an admin handles it at this moment, nothing is deleted.
            $stmt = db()->prepare("DELETE FROM equipment_requests WHERE id = ? AND status = 'pending'");
            $stmt->bind_param("i", $requestId);
            $stmt->execute();
            if ($stmt->affected_rows !== 1) {
                throw new BookingError("This request was just handled by an administrator. Refresh the page.", 409);
            }
        }

        public static function find(int $repId, int $bookingId): array {
            $stmt = db()->prepare(self::selectSql() . " WHERE b.rep_id = ? AND b.id = ?");
            $stmt->bind_param("ii", $repId, $bookingId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            if (!$row) {
                throw new BookingError("Booking not found.", 404);
            }
            return self::shape($row);
        }

        // Data for the Dashboard, in the shape documented in Dashboard.jsx.
        public static function dashboard(int $repId, int $vacantSpaces): array {
            $today = today();
            $now = now_time();
            $stmt = db()->prepare(
                self::selectSql() . "
                 WHERE b.rep_id = ? AND b.booking_date = ? AND b.status IN " . self::ACTIVE . "
                   AND p.end_time > ?
                 ORDER BY p.start_time"
            );
            $stmt->bind_param("iss", $repId, $today, $now);
            $stmt->execute();
            $upcoming = array_map([self::class, 'shape'], $stmt->get_result()->fetch_all(MYSQLI_ASSOC));

            $current = null;
            if ($upcoming) {
                $first = $upcoming[0];
                $nowTs = time();
                $startTs = strtotime("$today {$first['start_time']}");
                $endTs = strtotime("$today {$first['end_time']}");
                $current = $first + [
                    "minutes_until_start" => $startTs > $nowTs ? (int)ceil(($startTs - $nowTs) / 60) : null,
                    "minutes_remaining"   => (int)ceil(($endTs - $nowTs) / 60),
                ];
            }

            return [
                "statistics" => [
                    "upcoming_today" => count($upcoming),
                    "vacant_spaces"  => $vacantSpaces,
                ],
                "current_booking"   => $current,
                "upcoming_schedule" => $upcoming,
            ];
        }

        // Asks for equipment (projector, mic, ...) for one of the rep's active bookings.
        public static function requestEquipment(int $repId, int $bookingId, int $typeId, int $quantity, ?string $notes): array {
            $conn = db();
            $booking = self::find($repId, $bookingId);
            if (!in_array($booking['status'], ['BOOKED', 'ACTIVATED'], true) || $booking['booking_date'] !== today()
                || in_array($booking['display_status'], ['completed', 'no_show'], true)) {
                throw new BookingError("Equipment can only be requested for an active booking today.", 409);
            }
            if ($quantity < 1 || $quantity > 10) {
                throw new BookingError("Quantity must be between 1 and 10.");
            }

            $stmt = $conn->prepare("SELECT name FROM equipment_types WHERE id = ?");
            $stmt->bind_param("i", $typeId);
            $stmt->execute();
            $type = $stmt->get_result()->fetch_assoc();
            if (!$type) {
                throw new BookingError("Unknown equipment type.");
            }

            // One open request per equipment type and booking: change the quantity by withdrawing and asking again.
            $stmt = $conn->prepare(
                "SELECT 1 FROM equipment_requests WHERE booking_id = ? AND type_id = ? AND status IN ('pending','approved')"
            );
            $stmt->bind_param("ii", $bookingId, $typeId);
            $stmt->execute();
            if ($stmt->get_result()->num_rows > 0) {
                throw new BookingError("You already have an open request for a {$type['name']} for this booking.", 409);
            }

            $stmt = $conn->prepare("INSERT INTO equipment_requests (booking_id, type_id, quantity, notes) VALUES (?, ?, ?, ?)");
            $stmt->bind_param("iiis", $bookingId, $typeId, $quantity, $notes);
            $stmt->execute();

            return [
                "id"         => $conn->insert_id,
                "booking_id" => $bookingId,
                "type"       => $type['name'],
                "quantity"   => $quantity,
                "status"     => "pending",
                "notes"      => $notes,
            ];
        }

        // ------------------------------------------------------------------

        private static function period(int $periodId): array {
            $stmt = db()->prepare("SELECT id, label, start_time, end_time FROM periods WHERE id = ? AND is_active = 1");
            $stmt->bind_param("i", $periodId);
            $stmt->execute();
            $period = $stmt->get_result()->fetch_assoc();
            if (!$period) {
                throw new BookingError("Unknown period.");
            }
            return $period;
        }

        // Locks one of the rep's bookings for update (call inside a transaction).
        private static function lockOwn(int $repId, int $bookingId): array {
            $stmt = db()->prepare(
                "SELECT b.id, b.status, b.booking_date, p.label, p.start_time, p.end_time,
                        h.name AS hall_name, bl.name AS block_name
                 FROM bookings b
                 JOIN periods p  ON p.id = b.period_id
                 JOIN halls   h  ON h.id = b.hall_id
                 JOIN blocks  bl ON bl.id = h.block_id
                 WHERE b.id = ? AND b.rep_id = ?
                 FOR UPDATE OF b"
            );
            $stmt->bind_param("ii", $bookingId, $repId);
            $stmt->execute();
            $booking = $stmt->get_result()->fetch_assoc();
            if (!$booking) {
                throw new BookingError("Booking not found.", 404);
            }
            return $booking;
        }

        private static function notify(int $repId, int $bookingId, string $type, string $title, string $message): void {
            $stmt = db()->prepare("INSERT INTO notifications (rep_id, booking_id, type, title, message) VALUES (?, ?, ?, ?, ?)");
            $stmt->bind_param("iisss", $repId, $bookingId, $type, $title, $message);
            $stmt->execute();
        }

        private static function selectSql(): string {
            return "SELECT b.id, b.booking_date, b.status, b.purpose, b.created_at, b.activated_at,
                           h.id AS hall_id, h.name AS hall_name, bl.name AS block_name,
                           p.id AS period_id, p.label AS period_label, p.start_time, p.end_time,
                           b.course_code, b.course_title
                    FROM bookings b
                    JOIN halls   h  ON h.id = b.hall_id
                    JOIN blocks  bl ON bl.id = h.block_id
                    JOIN periods p  ON p.id = b.period_id";
        }

        private static function shape(array $row): array {
            $t = booking_times($row['booking_date'], $row['start_time'], $row['end_time']);
            return [
                "id"               => (int)$row['id'],
                "booking_date"     => $row['booking_date'],
                "status"           => strtoupper($row['status']),
                // scheduled | pending_activation | overdue | no_show | in_session | completed | revoked | cancelled
                "display_status"   => booking_display_status($row['status'], $row['booking_date'], $row['start_time'], $row['end_time']),
                "can_start"        => booking_can_start($row['status'], $row['booking_date'], $row['start_time'], $row['end_time']),
                "start_opens_at"   => $t['opens']->format('H:i'),
                "overdue_at"       => $t['overdue']->format('H:i'),
                "hall_id"          => (int)$row['hall_id'],
                "hall_name"        => $row['hall_name'],
                "block_name"       => $row['block_name'],
                "period_id"        => (int)$row['period_id'],
                "period_label"     => $row['period_label'],
                "start_time"       => substr($row['start_time'], 0, 5),
                "end_time"         => substr($row['end_time'], 0, 5),
                "duration_minutes" => (int)((strtotime($row['end_time']) - strtotime($row['start_time'])) / 60),
                "course_code"      => $row['course_code'],
                "course_title"     => $row['course_title'],
                "lecturer_name"    => null, // not stored on bookings
                "purpose"          => $row['purpose'],
                "created_at"       => $row['created_at'],
                "activated_at"     => $row['activated_at'],
            ];
        }
    }
?>
