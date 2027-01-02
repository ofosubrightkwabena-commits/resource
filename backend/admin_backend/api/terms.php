<?php
    require_once __DIR__ . '/../db/config.php';
    require_once __DIR__ . '/../helpers/json.php';
    require_once __DIR__ . '/../../shared/booking_rules.php';
    require_once __DIR__ . '/../../shared/free_halls.php';

    // Semesters (academic_terms): name, start and end date, and which one is current.
    // Timetables and free halls belong to a semester; the rep app always works with
    // the current one.
    class Terms{
        public static function ListTerms(){
            send_json(["success" => true, "today" => campus_now()->format('Y-m-d'), "terms" => self::all()]);
        }

        public static function Create(string $name, string $start, string $end){
            self::checkOverlap($start, $end, null);
            $stmt = db()->prepare("INSERT INTO academic_terms (name, start_date, end_date) VALUES (?, ?, ?)");
            $stmt->bind_param("sss", $name, $start, $end);
            self::runUnique($stmt);
            $stmt->close();
            $message = "{$name} has been added.";
            if (!self::currentId()) {
                $message .= " There is no current semester yet: use \"Make current\" when it should be used.";
            }
            send_json(["success" => true, "message" => $message, "terms" => self::all()]);
        }

        public static function Update(int $id, string $name, string $start, string $end){
            self::findOrFail($id);
            self::checkOverlap($start, $end, $id);
            $stmt = db()->prepare("UPDATE academic_terms SET name = ?, start_date = ?, end_date = ? WHERE id = ?");
            $stmt->bind_param("sssi", $name, $start, $end, $id);
            self::runUnique($stmt);
            $stmt->close();
            send_json(["success" => true, "message" => "{$name} has been updated.", "terms" => self::all()]);
        }

        // Makes this the semester the rep app uses, and works out its free halls.
        public static function SetCurrent(int $id){
            $term = self::findOrFail($id);
            $conn = db();
            $conn->begin_transaction();
            try{
                $stmt = $conn->prepare("UPDATE academic_terms SET is_current = (id = ?)");
                $stmt->bind_param("i", $id);
                $stmt->execute();
                $stmt->close();
                $conn->commit();
            }catch(Throwable $e){
                $conn->rollback();
                throw $e;
            }

            $stmt = $conn->prepare("CALL sp_rebuild_free_slots(?)");
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $stmt->close();

            $message = "{$term['name']} is now the current semester. Reps must upload their timetable for it before they can use the app.";
            if (!free_halls_calculated($id)) {
                $message .= " Until you click \"Calculate free halls\" on the Overview page, reps can only book passed-on lectures.";
            }
            send_json(["success" => true, "message" => $message, "terms" => self::all()]);
        }

        // The admin's "Calculate free halls" (Overview page): from now on every free period
        // of the current semester can be booked, and free halls update automatically.
        public static function CalculateFreeHalls(){
            $status = free_halls_status();
            if ($status === null) {
                send_error("There is no current semester. Make a semester current first.", 409);
            }
            if ($status['calculated_at'] !== null) {
                send_error("Free halls for {$status['semester_name']} have already been calculated. They update automatically.", 409);
            }
            if (!$status['can_calculate']) {
                send_error("Free halls can be calculated once " . FREE_HALLS_MIN_REPS
                    . " reps (or every rep) have uploaded their timetable, or once the school timetable is imported. So far: {$status['reps_uploaded']} of {$status['reps_total']}.", 409);
            }
            $id = $status['semester_id'];
            $stmt = db()->prepare(
                "UPDATE academic_terms SET free_halls_calculated_at = UTC_TIMESTAMP()
                 WHERE id = ? AND is_current = 1 AND free_halls_calculated_at IS NULL"
            );
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $changed = $stmt->affected_rows === 1;
            $stmt->close();
            if (!$changed) {
                send_error("The semester changed or free halls were just calculated. Refresh the page.", 409);
            }

            $stmt = db()->prepare("CALL sp_rebuild_free_slots(?)");
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $stmt->close();

            send_json([
                "success"    => true,
                "message"    => $status['school'] !== null
                    ? "Free halls for {$status['semester_name']} have been calculated from the school timetable. Reps can now book them, and they update automatically as lectures are passed on or reclaimed."
                    : "Free halls for {$status['semester_name']} have been calculated from {$status['reps_uploaded']} timetables. Reps can now book them, and they update automatically as more timetables are uploaded.",
                "free_halls" => free_halls_status(),
            ]);
        }

        // Only a semester that isn't current and has no timetables can be deleted.
        public static function Delete(int $id){
            $term = self::findOrFail($id);
            if ((int)$term['is_current'] === 1) {
                send_error("{$term['name']} is the current semester. Make another semester current before deleting it.", 409);
            }
            if ((int)$term['timetables'] > 0) {
                send_error("{$term['name']} has timetables uploaded for it, so it can't be deleted.", 409);
            }
            $stmt = db()->prepare("DELETE FROM academic_terms WHERE id = ? AND is_current = 0");
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $stmt->close();
            send_json(["success" => true, "message" => "{$term['name']} has been deleted.", "terms" => self::all()]);
        }

        // ------------------------------------------------------------------

        private static function all(): array{
            $rows = db()->query(
                "SELECT t.id, t.name, t.start_date, t.end_date, t.is_current,
                        (SELECT COUNT(*) FROM timetable_uploads u WHERE u.term_id = t.id) AS timetables
                 FROM academic_terms t
                 ORDER BY t.start_date DESC"
            )->fetch_all(MYSQLI_ASSOC);
            return array_map(fn($r) => [
                "id"         => (int)$r['id'],
                "name"       => $r['name'],
                "start_date" => $r['start_date'],
                "end_date"   => $r['end_date'],
                "is_current" => (bool)$r['is_current'],
                "timetables" => (int)$r['timetables'],
            ], $rows);
        }

        private static function findOrFail(int $id): array{
            $stmt = db()->prepare(
                "SELECT t.id, t.name, t.is_current,
                        (SELECT COUNT(*) FROM timetable_uploads u WHERE u.term_id = t.id) AS timetables
                 FROM academic_terms t WHERE t.id = ?"
            );
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$row) {
                send_error("That semester no longer exists. Refresh the page.", 404);
            }
            return $row;
        }

        private static function currentId(): ?int{
            $row = db()->query("SELECT id FROM academic_terms WHERE is_current = 1 LIMIT 1")->fetch_assoc();
            return $row ? (int)$row['id'] : null;
        }

        // Two semesters can't share any day.
        private static function checkOverlap(string $start, string $end, ?int $exceptId){
            $except = $exceptId ?? 0;
            $stmt = db()->prepare(
                "SELECT name, start_date, end_date FROM academic_terms
                 WHERE id <> ? AND start_date <= ? AND end_date >= ? LIMIT 1"
            );
            $stmt->bind_param("iss", $except, $end, $start);
            $stmt->execute();
            $clash = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($clash) {
                send_error("These dates overlap {$clash['name']} ({$clash['start_date']} to {$clash['end_date']}). Semesters can't share any days.", 409);
            }
        }

        private static function runUnique(mysqli_stmt $stmt){
            try{
                $stmt->execute();
            }catch(mysqli_sql_exception $e){
                if ($e->getCode() === 1062) {
                    send_error("Another semester already has this name.", 409);
                }
                throw $e;
            }
        }
    }
?>
