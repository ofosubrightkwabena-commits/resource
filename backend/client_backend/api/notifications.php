<?php
    require_once __DIR__ . '/../db_connect/config.php';

    class Notifications{
        // The rep's notifications, newest first, with the booking they refer to (if any).
        public static function listForRep(int $repId, int $limit = 100): array {
            $stmt = db()->prepare(
                "SELECT n.id, n.type, n.title, n.message, n.is_read, n.created_at,
                        b.id AS booking_id, b.booking_date, b.status AS booking_status,
                        h.name AS hall_name, bl.name AS block_name,
                        p.start_time, p.end_time,
                        b.course_code, b.course_title
                 FROM notifications n
                 LEFT JOIN bookings b ON b.id = n.booking_id AND b.rep_id = n.rep_id
                 LEFT JOIN halls    h ON h.id = b.hall_id
                 LEFT JOIN blocks   bl ON bl.id = h.block_id
                 LEFT JOIN periods  p ON p.id = b.period_id
                 WHERE n.rep_id = ?
                 ORDER BY n.created_at DESC, n.id DESC
                 LIMIT ?"
            );
            $stmt->bind_param("ii", $repId, $limit);
            $stmt->execute();

            return array_map(function (array $row): array {
                $booking = null;
                if ($row['booking_id'] !== null) {
                    $booking = [
                        "id"           => (int)$row['booking_id'],
                        "booking_date" => $row['booking_date'],
                        "day_name"     => date('l', strtotime($row['booking_date'])),
                        "start_time"   => substr($row['start_time'], 0, 5),
                        "end_time"     => substr($row['end_time'], 0, 5),
                        "hall_name"    => $row['hall_name'],
                        "block_name"   => $row['block_name'],
                        "course_code"  => $row['course_code'],
                        "course_title" => $row['course_title'],
                        "status"       => strtoupper($row['booking_status']),
                    ];
                }
                return [
                    "id"         => (int)$row['id'],
                    "type"       => $row['type'],
                    "title"      => $row['title'],
                    "message"    => $row['message'],
                    "is_read"    => (bool)$row['is_read'],
                    "created_at" => date(DATE_ATOM, strtotime($row['created_at'])), // UTC, with offset
                    "booking"    => $booking,
                ];
            }, $stmt->get_result()->fetch_all(MYSQLI_ASSOC));
        }

        // Marks the given notifications (or all, when $ids is null) as read.
        // Only touches the rep's own notifications. Returns how many changed.
        public static function markRead(int $repId, ?array $ids): int {
            if ($ids === null) {
                $stmt = db()->prepare("UPDATE notifications SET is_read = 1 WHERE rep_id = ? AND is_read = 0");
                $stmt->bind_param("i", $repId);
            } else {
                if (!$ids) {
                    return 0;
                }
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $stmt = db()->prepare(
                    "UPDATE notifications SET is_read = 1 WHERE rep_id = ? AND is_read = 0 AND id IN ($placeholders)"
                );
                $stmt->bind_param(str_repeat('i', count($ids) + 1), $repId, ...$ids);
            }
            $stmt->execute();
            return $stmt->affected_rows;
        }
    }
?>
