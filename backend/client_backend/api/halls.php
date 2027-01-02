<?php
    require_once __DIR__ . '/../db_connect/config.php';
    require_once __DIR__ . '/../../shared/free_halls.php';
    require_once __DIR__ . '/../includes/policy.php';
    require_once __DIR__ . '/../../shared/halls.php';

    class Halls{
        /**
         * Free periods per hall for one weekday (1 = Monday ... 5 = Friday),
         * taken from hall_free_slots. For today, each period also says whether
         * it can still be booked:
         *   available  free and bookable now
         *   mine       booked by this rep today (booking_id is set)
         *   booked     another rep holds it today
         *   closed     too late to book (more than BOOKING_CLOSES_AFTER_MINUTES after it started)
         *   not_open   bookings for today haven't opened yet (before BOOKINGS_OPEN_AT)
         * Other days are shown as "free" only: halls can't be pre-booked.
         */
        public static function freeHalls(int $day, int $repId): array {
            $termId = current_term_id();
            $isToday = $day === today_weekday();
            $result = [
                "day"        => $day,
                "today"      => today_weekday(),
                "is_today"   => $isToday,
                "statistics" => [
                    "verified_halls"   => self::verifiedHallCount(),
                    "open_slots_today" => 0,
                ],
                "my_bookings_today"    => self::activeBookingsToday($repId),
                "max_bookings_per_day" => MAX_BOOKINGS_PER_DAY,
                "booking_closes_after_minutes" => BOOKING_CLOSES_AFTER_MINUTES,
                "bookings_open_at"     => BOOKINGS_OPEN_AT,
                "bookings_open"        => now_time() >= BOOKINGS_OPEN_AT . ':00',
                // false until the admin calculates free halls: only passed-on lectures are listed
                "free_halls_ready"     => $termId !== null && free_halls_calculated($termId),
                "halls"      => [],
            ];
            if ($termId === null) {
                return $result;
            }

            $stmt = db()->prepare(
                "SELECT h.id AS hall_id, h.name, bl.name AS block_name, h.is_verified,
                        p.id AS period_id, p.label, p.start_time, p.end_time
                 FROM hall_free_slots f
                 JOIN halls   h  ON h.id = f.hall_id
                 JOIN blocks  bl ON bl.id = h.block_id
                 JOIN periods p  ON p.id = f.period_id AND p.is_active = 1
                 WHERE f.term_id = ? AND f.day_of_week = ? AND " . HALL_IS_OPEN_SQL . "
                 ORDER BY bl.name, h.name, p.sort_order"
            );
            $stmt->bind_param("ii", $termId, $day);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

            $booked = $isToday ? self::bookedToday() : [];
            $released = self::releasedOn($termId, $day);
            $earliest = earliest_bookable_start();
            $open = $result["bookings_open"];
            $halls = [];

            foreach ($rows as $row) {
                $hallId = (int)$row['hall_id'];
                if (!isset($halls[$hallId])) {
                    $halls[$hallId] = [
                        "hall_id"     => $hallId,
                        "name"        => $row['name'],
                        "block"       => $row['block_name'],
                        "is_verified" => (bool)$row['is_verified'],
                        "periods"     => [],
                    ];
                }

                $holder = $booked[$hallId . '-' . $row['period_id']] ?? null;
                if (!$isToday) {
                    $status = "free";
                } elseif ($holder !== null) {
                    $status = $holder['rep_id'] === $repId ? "mine" : "booked";
                } elseif ($row['start_time'] < $earliest) {
                    $status = "closed";
                } elseif (!$open) {
                    $status = "not_open";
                } else {
                    $status = "available";
                    $result["statistics"]["open_slots_today"]++;
                }

                $halls[$hallId]["periods"][] = [
                    "period_id"  => (int)$row['period_id'],
                    "label"      => $row['label'],
                    "start_time" => substr($row['start_time'], 0, 5),
                    "end_time"   => substr($row['end_time'], 0, 5),
                    "status"     => $status,
                    "bookable"   => $status === "available",
                    "booking_id" => $status === "mine" ? $holder['booking_id'] : null,
                    // free because a rep passed their lecture on ("Pass it on")
                    "released"   => isset($released[$hallId . '-' . $row['period_id']]),
                ];
            }

            if (!$isToday) {
                $result["statistics"]["open_slots_today"] = self::openSlotsToday($termId);
            }
            $result["halls"] = array_values($halls);
            return $result;
        }

        // Halls free right now: free in the current period and not booked today.
        public static function vacantNow(): int {
            $termId = current_term_id();
            if ($termId === null) {
                return 0;
            }
            $day = today_weekday();
            $date = today();
            $now = now_time();
            $stmt = db()->prepare(
                "SELECT COUNT(*) AS n
                 FROM hall_free_slots f
                 JOIN halls   h  ON h.id = f.hall_id
                 JOIN blocks  bl ON bl.id = h.block_id
                 JOIN periods p  ON p.id = f.period_id AND p.is_active = 1
                 WHERE f.term_id = ? AND f.day_of_week = ? AND " . HALL_IS_OPEN_SQL . "
                   AND p.start_time <= ? AND p.end_time > ?
                   AND NOT EXISTS (
                       SELECT 1 FROM bookings b
                       WHERE b.hall_id = f.hall_id AND b.period_id = f.period_id
                         AND b.booking_date = ? AND b.status IN ('booked','activated')
                   )"
            );
            $stmt->bind_param("iisss", $termId, $day, $now, $now, $date);
            $stmt->execute();
            return (int)$stmt->get_result()->fetch_assoc()['n'];
        }


        public static function equipmentTypes(): array {
            $rows = db()->query(
                "SELECT t.id, t.name, COUNT(e.id) AS available
                 FROM equipment_types t
                 LEFT JOIN equipment e ON e.type_id = t.id AND e.status = 'available'
                 GROUP BY t.id, t.name
                 ORDER BY t.name"
            )->fetch_all(MYSQLI_ASSOC);
            return array_map(fn($r) => [
                "id"        => (int)$r['id'],
                "name"      => $r['name'],
                "available" => (int)$r['available'],
            ], $rows);
        }

        private static function verifiedHallCount(): int {
            return (int)db()->query("SELECT COUNT(*) AS n FROM halls h JOIN blocks bl ON bl.id = h.block_id WHERE h.is_verified = 1 AND " . HALL_IS_OPEN_SQL)
                ->fetch_assoc()['n'];
        }

        // "hallId-periodId" => [rep_id, booking_id] for every active booking today.
        private static function bookedToday(): array {
            $date = today();
            $stmt = db()->prepare(
                "SELECT id, rep_id, hall_id, period_id FROM bookings
                 WHERE booking_date = ? AND status IN ('booked','activated')"
            );
            $stmt->bind_param("s", $date);
            $stmt->execute();
            $set = [];
            foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $b) {
                $set[$b['hall_id'] . '-' . $b['period_id']] = ["rep_id" => (int)$b['rep_id'], "booking_id" => (int)$b['id']];
            }
            return $set;
        }

        // "hallId-periodId" freed on this weekday by a passed-on lecture (periods inside it).
        private static function releasedOn(int $termId, int $day): array {
            $stmt = db()->prepare(
                "SELECT DISTINCT e.hall_id, p.id AS period_id
                 FROM lecture_releases r
                 JOIN timetable_entries e ON e.id = r.entry_id AND e.hall_id IS NOT NULL
                 JOIN timetable_uploads u ON u.id = e.upload_id
                      AND u.term_id = ? AND u.is_current = 1 AND u.status = 'verified'
                 JOIN periods p ON p.is_active = 1 AND p.start_time >= e.start_time AND p.end_time <= e.end_time
                 WHERE e.day_of_week = ?"
            );
            $stmt->bind_param("ii", $termId, $day);
            $stmt->execute();
            $set = [];
            foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
                $set[$r['hall_id'] . '-' . $r['period_id']] = true;
            }
            return $set;
        }

        // The rep's bookings today that count towards the daily limit.
        private static function activeBookingsToday(int $repId): int {
            $date = today();
            $stmt = db()->prepare(
                "SELECT COUNT(*) AS n FROM bookings WHERE rep_id = ? AND booking_date = ? AND status IN ('booked','activated')"
            );
            $stmt->bind_param("is", $repId, $date);
            $stmt->execute();
            return (int)$stmt->get_result()->fetch_assoc()['n'];
        }

        private static function openSlotsToday(int $termId): int {
            $day = today_weekday();
            $date = today();
            $earliest = earliest_bookable_start();
            $stmt = db()->prepare(
                "SELECT COUNT(*) AS n
                 FROM hall_free_slots f
                 JOIN halls   h  ON h.id = f.hall_id
                 JOIN blocks  bl ON bl.id = h.block_id
                 JOIN periods p  ON p.id = f.period_id AND p.is_active = 1
                 WHERE f.term_id = ? AND f.day_of_week = ? AND p.start_time >= ? AND " . HALL_IS_OPEN_SQL . "
                   AND NOT EXISTS (
                       SELECT 1 FROM bookings b
                       WHERE b.hall_id = f.hall_id AND b.period_id = f.period_id
                         AND b.booking_date = ? AND b.status IN ('booked','activated')
                   )"
            );
            $stmt->bind_param("iiss", $termId, $day, $earliest, $date);
            $stmt->execute();
            return (int)$stmt->get_result()->fetch_assoc()['n'];
        }
    }
?>
