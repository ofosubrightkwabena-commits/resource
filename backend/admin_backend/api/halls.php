<?php
    require_once __DIR__ . '/../db/config.php';
    require_once __DIR__ . '/../helpers/json.php';
    require_once __DIR__ . '/../../shared/halls.php';

    // Halls page: the admin's blocks, floors and halls (with their Restricted switches), the
    // timetable halls that matched none of them, and timetable clashes.
    // Every change links any rows that now match and works out the free halls again.
    class Places{
        const DAY_NAMES = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

        public static function ListAll(){
            send_json(["success" => true] + self::state());
        }

        // ------------------------------------------------------------ blocks

        public static function CreateBlock(string $name, bool $restricted, ?string $note){
            $key = self::blockKeyOrFail($name);
            self::refuseSameBlock($key, 0);
            $stmt = db()->prepare("INSERT INTO blocks (name, name_key, is_restricted, note) VALUES (?, ?, ?, ?)");
            $r = (int)$restricted;
            $stmt->bind_param("ssis", $name, $key, $r, $note);
            self::runUnique($stmt, "{$name} already exists.");
            $stmt->close();
            self::changed("{$name} has been added." . ($restricted ? " It is restricted, so its halls won't be listed as free." : ""));
        }

        public static function UpdateBlock(int $id, string $name, bool $restricted, ?string $note){
            $old = self::findBlock($id);
            $key = self::blockKeyOrFail($name);
            self::refuseSameBlock($key, $id);
            $stmt = db()->prepare("UPDATE blocks SET name = ?, name_key = ?, is_restricted = ?, note = ? WHERE id = ?");
            $r = (int)$restricted;
            $stmt->bind_param("ssisi", $name, $key, $r, $note, $id);
            self::runUnique($stmt, "Another block is already called {$name}.");
            $stmt->close();
            $message = "{$name} has been updated.";
            if ($restricted && !(int)$old['is_restricted']) {
                $message = "{$name} is now restricted: its halls are no longer listed as free. Bookings already made for today are kept.";
            } elseif (!$restricted && (int)$old['is_restricted']) {
                $message = "{$name} is no longer restricted: its halls are listed as free again (except restricted floors and halls).";
            }
            self::changed($message);
        }

        public static function DeleteBlock(int $id){
            $block = self::findBlock($id);
            if ((int)$block['halls'] > 0) {
                send_error("{$block['name']} still has halls. Delete or move them first.", 409);
            }
            $stmt = db()->prepare("DELETE FROM blocks WHERE id = ?");
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $stmt->close();
            self::changed("{$block['name']} has been deleted.");
        }

        // ------------------------------------------------------------ halls

        public static function CreateHall(int $blockId, ?int $floorId, string $name, bool $restricted, ?string $note){
            $block = self::findBlock($blockId);
            self::checkFloor($floorId, $blockId);
            $key = self::hallKeyOrFail($name);
            $stmt = db()->prepare("INSERT INTO halls (block_id, floor_id, name, name_key, is_restricted, note) VALUES (?, ?, ?, ?, ?, ?)");
            $r = (int)$restricted;
            $stmt->bind_param("iissis", $blockId, $floorId, $name, $key, $r, $note);
            self::runUnique($stmt, "{$block['name']} already has a hall with this name (names are compared without capitals, spaces or punctuation).");
            $stmt->close();
            self::changed("{$name} has been added to {$block['name']}.");
        }

        public static function UpdateHall(int $id, int $blockId, ?int $floorId, string $name, bool $restricted, ?string $note){
            $old = self::findHall($id);
            $block = self::findBlock($blockId);
            $floor = self::checkFloor($floorId, $blockId);
            $key = self::hallKeyOrFail($name);
            $stmt = db()->prepare("UPDATE halls SET block_id = ?, floor_id = ?, name = ?, name_key = ?, is_restricted = ?, note = ? WHERE id = ?");
            $r = (int)$restricted;
            $stmt->bind_param("iissisi", $blockId, $floorId, $name, $key, $r, $note, $id);
            self::runUnique($stmt, "{$block['name']} already has a hall with this name (names are compared without capitals, spaces or punctuation).");
            $stmt->close();
            $message = "{$name} ({$block['name']}) has been updated.";
            if ($restricted && !(int)$old['is_restricted']) {
                $message = "{$name} is now restricted: it is no longer listed as free. Bookings already made for today are kept.";
            } elseif (!$restricted && (int)$old['is_restricted']) {
                $message = "{$name} is no longer restricted." . match(true) {
                    (bool)(int)$block['is_restricted'] => " Its block {$block['name']} is still restricted, so it stays hidden.",
                    $floor !== null && (int)$floor['is_restricted'] === 1 => " Its floor {$floor['name']} is still restricted, so it stays hidden.",
                    default => " It is listed as free again.",
                };
            }
            self::changed($message);
        }

        // A hall that has been booked is kept for the booking history: restrict it instead.
        // Timetable rows that pointed to it become "not found" until they match another hall.
        public static function DeleteHall(int $id){
            $hall = self::findHall($id);
            if ((int)$hall['bookings'] > 0) {
                send_error("{$hall['name']} has bookings in its history, so it can't be deleted. Switch on Restricted to hide it instead.", 409);
            }
            $conn = db();
            $conn->begin_transaction();
            try{
                $stmt = $conn->prepare("DELETE FROM hall_free_slots WHERE hall_id = ?");
                $stmt->bind_param("i", $id);
                $stmt->execute();
                $stmt->close();
                $stmt = $conn->prepare("DELETE FROM halls WHERE id = ?");
                $stmt->bind_param("i", $id);
                $stmt->execute();
                $stmt->close();
                $conn->commit();
            }catch(Throwable $e){
                $conn->rollback();
                throw $e;
            }
            self::changed("{$hall['name']} ({$hall['block_name']}) has been deleted.");
        }

        // ------------------------------------------------------------ floors

        public static function CreateFloor(int $blockId, string $name, bool $restricted, ?string $note){
            $block = self::findBlock($blockId);
            $key = self::floorKeyOrFail($name);
            $stmt = db()->prepare("INSERT INTO floors (block_id, name, name_key, is_restricted, note) VALUES (?, ?, ?, ?, ?)");
            $r = (int)$restricted;
            $stmt->bind_param("issis", $blockId, $name, $key, $r, $note);
            self::runUnique($stmt, "{$block['name']} already has a floor with this name.");
            $stmt->close();
            self::changed("{$name} has been added to {$block['name']}." . ($restricted ? " It is restricted, so halls on it won't be listed as free." : ""));
        }

        public static function UpdateFloor(int $id, string $name, bool $restricted, ?string $note){
            $old = self::findFloor($id);
            $key = self::floorKeyOrFail($name);
            $stmt = db()->prepare("UPDATE floors SET name = ?, name_key = ?, is_restricted = ?, note = ? WHERE id = ?");
            $r = (int)$restricted;
            $stmt->bind_param("ssisi", $name, $key, $r, $note, $id);
            self::runUnique($stmt, "{$old['block_name']} already has a floor with this name.");
            $stmt->close();
            $message = "{$name} ({$old['block_name']}) has been updated.";
            if ($restricted && !(int)$old['is_restricted']) {
                $message = "{$name} of {$old['block_name']} is now restricted: halls on it are no longer listed as free. Bookings already made for today are kept.";
            } elseif (!$restricted && (int)$old['is_restricted']) {
                $message = "{$name} of {$old['block_name']} is no longer restricted: its halls are listed as free again (except restricted halls"
                    . ((int)$old['block_restricted'] ? ", and its block is still restricted" : "") . ").";
            }
            self::changed($message);
        }

        // Only an empty floor can be deleted, so a restricted floor's halls never
        // become bookable by accident.
        public static function DeleteFloor(int $id){
            $floor = self::findFloor($id);
            if ((int)$floor['halls'] > 0) {
                send_error("{$floor['name']} still has halls on it. Move them to another floor (or to no floor) first.", 409);
            }
            $stmt = db()->prepare("DELETE FROM floors WHERE id = ?");
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $stmt->close();
            self::changed("{$floor['name']} ({$floor['block_name']}) has been deleted.");
        }

        // "Link to a hall": a spelling found on timetables means one of the admin's halls.
        // Saved, so later timetables with the same spelling are linked too.
        public static function LinkUnmatched(string $blockKey, string $hallKey, int $hallId){
            $hall = self::findHall($hallId);
            if ($hallKey === '') {
                send_error("The request was not understood.", 400);
            }
            $stmt = db()->prepare(
                "INSERT INTO hall_aliases (hall_id, block_key, hall_key) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE hall_id = VALUES(hall_id)"
            );
            $stmt->bind_param("iss", $hallId, $blockKey, $hallKey);
            $stmt->execute();
            $stmt->close();
            self::changed("Linked to {$hall['name']} ({$hall['block_name']}).");
        }

        // ------------------------------------------------------------------

        private static function changed(string $message){
            $linked = relink_unmatched_entries();
            rebuild_current_free_slots();
            if ($linked > 0) {
                $message .= " {$linked} timetable " . ($linked === 1 ? "lecture was" : "lectures were") . " linked to it.";
            }
            send_json(["success" => true, "message" => $message] + self::state());
        }

        private static function state(): array{
            return [
                "blocks"    => self::blocks(),
                "unmatched" => self::unmatched(),
                "clashes"   => self::clashes(),
            ];
        }

        private static function blocks(): array{
            $blocks = [];
            foreach (db()->query("SELECT id, name, is_restricted, note FROM blocks ORDER BY name")->fetch_all(MYSQLI_ASSOC) as $b) {
                $blocks[(int)$b['id']] = [
                    "id"            => (int)$b['id'],
                    "name"          => $b['name'],
                    "is_restricted" => (bool)$b['is_restricted'],
                    "note"          => $b['note'],
                    "floors"        => [],
                    "halls"         => [],
                ];
            }
            $floors = db()->query(
                "SELECT f.id, f.block_id, f.name, f.is_restricted, f.note,
                        (SELECT COUNT(*) FROM halls h WHERE h.floor_id = f.id) AS halls
                 FROM floors f ORDER BY f.name"
            )->fetch_all(MYSQLI_ASSOC);
            foreach ($floors as $f) {
                if (isset($blocks[(int)$f['block_id']])) {
                    $blocks[(int)$f['block_id']]["floors"][] = [
                        "id"            => (int)$f['id'],
                        "name"          => $f['name'],
                        "is_restricted" => (bool)$f['is_restricted'],
                        "note"          => $f['note'],
                        "halls"         => (int)$f['halls'],
                    ];
                }
            }
            $termId = self::currentTermId() ?? 0;
            $stmt = db()->prepare(
                "SELECT h.id, h.block_id, h.floor_id, h.name, h.is_restricted, h.note,
                        (SELECT COUNT(*) FROM bookings bk WHERE bk.hall_id = h.id) AS bookings,
                        -- a shared lecture (same day, times and course) counts once
                        (SELECT COUNT(DISTINCT e.day_of_week, e.start_time, e.end_time, e.course_key)
                         FROM timetable_entries e
                         JOIN timetable_uploads u ON u.id = e.upload_id
                              AND u.term_id = ? AND u.is_current = 1 AND u.status = 'verified'
                         WHERE e.hall_id = h.id) AS lectures
                 FROM halls h ORDER BY h.name"
            );
            $stmt->bind_param("i", $termId);
            $stmt->execute();
            foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $h) {
                $blockId = (int)$h['block_id'];
                if (!isset($blocks[$blockId])) {
                    continue;
                }
                $blocks[$blockId]["halls"][] = [
                    "id"            => (int)$h['id'],
                    "block_id"      => $blockId,
                    "floor_id"      => $h['floor_id'] === null ? null : (int)$h['floor_id'],
                    "name"          => $h['name'],
                    "is_restricted" => (bool)$h['is_restricted'],
                    "note"          => $h['note'],
                    "bookings"      => (int)$h['bookings'],
                    "lectures"      => (int)$h['lectures'],
                ];
            }
            $stmt->close();
            return array_values($blocks);
        }

        // Halls named on current timetables that match none of the admin's halls,
        // grouped by spelling, with the classes whose timetables name them.
        private static function unmatched(): array{
            $termId = self::currentTermId();
            if ($termId === null) {
                return [];
            }
            $stmt = db()->prepare(
                "SELECT e.block_key, e.hall_key,
                        MIN(e.block_raw) AS block_raw, MIN(e.hall_raw) AS hall_raw,
                        COUNT(DISTINCT e.day_of_week, e.start_time, e.end_time, e.course_key) AS lectures,
                        GROUP_CONCAT(DISTINCT CONCAT_WS('|', COALESCE(r.full_name,
                                         IF(u.source = 'school_html', 'School timetable', 'Deleted rep')), r.department_code, r.cohort_code)
                                     ORDER BY r.full_name SEPARATOR ';;') AS classes
                 FROM timetable_entries e
                 JOIN timetable_uploads u ON u.id = e.upload_id
                      AND u.term_id = ? AND u.is_current = 1 AND u.status = 'verified'
                 LEFT JOIN course_reps r ON r.id = u.rep_id
                 WHERE e.hall_id IS NULL AND e.hall_key <> ''
                 GROUP BY e.block_key, e.hall_key
                 ORDER BY block_raw, hall_raw"
            );
            $stmt->bind_param("i", $termId);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
            return array_map(fn($r) => [
                "block_key" => $r['block_key'],
                "hall_key"  => $r['hall_key'],
                "block"     => $r['block_raw'],
                "hall"      => $r['hall_raw'],
                "lectures"  => (int)$r['lectures'],
                "classes"   => self::classList($r['classes']),
            ], $rows);
        }

        private static function clashes(): array{
            $termId = self::currentTermId();
            if ($termId === null) {
                return [];
            }
            $stmt = db()->prepare(
                "SELECT c.block_name, c.hall_name, c.day_of_week,
                        c.course_a, c.start_a, c.end_a, ra.full_name AS rep_a, ra.department_code AS dept_a, ra.cohort_code AS cohort_a, c.source_a,
                        c.course_b, c.start_b, c.end_b, rb.full_name AS rep_b, rb.department_code AS dept_b, rb.cohort_code AS cohort_b, c.source_b
                        , c.entry_a_id, c.entry_b_id
                 FROM v_timetable_clashes c
                 LEFT JOIN course_reps ra ON ra.id = c.rep_a_id
                 LEFT JOIN course_reps rb ON rb.id = c.rep_b_id
                 WHERE c.term_id = ?
                 ORDER BY c.day_of_week, c.start_a"
            );
            $stmt->bind_param("i", $termId);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
            $side = fn($r, $s) => [
                "course" => $r["course_$s"],
                "start"  => substr($r["start_$s"], 0, 5),
                "end"    => substr($r["end_$s"], 0, 5),
                "rep"    => $r["rep_$s"] ?? ($r["source_$s"] === 'school_html' ? 'School timetable' : 'Deleted rep'),
                "class"  => $r["source_$s"] === 'school_html' ? self::schoolGroups((int)$r["entry_{$s}_id"]) : self::className($r["dept_$s"], $r["cohort_$s"]),
            ];
            return array_map(fn($r) => [
                "block" => $r['block_name'],
                "hall"  => $r['hall_name'],
                "day"   => self::DAY_NAMES[(int)$r['day_of_week']] ?? '',
                "a"     => $side($r, 'a'),
                "b"     => $side($r, 'b'),
            ], $rows);
        }

        // The class groups of a school timetable lecture, e.g. "100L-BACOMM, 100L-BAPR".
        private static function schoolGroups(int $entryId): string{
            $stmt = db()->prepare(
                "SELECT GROUP_CONCAT(g.name ORDER BY g.name SEPARATOR ', ') AS names
                 FROM timetable_entry_groups eg JOIN timetable_groups g ON g.id = eg.group_id WHERE eg.entry_id = ?"
            );
            $stmt->bind_param("i", $entryId);
            $stmt->execute();
            $names = $stmt->get_result()->fetch_assoc()['names'] ?? null;
            $stmt->close();
            return $names ?: 'School timetable';
        }

        private static function classList(?string $joined): array{
            $list = [];
            foreach (array_filter(explode(';;', $joined ?? '')) as $item) {
                [$name, $dept, $cohort] = array_pad(explode('|', $item), 3, null);
                $list[] = ["rep" => $name, "class" => self::className($dept, $cohort)];
            }
            return $list;
        }

        // "FCIS L300", using the short names from academics.php when there are any.
        private static function className(?string $dept, ?string $cohort): string{
            if ($dept === null) {
                return '';
            }
            $a = academics();
            $d = $a['departments'][$dept]['short'] ?? $dept;
            $c = $a['cohorts'][$cohort]['short'] ?? $cohort;
            return trim("$d $c");
        }

        private static function currentTermId(): ?int{
            $row = db()->query("SELECT id FROM academic_terms WHERE is_current = 1 LIMIT 1")->fetch_assoc();
            return $row ? (int)$row['id'] : null;
        }

        private static function findBlock(int $id): array{
            $stmt = db()->prepare("SELECT b.id, b.name, b.is_restricted, (SELECT COUNT(*) FROM halls h WHERE h.block_id = b.id) AS halls FROM blocks b WHERE b.id = ?");
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$row) {
                send_error("That block no longer exists. Refresh the page.", 404);
            }
            return $row;
        }

        private static function findFloor(int $id): array{
            $stmt = db()->prepare(
                "SELECT f.id, f.block_id, f.name, f.is_restricted, bl.name AS block_name, bl.is_restricted AS block_restricted,
                        (SELECT COUNT(*) FROM halls h WHERE h.floor_id = f.id) AS halls
                 FROM floors f JOIN blocks bl ON bl.id = f.block_id WHERE f.id = ?"
            );
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$row) {
                send_error("That floor no longer exists. Refresh the page.", 404);
            }
            return $row;
        }

        // A hall's floor must be one of its own block's floors (or none).
        private static function checkFloor(?int $floorId, int $blockId): ?array{
            if ($floorId === null) {
                return null;
            }
            $floor = self::findFloor($floorId);
            if ((int)$floor['block_id'] !== $blockId) {
                send_error("{$floor['name']} is a floor of {$floor['block_name']}, not of this hall's block. Choose one of the block's floors.", 422);
            }
            return $floor;
        }

        private static function floorKeyOrFail(string $name): string{
            $key = place_key($name);
            if ($key === '') {
                send_error("Enter the floor's name, e.g. 2ND FLOOR.", 422);
            }
            return $key;
        }

        private static function findHall(int $id): array{
            $stmt = db()->prepare(
                "SELECT h.id, h.name, h.is_restricted, bl.name AS block_name,
                        (SELECT COUNT(*) FROM bookings bk WHERE bk.hall_id = h.id) AS bookings
                 FROM halls h JOIN blocks bl ON bl.id = h.block_id WHERE h.id = ?"
            );
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$row) {
                send_error("That hall no longer exists. Refresh the page.", 404);
            }
            return $row;
        }

        private static function blockKeyOrFail(string $name): string{
            $key = block_key($name);
            if ($key === '') {
                send_error("Enter the block's name, e.g. BLOCK D.", 422);
            }
            return $key;
        }

        // "D" and "BLOCK D" are the same block.
        private static function refuseSameBlock(string $key, int $exceptId){
            $stmt = db()->prepare("SELECT name FROM blocks WHERE name_key = ? AND id <> ?");
            $stmt->bind_param("si", $key, $exceptId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($row) {
                send_error("{$row['name']} is already in the list (block names are compared without capitals, spaces, punctuation or the word BLOCK).", 409);
            }
        }

        private static function hallKeyOrFail(string $name): string{
            $key = place_key($name);
            if ($key === '') {
                send_error("Enter the hall's name, e.g. 2ND FLOOR HALL A.", 422);
            }
            return $key;
        }

        private static function runUnique(mysqli_stmt $stmt, string $duplicateMessage){
            try{
                $stmt->execute();
            }catch(mysqli_sql_exception $e){
                if ($e->getCode() === 1062) {
                    send_error($duplicateMessage, 409);
                }
                throw $e;
            }
        }
    }
?>
