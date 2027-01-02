<?php
    require_once __DIR__ . '/../../shared/halls.php';
    require_once __DIR__ . '/../../shared/timetable_files.php';
    require_once __DIR__ . '/../db/config.php';
    require_once __DIR__ . '/../helpers/json.php';
    require_once __DIR__ . '/../../shared/booking_rules.php';

    /**
     * Hall bookings for the admin portal: today's timetable, revoking overdue
     * bookings, and the paged history of past days.
     *
     * Only booked / activated / revoked / cancelled is stored. What admins see
     * (Scheduled, Pending activation, Overdue, In session, Completed, No-show)
     * is worked out from that and the clock (backend/shared/booking_rules.php),
     * so nothing needs updating as time passes.
     * A booking takes one period: times come from `periods`; the course code and
     * title are what the rep typed when booking. booking_date is campus time; activated_at / revoked_at are UTC.
     */
    class Bookings{
        const HISTORY_PAGE_SIZE = 20;

        public static function Today(){
            self::cleanupIfDue();
            $tz = self::tz();
            $now = new DateTimeImmutable('now',$tz);
            $today = $now->format('Y-m-d');

            $stmt = db()->prepare(
                "SELECT b.id, b.booking_date, p.start_time, p.end_time, b.course_code, b.course_title, b.purpose,
                        b.status, b.activated_at,
                        h.id AS hall_id, h.name AS hall_name, bl.name AS block_name,
                        r.full_name AS rep_name, r.department_code, r.cohort_code
                 FROM bookings b
                 JOIN halls h ON h.id = b.hall_id
                 JOIN blocks bl ON bl.id = h.block_id
                 JOIN periods p ON p.id = b.period_id
                 JOIN course_reps r ON r.id = b.rep_id
                 WHERE b.booking_date = ? AND b.status IN ('booked','activated')
                 ORDER BY h.name, p.start_time"
            );
            $stmt->bind_param("s",$today);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();

            $halls = [];
            $stats = ['total' => 0, 'in_session' => 0, 'overdue' => 0];
            $busyHalls = [];
            foreach($rows as $row){
                $booking = self::present($row,$now);
                $stats['total']++;
                if($booking['display_status'] === 'in_session'){ $stats['in_session']++; }
                if($booking['display_status'] === 'overdue'){ $stats['overdue']++; }
                // A hall counts as taken right now if a live booking covers this moment.
                if(in_array($booking['display_status'],['in_session','pending_activation','overdue'],true)){
                    $busyHalls[$row['hall_id']] = true;
                }

                $hallId = (int)$row['hall_id'];
                if(!isset($halls[$hallId])){
                    $halls[$hallId] = [
                        "id" => $hallId,
                        "name" => $row['hall_name'],
                        "block" => $row['block_name'],
                        "bookings" => []
                    ];
                }
                $halls[$hallId]['bookings'][] = $booking;
            }

            $activeHalls = (int)db()->query("SELECT COUNT(*) AS n FROM halls h JOIN blocks bl ON bl.id = h.block_id WHERE ".HALL_IS_OPEN_SQL)->fetch_assoc()['n'];

            send_json([
                "success" => true,
                "date" => $today,
                "now" => $now->format('H:i'),
                "halls" => array_values($halls),
                "stats" => [
                    "total" => $stats['total'],
                    "in_session" => $stats['in_session'],
                    "overdue" => $stats['overdue'],
                    "halls_free_now" => max(0,$activeHalls - count($busyHalls)),
                    "active_halls" => $activeHalls
                ]
            ]);
        }

        // Releases an overdue booking's hall. Only bookings that missed their activation window.
        public static function Revoke(int $id, int $adminId){
            $tz = self::tz();
            $now = new DateTimeImmutable('now',$tz);
            $stmt = db()->prepare(
                "SELECT b.id, b.rep_id, b.booking_date, p.start_time, p.end_time, p.label, b.status, b.activated_at,
                        b.course_code, h.name AS hall_name, bl.name AS block_name
                 FROM bookings b
                 JOIN halls h ON h.id = b.hall_id
                 JOIN blocks bl ON bl.id = h.block_id
                 JOIN periods p ON p.id = b.period_id
                 WHERE b.id = ?"
            );
            $stmt->bind_param("i",$id);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if(!$row){
                send_error("That booking no longer exists. Refresh the page.", 404);
            }
            $status = self::displayStatus($row,$now);
            if($status !== 'overdue'){
                $messages = [
                    'scheduled' => "This booking hasn't reached its activation window yet.",
                    'pending_activation' => "The rep can still activate this booking. Try again after the activation window closes.",
                    'in_session' => "This booking has been activated, so it can't be revoked.",
                    'completed' => "This booking has already finished.",
                    'no_show' => "This booking's time has already ended.",
                    'revoked' => "This booking has already been revoked.",
                    'cancelled' => "This booking was cancelled by the rep.",
                ];
                send_error($messages[$status] ?? "This booking can't be revoked.", 409);
            }

            $conn = db();
            $conn->begin_transaction();
            try{
                // status = 'booked' in WHERE: if the rep pressed Start lecture a moment ago, nothing changes.
                $stmt = $conn->prepare("UPDATE bookings SET status = 'revoked', revoked_at = UTC_TIMESTAMP(), revoked_by = ? WHERE id = ? AND status = 'booked'");
                $stmt->bind_param("ii",$adminId,$id);
                $stmt->execute();
                $changed = $stmt->affected_rows;
                $stmt->close();
                if($changed !== 1){
                    $conn->rollback();
                    send_error("This booking changed in the meantime. Refresh the page.", 409);
                }

                $stmt = $conn->prepare("UPDATE equipment_requests SET status = 'rejected', notes = 'Booking revoked' WHERE booking_id = ? AND status IN ('pending','approved')");
                $stmt->bind_param("i",$id);
                $stmt->execute();
                $stmt->close();

                $message = "An administrator released {$row['hall_name']} ({$row['block_name']}) for {$row['label']} (".substr($row['start_time'],0,5)
                    .") because the lecture had not been started ".OVERDUE_AFTER_MINUTES." minutes after its start time.";
                $repId = (int)$row['rep_id'];
                $stmt = $conn->prepare("INSERT INTO notifications (rep_id, booking_id, type, title, message) VALUES (?, ?, 'booking_revoked', 'Booking revoked', ?)");
                $stmt->bind_param("iis",$repId,$id,$message);
                $stmt->execute();
                $stmt->close();
                $conn->commit();
            }catch(Throwable $e){
                $conn->rollback();
                throw $e;
            }
            $times = substr($row['start_time'],0,5)."–".substr($row['end_time'],0,5);
            $what = $row['course_code'] ? "{$row['course_code']}, {$times}" : $times;
            send_json(["success" => true, "message" => "{$row['hall_name']} has been released ({$what})."]);
        }

        /**
         * One page of past bookings (before today), newest first.
         * $outcome: all | completed | no_show | revoked | cancelled.
         */
        public static function History(?string $from, ?string $to, string $outcome, string $search, int $page){
            self::cleanupIfDue();
            $tz = self::tz();
            $now = new DateTimeImmutable('now',$tz);
            $yesterday = $now->modify('-1 day')->format('Y-m-d');
            $oldest = $now->modify('-'.booking_settings()['retention_months'].' months')->format('Y-m-d');

            $from = ($from && $from > $oldest) ? $from : $oldest;
            $to = ($to && $to < $yesterday) ? $to : $yesterday;

            $where = ["b.booking_date BETWEEN ? AND ?"];
            $types = "ss";
            $params = [$from,$to];

            $outcomes = ['completed' => 'activated', 'no_show' => 'booked', 'revoked' => 'revoked', 'cancelled' => 'cancelled'];
            if(isset($outcomes[$outcome])){
                $where[] = "b.status = ?";
                $types .= "s";
                $params[] = $outcomes[$outcome];
            }
            if($search !== ''){
                $like = '%'.str_replace(['\\','%','_'],['\\\\','\\%','\\_'],$search).'%';
                $where[] = "(h.name LIKE ? OR bl.name LIKE ? OR b.course_code LIKE ? OR b.course_title LIKE ? OR r.full_name LIKE ?)";
                $types .= "sssss";
                array_push($params,$like,$like,$like,$like,$like);
            }
            $whereSql = implode(" AND ",$where);
            $joins = "FROM bookings b JOIN halls h ON h.id = b.hall_id JOIN blocks bl ON bl.id = h.block_id JOIN periods p ON p.id = b.period_id
                      JOIN course_reps r ON r.id = b.rep_id";

            $stmt = db()->prepare("SELECT COUNT(*) AS n $joins WHERE $whereSql");
            $stmt->bind_param($types,...$params);
            $stmt->execute();
            $total = (int)$stmt->get_result()->fetch_assoc()['n'];
            $stmt->close();

            $size = self::HISTORY_PAGE_SIZE;
            $pages = max(1,(int)ceil($total / $size));
            $page = min(max(1,$page),$pages);
            $offset = ($page - 1) * $size;

            $stmt = db()->prepare(
                "SELECT b.id, b.booking_date, p.start_time, p.end_time, b.course_code, b.course_title, b.purpose,
                        b.status, b.activated_at, b.revoked_at,
                        h.name AS hall_name, bl.name AS block_name,
                        r.full_name AS rep_name, r.department_code, r.cohort_code,
                        a.full_name AS revoked_by_name, a.admin_email AS revoked_by_email
                 $joins LEFT JOIN admins a ON a.id = b.revoked_by
                 WHERE $whereSql
                 ORDER BY b.booking_date DESC, p.start_time DESC, b.id DESC
                 LIMIT ? OFFSET ?"
            );
            $allTypes = $types."ii";
            $allParams = array_merge($params,[$size,$offset]);
            $stmt->bind_param($allTypes,...$allParams);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();

            $items = [];
            foreach($rows as $row){
                $item = self::present($row,$now);
                $item['revoked_at'] = self::utcToCampus($row['revoked_at']);
                $item['revoked_by'] = $row['revoked_by_name'] ?: $row['revoked_by_email'];
                $items[] = $item;
            }

            send_json([
                "success" => true,
                "bookings" => $items,
                "total" => $total,
                "page" => $page,
                "pages" => $pages,
                "page_size" => $size,
                "range" => ["from" => $from, "to" => $to, "oldest" => $oldest, "latest" => $yesterday],
                "retention_months" => booking_settings()['retention_months']
            ]);
        }

        // Bookings per rep (within the retention period), for User Management.
        public static function countsForReps(array $repIds): array{
            if(!$repIds){ return []; }
            $marks = implode(',',array_fill(0,count($repIds),'?'));
            $stmt = db()->prepare("SELECT rep_id, COUNT(*) AS n FROM bookings WHERE rep_id IN ($marks) AND status <> 'cancelled' GROUP BY rep_id");
            $stmt->bind_param(str_repeat("i",count($repIds)),...$repIds);
            $stmt->execute();
            $counts = [];
            foreach($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row){
                $counts[(int)$row['rep_id']] = (int)$row['n'];
            }
            $stmt->close();
            return $counts;
        }

        // Today's numbers for the Overview page.
        public static function todaySummary(): array{
            $now = new DateTimeImmutable('now',self::tz());
            $today = $now->format('Y-m-d');
            $stmt = db()->prepare(
                "SELECT b.booking_date, p.start_time, p.end_time, b.status, b.activated_at
                 FROM bookings b JOIN periods p ON p.id = b.period_id
                 WHERE b.booking_date = ? AND b.status IN ('booked','activated')"
            );
            $stmt->bind_param("s",$today);
            $stmt->execute();
            $summary = ['total' => 0, 'in_session' => 0, 'overdue' => 0, 'completed' => 0];
            foreach($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row){
                $summary['total']++;
                $status = self::displayStatus($row,$now);
                if(isset($summary[$status])){ $summary[$status]++; }
            }
            $stmt->close();
            return $summary;
        }

        /**
         * Deletes bookings older than the retention period. Runs at most once a
         * day, on the first admin request after the day changes, in small batches.
         */
        public static function cleanupIfDue(){
            timetable_files_cleanup_if_due(); // old timetable screenshots, also once a day
            $conn = db();
            $job = 'bookings_cleanup';
            $stmt = $conn->prepare("SELECT last_run_at > UTC_TIMESTAMP() - INTERVAL 1 DAY AS recent FROM app_jobs WHERE name = ?");
            $stmt->bind_param("s",$job);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if($row && (int)$row['recent'] === 1){
                return;
            }

            $stmt = $conn->prepare("INSERT INTO app_jobs (name, last_run_at) VALUES (?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE last_run_at = UTC_TIMESTAMP()");
            $stmt->bind_param("s",$job);
            $stmt->execute();
            $stmt->close();

            $cutoff = (new DateTimeImmutable('now',self::tz()))
                ->modify('-'.booking_settings()['retention_months'].' months')->format('Y-m-d');
            $stmt = $conn->prepare("DELETE FROM bookings WHERE booking_date < ? LIMIT 5000");
            $stmt->bind_param("s",$cutoff);
            for($i = 0; $i < 20; $i++){
                $stmt->execute();
                if($stmt->affected_rows < 5000){ break; }
            }
            $stmt->close();
        }

        // scheduled | pending_activation | overdue | no_show | in_session | completed | revoked | cancelled
        // Same rules as the rep app: backend/shared/booking_rules.php.
        public static function displayStatus(array $row, DateTimeImmutable $now): string{
            return booking_display_status($row['status'],$row['booking_date'],$row['start_time'],$row['end_time'],$now);
        }

        private static function present(array $row, DateTimeImmutable $now): array{
            $b = booking_settings();
            $tz = $now->getTimezone();
            $start = new DateTimeImmutable($row['booking_date'].' '.$row['start_time'],$tz);
            return [
                "id" => (int)$row['id'],
                "date" => $row['booking_date'],
                "start" => substr($row['start_time'],0,5),
                "end" => substr($row['end_time'],0,5),
                "course_code" => $row['course_code'] ?? '',
                "course_title" => $row['course_title'] ?? ($row['purpose'] ?: 'Lecture booking'),
                "status" => $row['status'],
                "display_status" => self::displayStatus($row,$now),
                "activation_window" => [
                    $start->modify("-{$b['before']} minutes")->format('H:i'),
                    $start->modify("+{$b['after']} minutes")->format('H:i')
                ],
                "activated_at" => self::utcToCampus($row['activated_at']),
                "hall" => ["name" => $row['hall_name'], "block" => $row['block_name']],
                "rep" => ["name" => $row['rep_name'], "department_code" => $row['department_code'], "cohort_code" => $row['cohort_code']],
            ];
        }

        // "2026-12-13 10:02:11" (UTC) -> "2026-12-13 10:02" in campus time.
        private static function utcToCampus(?string $value): ?string{
            if(!$value){ return null; }
            return (new DateTimeImmutable($value,new DateTimeZone('UTC')))->setTimezone(self::tz())->format('Y-m-d H:i');
        }

        private static function tz(): DateTimeZone{
            return new DateTimeZone(booking_settings()['timezone']);
        }
    }
?>
