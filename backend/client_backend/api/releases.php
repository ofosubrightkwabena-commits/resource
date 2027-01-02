<?php
    require_once __DIR__ . '/../db_connect/config.php';
    require_once __DIR__ . '/../includes/policy.php';
    require_once __DIR__ . '/bookings.php'; // BookingError
    require_once __DIR__ . '/../../shared/halls.php';

    /**
     * "Pass it on": a rep gives up one of their own timetabled lectures because the
     * class moved to another day/time, so others can book the hall through the normal
     * booking cycle. It applies every week until the rep reclaims it. The rep types
     * the lecture's details; they must match a lecture in their own current timetable.
     * A lecture shared with other classes (same hall, day, times and course in their
     * timetables) is passed on for all of them at once, so only one rep can pass it on,
     * and only that rep can reclaim it.
     */
    class Releases{
        private const DAYS = [
            'mon' => 1, 'monday' => 1, 'tue' => 2, 'tues' => 2, 'tuesday' => 2,
            'wed' => 3, 'wednesday' => 3, 'thu' => 4, 'thur' => 4, 'thurs' => 4, 'thursday' => 4,
            'fri' => 5, 'friday' => 5, 'sat' => 6, 'saturday' => 6, 'sun' => 7, 'sunday' => 7,
        ];
        private const DAY_NAMES = [1 => 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

        // "Monday" / "mon" -> 1. Null when not a day.
        public static function parseDay(string $text): ?int {
            return self::DAYS[strtolower(trim($text))] ?? null;
        }

        // "9:00", "09:00", "13.30" -> "09:00:00". Null when not a time.
        public static function parseTime(string $text): ?string {
            if (!preg_match('/^\s*(\d{1,2})[:.](\d{2})\s*$/', $text, $m) || (int)$m[1] > 23 || (int)$m[2] > 59) {
                return null;
            }
            return sprintf('%02d:%02d:00', $m[1], $m[2]);
        }

        // "csc 201", "CSC-201" -> "CSC201": compare ignoring case, spaces and punctuation.
        private static function canonical(?string $code): string {
            return place_key($code);
        }

        public static function passOn(int $repId, string $hall, int $day, string $start, string $end, string $courseCode, ?string $note): array {
            $termId = current_term_id();
            if ($termId === null) {
                throw new BookingError("There is no active semester.", 409);
            }
            // The hall as on the timetable ("2ND FLOOR HALL A"), or with its block
            // ("BLOCK D 2ND FLOOR HALL A"), or the admin's name for it.
            $hallKey = place_key($hall);
            $withBlock = block_key($hall);

            $stmt = db()->prepare(
                "SELECT e.id, e.hall_id, e.hall_raw, e.course_code_raw, e.course_key, e.start_time, e.end_time, e.day_of_week,
                        c.course_code, h.name AS hall_name
                 FROM timetable_entries e
                 JOIN timetable_uploads u ON u.id = e.upload_id
                      AND u.rep_id = ? AND u.term_id = ? AND u.is_current = 1 AND u.status = 'verified'
                 LEFT JOIN halls h ON h.id = e.hall_id
                 LEFT JOIN blocks bl ON bl.id = h.block_id
                 LEFT JOIN courses c ON c.id = e.course_id
                 WHERE e.day_of_week = ? AND e.start_time = ? AND e.end_time = ?
                   AND (e.hall_key = ? OR CONCAT(e.block_key, e.hall_key) = ?
                        OR h.name_key = ? OR CONCAT(bl.name_key, h.name_key) = ?)
                 LIMIT 1"
            );
            $stmt->bind_param("iiissssss", $repId, $termId, $day, $start, $end, $hallKey, $withBlock, $hallKey, $withBlock);
            $stmt->execute();
            $entry = $stmt->get_result()->fetch_assoc();

            $when = self::DAY_NAMES[$day] . " " . substr($start, 0, 5) . "–" . substr($end, 0, 5);
            if (!$entry) {
                throw new BookingError(
                    "We couldn't find a lecture in your timetable in " . strtoupper(trim($hall)) . " on {$when}. "
                    . "Check that the hall, day and times match your timetable exactly.", 404
                );
            }
            if ($entry['hall_id'] === null) {
                throw new BookingError("That lecture's hall isn't on the admin's list of halls yet, so it can't be passed on. Contact the admin.", 409);
            }
            $timetableCourse = $entry['course_code'] ?? $entry['course_code_raw'];
            if ($timetableCourse !== null && self::canonical($timetableCourse) !== self::canonical($courseCode)) {
                throw new BookingError("That lecture is {$timetableCourse} in your timetable, not " . strtoupper(trim($courseCode)) . ".", 422);
            }

            // Shared with another class whose rep already passed it on?
            $stmt = db()->prepare(
                "SELECT rep_id FROM v_released_lectures
                 WHERE term_id = ? AND hall_id = ? AND day_of_week = ? AND start_time = ? AND end_time = ?
                   AND (entry_id = ? OR (course_key <> '' AND course_key = ?))
                 LIMIT 1"
            );
            $stmt->bind_param("iiissis", $termId, $entry['hall_id'], $entry['day_of_week'], $entry['start_time'],
                $entry['end_time'], $entry['id'], $entry['course_key']);
            $stmt->execute();
            $taken = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($taken) {
                throw new BookingError((int)($taken['rep_id'] ?? 0) === $repId
                    ? "You've already passed this lecture on."
                    : "Another class's rep has already passed this lecture on, so the hall is already free for others to book.", 409);
            }

            $stmt = db()->prepare("INSERT INTO lecture_releases (entry_id, rep_id, note) VALUES (?, ?, ?)");
            $stmt->bind_param("iis", $entry['id'], $repId, $note);
            try {
                $stmt->execute();
            } catch (mysqli_sql_exception $e) {
                if ($e->getCode() === 1062) {
                    throw new BookingError("You've already passed this lecture on.", 409);
                }
                throw $e;
            }
            $releaseId = db()->insert_id;
            self::rebuildFreeSlots($termId);
            return self::find($repId, $releaseId);
        }

        /**
         * Takes a passed-on lecture back: the release is deleted and the hall is blocked
         * again. A booking another rep already made for today stays valid.
         * Returns ["release" => ..., "booked_today" => bool].
         */
        public static function reclaim(int $repId, int $releaseId): array {
            $release = self::find($repId, $releaseId);

            $stmt = db()->prepare("DELETE FROM lecture_releases WHERE id = ? AND rep_id = ?");
            $stmt->bind_param("ii", $releaseId, $repId);
            $stmt->execute();
            if ($stmt->affected_rows !== 1) {
                throw new BookingError("This lecture has already been reclaimed.", 409);
            }
            self::rebuildFreeSlots((int)$release['term_id']);
            return ["release" => $release, "booked_today" => $release['booked_today']];
        }

        // The rep's passed-on lectures, newest first.
        public static function listForRep(int $repId): array {
            $stmt = db()->prepare(self::selectSql() . " WHERE r.rep_id = ? ORDER BY r.released_at DESC, r.id DESC");
            $stmt->bind_param("i", $repId);
            $stmt->execute();
            return array_map([self::class, 'shape'], $stmt->get_result()->fetch_all(MYSQLI_ASSOC));
        }

        private static function find(int $repId, int $releaseId): array {
            $stmt = db()->prepare(self::selectSql() . " WHERE r.rep_id = ? AND r.id = ?");
            $stmt->bind_param("ii", $repId, $releaseId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            if (!$row) {
                throw new BookingError("Passed-on lecture not found.", 404);
            }
            return self::shape($row);
        }

        private static function rebuildFreeSlots(int $termId): void {
            $stmt = db()->prepare("CALL sp_rebuild_free_slots(?)");
            $stmt->bind_param("i", $termId);
            $stmt->execute();
            $stmt->close();
        }

        // booked_today: another rep holds this hall today in a period the lecture covers.
        private static function selectSql(): string {
            $today = db()->real_escape_string(today());
            $weekday = today_weekday();
            return "SELECT r.id, r.note, r.released_at, u.term_id,
                           e.day_of_week, e.start_time, e.end_time,
                           COALESCE(c.course_code, e.course_code_raw) AS course_code,
                           h.name AS hall_name, bl.name AS block_name,
                           (e.day_of_week = $weekday AND EXISTS (
                               SELECT 1 FROM bookings b JOIN periods p ON p.id = b.period_id
                               WHERE b.hall_id = e.hall_id AND b.booking_date = '$today'
                                 AND b.status IN ('booked','activated')
                                 AND p.start_time < e.end_time AND p.end_time > e.start_time
                           )) AS booked_today
                    FROM lecture_releases r
                    JOIN timetable_entries e ON e.id = r.entry_id
                    JOIN timetable_uploads u ON u.id = e.upload_id
                    LEFT JOIN halls h ON h.id = e.hall_id
                    LEFT JOIN blocks bl ON bl.id = h.block_id
                    LEFT JOIN courses c ON c.id = e.course_id";
        }

        private static function shape(array $row): array {
            return [
                "id"           => (int)$row['id'],
                "term_id"      => (int)$row['term_id'],
                "day_of_week"  => (int)$row['day_of_week'],
                "day_name"     => self::DAY_NAMES[(int)$row['day_of_week']] ?? '',
                "start_time"   => substr($row['start_time'], 0, 5),
                "end_time"     => substr($row['end_time'], 0, 5),
                "hall_name"    => $row['hall_name'],
                "block_name"   => $row['block_name'],
                "course_code"  => $row['course_code'],
                "note"         => $row['note'],
                "released_at"  => date(DATE_ATOM, strtotime($row['released_at'])),
                "booked_today" => (bool)$row['booked_today'],
            ];
        }
    }
?>
