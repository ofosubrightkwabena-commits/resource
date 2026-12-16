<?php
    require_once __DIR__ . '/../db_connect/config.php';
    require_once __DIR__ . '/../includes/policy.php';

    class Halls{
        /**
         * Free periods per hall for one weekday (1 = Monday ... 5 = Friday),
         * taken from hall_free_slots. For today, each period also says whether
         * it can still be booked:
         *   available  free and bookable now
         *   booked     someone holds it today
         *   closed     less than CONFIRM_LEAD_MINUTES before it starts
         * Other days are shown as "free" only: halls can't be pre-booked.
         */
        public static function freeHalls(int $day): array {
            $termId = current_term_id();
            $isToday = $day === today_weekday();
            $result = [
                "day"        => $day,
                "is_today"   => $isToday,
                "statistics" => [
                    "verified_halls"   => self::verifiedHallCount(),
                    "open_slots_today" => 0,
                ],
                "halls"      => [],
            ];
            if ($termId === null) {
                return $result;
            }

            $stmt = db()->prepare(
                "SELECT h.id AS hall_id, h.hall_code, h.name, h.building, h.capacity, h.is_verified,
                        p.id AS period_id, p.label, p.start_time, p.end_time
                 FROM hall_free_slots f
                 JOIN halls   h ON h.id = f.hall_id   AND h.is_active = 1
                 JOIN periods p ON p.id = f.period_id AND p.is_active = 1
                 WHERE f.term_id = ? AND f.day_of_week = ?
                 ORDER BY h.hall_code, p.sort_order"
            );
            $stmt->bind_param("ii", $termId, $day);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

            $booked = $isToday ? self::bookedToday() : [];
            $cutoff = confirm_cutoff_time();
            $halls = [];

            foreach ($rows as $row) {
                $hallId = (int)$row['hall_id'];
                if (!isset($halls[$hallId])) {
                    $halls[$hallId] = [
                        "hall_id"     => $hallId,
                        "hall_code"   => $row['hall_code'],
                        "name"        => $row['name'],
                        "building"    => $row['building'],
                        "capacity"    => (int)$row['capacity'],
                        "is_verified" => (bool)$row['is_verified'],
                        "periods"     => [],
                    ];
                }

                if (!$isToday) {
                    $status = "free";
                } elseif (isset($booked[$hallId . '-' . $row['period_id']])) {
                    $status = "booked";
                } elseif ($row['start_time'] < $cutoff) {
                    $status = "closed";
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
                 JOIN halls   h ON h.id = f.hall_id   AND h.is_active = 1
                 JOIN periods p ON p.id = f.period_id AND p.is_active = 1
                 WHERE f.term_id = ? AND f.day_of_week = ?
                   AND p.start_time <= ? AND p.end_time > ?
                   AND NOT EXISTS (
                       SELECT 1 FROM bookings b
                       WHERE b.hall_id = f.hall_id AND b.period_id = f.period_id
                         AND b.booking_date = ? AND b.status IN ('pending','confirmed')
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
            return (int)db()->query("SELECT COUNT(*) AS n FROM halls WHERE is_active = 1 AND is_verified = 1")
                ->fetch_assoc()['n'];
        }

        // Set of "hallId-periodId" held by an active booking today.
        private static function bookedToday(): array {
            $date = today();
            $stmt = db()->prepare(
                "SELECT hall_id, period_id FROM bookings
                 WHERE booking_date = ? AND status IN ('pending','confirmed')"
            );
            $stmt->bind_param("s", $date);
            $stmt->execute();
            $set = [];
            foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $b) {
                $set[$b['hall_id'] . '-' . $b['period_id']] = true;
            }
            return $set;
        }

        private static function openSlotsToday(int $termId): int {
            $day = today_weekday();
            $date = today();
            $cutoff = confirm_cutoff_time();
            $stmt = db()->prepare(
                "SELECT COUNT(*) AS n
                 FROM hall_free_slots f
                 JOIN halls   h ON h.id = f.hall_id   AND h.is_active = 1
                 JOIN periods p ON p.id = f.period_id AND p.is_active = 1
                 WHERE f.term_id = ? AND f.day_of_week = ? AND p.start_time >= ?
                   AND NOT EXISTS (
                       SELECT 1 FROM bookings b
                       WHERE b.hall_id = f.hall_id AND b.period_id = f.period_id
                         AND b.booking_date = ? AND b.status IN ('pending','confirmed')
                   )"
            );
            $stmt->bind_param("iiss", $termId, $day, $cutoff, $date);
            $stmt->execute();
            return (int)$stmt->get_result()->fetch_assoc()['n'];
        }
    }
?>
