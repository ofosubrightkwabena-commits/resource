<?php
    require_once __DIR__ . '/../db/config.php';
    require_once __DIR__ . '/../helpers/json.php';
    require_once __DIR__ . '/../../shared/booking_rules.php';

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

            $message = "{$term['name']} is now the current semester.";
            if ((int)$term['timetables'] === 0) {
                $message .= " It has no timetables yet, so every hall shows as free until timetables are uploaded for it.";
            }
            send_json(["success" => true, "message" => $message, "terms" => self::all()]);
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
