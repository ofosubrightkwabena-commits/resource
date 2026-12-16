<?php
    require_once __DIR__ . '/../db_connect/config.php';
    require_once __DIR__ . '/../includes/policy.php';

    // A booking rule was broken; the message is safe to show to the rep.
    class BookingError extends RuntimeException{
        public function __construct(string $message, public readonly int $status = 422){
            parent::__construct($message);
        }
    }

    class Bookings{
        private const ACTIVE = "('pending','confirmed')";

        /**
         * Releases pending bookings that were not confirmed CONFIRM_LEAD_MINUTES
         * before their period starts, and notifies the reps. Runs at the start of
         * every booking request, so no cron job or MySQL event is needed.
         */
        public static function expireStale(): void {
            $conn = db();
            $today = today();
            $cutoff = confirm_cutoff_time();

            $conn->begin_transaction();
            try {
                $stmt = $conn->prepare(
                    "SELECT b.id FROM bookings b JOIN periods p ON p.id = b.period_id
                     WHERE b.status = 'pending'
                       AND (b.booking_date < ? OR (b.booking_date = ? AND p.start_time < ?))
                     FOR UPDATE"
                );
                $stmt->bind_param("sss", $today, $today, $cutoff);
                $stmt->execute();
                $ids = array_map('intval', array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'id'));

                if ($ids) {
                    $in = implode(',', $ids); // integers only
                    $conn->query(
                        "INSERT INTO notifications (rep_id, booking_id, type, title, message)
                         SELECT b.rep_id, b.id, 'booking_expired', 'Booking released',
                                CONCAT('Your booking of ', h.hall_code, ' for ', p.label, ' (',
                                       TIME_FORMAT(p.start_time, '%H:%i'), ') was not confirmed ',
                                       '" . CONFIRM_LEAD_MINUTES . " minutes before the start, so the hall was released.')
                         FROM bookings b
                         JOIN halls h ON h.id = b.hall_id
                         JOIN periods p ON p.id = b.period_id
                         WHERE b.id IN ($in)"
                    );
                    $conn->query("UPDATE bookings SET status = 'expired' WHERE id IN ($in)");
                }
                $conn->commit();
            } catch (Throwable $e) {
                $conn->rollback();
                throw $e;
            }
        }

        // Books a free hall for one period today. Returns the new booking.
        public static function create(int $repId, int $hallId, int $periodId, ?int $courseId, ?string $purpose): array {
            $conn = db();
            $today = today();
            $weekday = today_weekday();

            $termId = current_term_id();
            if ($termId === null) {
                throw new BookingError("There is no active semester, so halls can't be booked right now.", 409);
            }

            $period = self::period($periodId);
            if ($period['start_time'] < confirm_cutoff_time()) {
                throw new BookingError(
                    "Too late to book {$period['label']}: halls must be booked and confirmed at least "
                    . CONFIRM_LEAD_MINUTES . " minutes before the period starts."
                );
            }

            $stmt = $conn->prepare(
                "SELECT 1 FROM hall_free_slots f JOIN halls h ON h.id = f.hall_id AND h.is_active = 1
                 WHERE f.term_id = ? AND f.hall_id = ? AND f.day_of_week = ? AND f.period_id = ?"
            );
            $stmt->bind_param("iiii", $termId, $hallId, $weekday, $periodId);
            $stmt->execute();
            if ($stmt->get_result()->num_rows === 0) {
                throw new BookingError("That hall has a scheduled lecture in {$period['label']} today, or doesn't exist.", 409);
            }

            if ($courseId !== null) {
                $stmt = $conn->prepare("SELECT 1 FROM courses WHERE id = ?");
                $stmt->bind_param("i", $courseId);
                $stmt->execute();
                if ($stmt->get_result()->num_rows === 0) {
                    throw new BookingError("Unknown course.");
                }
            }

            $conn->begin_transaction();
            try {
                // Lock the rep's row so two parallel requests can't both pass the daily limit.
                $stmt = $conn->prepare("SELECT id FROM course_reps WHERE id = ? FOR UPDATE");
                $stmt->bind_param("i", $repId);
                $stmt->execute();
                $stmt->get_result()->free(); // read the result, or mysqli is "out of sync"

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
                    "INSERT INTO bookings (rep_id, hall_id, period_id, booking_date, course_id, purpose)
                     VALUES (?, ?, ?, ?, ?, ?)"
                );
                $stmt->bind_param("iiisis", $repId, $hallId, $periodId, $today, $courseId, $purpose);
                try {
                    $stmt->execute();
                } catch (mysqli_sql_exception $e) {
                    if ($e->getCode() === 1062) { // uq_booking_active_slot
                        throw new BookingError("Someone else has just booked that hall for {$period['label']}.", 409);
                    }
                    throw $e;
                }
                $bookingId = $conn->insert_id;

                self::notify($repId, $bookingId, 'booking_created', 'Booking created',
                    "Confirm your booking by " . confirm_by($period['start_time']) . " or the hall will be released.");

                $conn->commit();
            } catch (Throwable $e) {
                $conn->rollback();
                throw $e;
            }

            return self::find($repId, $bookingId);
        }

        // The rep confirms they will use the hall (the 45-minute sign-off).
        public static function confirm(int $repId, int $bookingId): array {
            $conn = db();
            $conn->begin_transaction();
            try {
                $booking = self::lockOwn($repId, $bookingId);
                if ($booking['status'] === 'confirmed') {
                    $conn->commit();
                    return self::find($repId, $bookingId);
                }
                if ($booking['status'] !== 'pending') {
                    throw new BookingError("This booking is {$booking['status']} and can't be confirmed.", 409);
                }
                // expireStale() already ran, so a pending booking here is still in time.
                $stmt = $conn->prepare("UPDATE bookings SET status = 'confirmed', confirmed_at = NOW() WHERE id = ?");
                $stmt->bind_param("i", $bookingId);
                $stmt->execute();

                self::notify($repId, $bookingId, 'booking_confirmed', 'Booking confirmed',
                    "{$booking['hall_code']} is yours for {$booking['label']} today.");
                $conn->commit();
            } catch (Throwable $e) {
                $conn->rollback();
                throw $e;
            }
            return self::find($repId, $bookingId);
        }

        // Cancels a booking that hasn't started yet; the slot becomes free again.
        public static function cancel(int $repId, int $bookingId): array {
            $conn = db();
            $conn->begin_transaction();
            try {
                $booking = self::lockOwn($repId, $bookingId);
                if (!in_array($booking['status'], ['pending', 'confirmed'], true)) {
                    throw new BookingError("This booking is already {$booking['status']}.", 409);
                }
                if ($booking['booking_date'] < today()
                    || ($booking['booking_date'] === today() && $booking['start_time'] <= now_time())) {
                    throw new BookingError("This session has already started and can't be cancelled.", 409);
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

                $message = "You cancelled your booking of {$booking['hall_code']} for {$booking['label']} ("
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

        // The rep's bookings, newest first.
        public static function listForRep(int $repId, int $limit = 50): array {
            $stmt = db()->prepare(self::selectSql() . " WHERE b.rep_id = ? ORDER BY b.booking_date DESC, p.start_time DESC LIMIT ?");
            $stmt->bind_param("ii", $repId, $limit);
            $stmt->execute();
            return array_map([self::class, 'shape'], $stmt->get_result()->fetch_all(MYSQLI_ASSOC));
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
            if (!in_array($booking['status'], ['PENDING', 'CONFIRMED'], true) || $booking['booking_date'] !== today()) {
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
                "SELECT b.id, b.status, b.booking_date, p.label, p.start_time, h.hall_code
                 FROM bookings b
                 JOIN periods p ON p.id = b.period_id
                 JOIN halls   h ON h.id = b.hall_id
                 WHERE b.id = ? AND b.rep_id = ?
                 FOR UPDATE"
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
            return "SELECT b.id, b.booking_date, b.status, b.purpose, b.created_at, b.confirmed_at,
                           h.id AS hall_id, h.hall_code, h.name AS hall_name, h.capacity,
                           p.id AS period_id, p.label AS period_label, p.start_time, p.end_time,
                           c.course_code, c.course_title
                    FROM bookings b
                    JOIN halls   h ON h.id = b.hall_id
                    JOIN periods p ON p.id = b.period_id
                    LEFT JOIN courses c ON c.id = b.course_id";
        }

        private static function shape(array $row): array {
            $start = substr($row['start_time'], 0, 5);
            $end = substr($row['end_time'], 0, 5);
            return [
                "id"               => (int)$row['id'],
                "booking_date"     => $row['booking_date'],
                "status"           => strtoupper($row['status']),
                "hall_id"          => (int)$row['hall_id'],
                "hall_code"        => $row['hall_code'],
                "hall_name"        => $row['hall_name'],
                "capacity"         => (int)$row['capacity'],
                "period_id"        => (int)$row['period_id'],
                "period_label"     => $row['period_label'],
                "start_time"       => $start,
                "end_time"         => $end,
                "duration_minutes" => (int)((strtotime($row['end_time']) - strtotime($row['start_time'])) / 60),
                "confirm_by"       => $row['status'] === 'pending' ? confirm_by($row['start_time']) : null,
                "course_code"      => $row['course_code'],
                "course_title"     => $row['course_title'],
                "lecturer_name"    => null, // not stored on bookings
                "purpose"          => $row['purpose'],
                "created_at"       => $row['created_at'],
                "confirmed_at"     => $row['confirmed_at'],
            ];
        }
    }
?>
