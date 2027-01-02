<?php
    // Timetable rows: checking and saving what a rep (or, for the HTML backup, an admin)
    // submits after correcting the reader's result. Shared by both backends.
    //
    // A row: day, start_time, end_time, course_code, course_title, block, hall, lecturer.
    // Weekend rows are shown but not saved (free halls are worked out Monday to Friday).
    // A hall that matches none of the admin's halls is saved anyway ("hall not found"):
    // it can't make any hall busy, and the admin sees it on the Halls page. A clash with
    // another class's timetable is allowed: the hall then counts as busy for both.
    //
    // Needs db() and backend/shared/halls.php.

    require_once __DIR__ . '/halls.php';

    const TIMETABLE_MAX_ROWS = 80;
    const TIMETABLE_DAY_NAMES = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

    // A problem with what was submitted; the message is safe to show.
    class TimetableError extends RuntimeException {
        public function __construct(string $message, public readonly int $status = 422) {
            parent::__construct($message);
        }
    }

    // "Monday", "mon", "MON." -> 1. Null when not a day.
    function timetable_day(?string $text): ?int {
        $t = strtolower(trim(rtrim(trim($text ?? ''), '.')));
        foreach (TIMETABLE_DAY_NAMES as $n => $name) {
            if ($t !== '' && (strtolower($name) === $t || (strlen($t) >= 3 && str_starts_with(strtolower($name), $t)))) {
                return $n;
            }
        }
        return null;
    }

    // "9:30", "09:30", "13.30" -> "09:30". Null when not a time.
    function timetable_time(?string $text): ?string {
        if (!preg_match('/^\s*(\d{1,2})[:.](\d{2})\s*$/', $text ?? '', $m) || (int)$m[1] > 23 || (int)$m[2] > 59) {
            return null;
        }
        return sprintf('%02d:%02d', $m[1], $m[2]);
    }

    function timetable_text($value, int $max): string {
        return is_string($value) ? mb_substr(trim(preg_replace('/\s+/u', ' ', $value)), 0, $max) : '';
    }

    // The reader's result ({"timetable": [...]}) -> rows in our shape, unchecked.
    function timetable_rows_from_result(array $result): array {
        $rows = [];
        foreach (array_slice($result['timetable'] ?? [], 0, TIMETABLE_MAX_ROWS) as $r) {
            if (!is_array($r)) {
                continue;
            }
            $day = timetable_day($r['day'] ?? null);
            $rows[] = [
                "day"          => $day ? TIMETABLE_DAY_NAMES[$day] : timetable_text($r['day'] ?? '', 20),
                "start_time"   => timetable_time($r['start_time'] ?? null) ?? timetable_text($r['start_time'] ?? '', 10),
                "end_time"     => timetable_time($r['end_time'] ?? null) ?? timetable_text($r['end_time'] ?? '', 10),
                "course_code"  => timetable_text($r['course_code'] ?? '', 50),
                "course_title" => timetable_text($r['course_title'] ?? '', 150),
                "block"        => timetable_text($r['block'] ?? '', 100),
                "hall"         => timetable_text($r['hall'] ?? '', 100),
                "lecturer"     => timetable_text($r['lecturer'] ?? '', 120),
            ];
        }
        return $rows;
    }

    /**
     * Checks rows as submitted (or as read). Each row comes back cleaned, with "check":
     *   errors    what must be fixed before saving (empty = fine)
     *   weekend   Saturday/Sunday: shown, not saved
     *   hall      {found, name, block, hidden} when it matches one of the admin's halls, else {found: false}
     *   clashes   other classes' lectures in the same hall at an overlapping time
     *   overlaps  another row of this timetable in the same hall at an overlapping time
     * $repId: the rep whose timetable this is (their own current timetable isn't a clash).
     */
    function timetable_check_rows(array $input, ?int $repId): array {
        if (count($input) > TIMETABLE_MAX_ROWS) {
            throw new TimetableError("A timetable can have at most " . TIMETABLE_MAX_ROWS . " lectures.");
        }
        $termId = timetable_current_term();
        $rows = [];
        foreach (array_values($input) as $r) {
            if (!is_array($r)) {
                throw new TimetableError("The timetable rows were not understood.", 400);
            }
            $row = [
                "day"          => timetable_text($r['day'] ?? '', 20),
                "start_time"   => timetable_text($r['start_time'] ?? '', 10),
                "end_time"     => timetable_text($r['end_time'] ?? '', 10),
                "course_code"  => timetable_text($r['course_code'] ?? '', 50),
                "course_title" => timetable_text($r['course_title'] ?? '', 150),
                "block"        => timetable_text($r['block'] ?? '', 100),
                "hall"         => timetable_text($r['hall'] ?? '', 100),
                "lecturer"     => timetable_text($r['lecturer'] ?? '', 120),
            ];
            $errors = [];
            $day = timetable_day($row['day']);
            $start = timetable_time($row['start_time']);
            $end = timetable_time($row['end_time']);
            if ($day === null) {
                $errors[] = "Enter the day, e.g. Monday.";
            } else {
                $row['day'] = TIMETABLE_DAY_NAMES[$day];
            }
            if ($start === null || $end === null) {
                $errors[] = ($row['start_time'] === '' || $row['end_time'] === '')
                    ? "Enter both the start and end times, e.g. 08:00."
                    : "Enter the times as hours and minutes, e.g. 08:00.";
            } elseif ($end <= $start) {
                $errors[] = "The end time must be after the start time.";
            } else {
                $row['start_time'] = $start;
                $row['end_time'] = $end;
            }
            if ($row['course_code'] === '') {
                $errors[] = "Enter the course code.";
            }
            if ($row['hall'] === '') {
                $errors[] = "Enter the hall.";
            }

            $weekend = $day !== null && $day > 5;
            $hall = ["found" => false];
            $clashes = [];
            if (!$weekend && $row['hall'] !== '') {
                $hallId = match_hall($row['block'], $row['hall']);
                if ($hallId !== null) {
                    $hall = timetable_hall_info($hallId);
                    if ($termId !== null && $day !== null && empty($errors)) {
                        $clashes = timetable_clashes($termId, $hallId, $day, $start, $end, $repId);
                    }
                }
                $row['_hall_id'] = $hallId;
            }
            $row['_day'] = $day;
            $row['check'] = [
                "errors"   => $errors,
                "weekend"  => $weekend,
                "hall"     => $hall,
                "clashes"  => $clashes,
                "overlaps" => false,
            ];
            $rows[] = $row;
        }

        // Two rows of this timetable in the same hall at the same time.
        foreach ($rows as $i => $a) {
            foreach ($rows as $j => $b) {
                if ($i !== $j && empty($a['check']['errors']) && empty($b['check']['errors']) && !$a['check']['weekend']
                    && $a['_day'] === $b['_day'] && place_key($a['block'] . $a['hall']) === place_key($b['block'] . $b['hall'])
                    && $a['start_time'] < $b['end_time'] && $b['start_time'] < $a['end_time']) {
                    $rows[$i]['check']['overlaps'] = true;
                }
            }
        }
        return $rows;
    }

    // The checked rows without the internal fields, for the page.
    function timetable_public_rows(array $checked): array {
        return array_map(function ($r) {
            unset($r['_hall_id'], $r['_day']);
            return $r;
        }, $checked);
    }

    /**
     * Saves checked rows as the rep's current timetable for the current semester, in one
     * transaction: the upload becomes verified and current, older uploads stop counting,
     * and lectures passed on from the old timetable are dropped. Then the free halls are
     * worked out again. Returns a summary.
     */
    function timetable_save(int $uploadId, int $repId, array $checked, bool $onboardRep): array {
        foreach ($checked as $r) {
            if (!empty($r['check']['errors'])) {
                throw new TimetableError("Some lectures still need fixing (marked in red) before the timetable can be saved.");
            }
        }
        $weekday = array_values(array_filter($checked, fn($r) => !$r['check']['weekend']));
        if (count($weekday) === 0) {
            throw new TimetableError("Add at least one Monday to Friday lecture before saving.");
        }

        $conn = db();
        $conn->begin_transaction();
        try {
            $stmt = $conn->prepare(
                "SELECT id, term_id, status FROM timetable_uploads WHERE id = ? AND rep_id = ? FOR UPDATE"
            );
            $stmt->bind_param("ii", $uploadId, $repId);
            $stmt->execute();
            $upload = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$upload) {
                throw new TimetableError("That upload no longer exists. Upload the timetable again.", 404);
            }
            if ($upload['status'] !== 'extracted') {
                throw new TimetableError($upload['status'] === 'verified'
                    ? "This timetable has already been saved."
                    : "This upload isn't ready to save. Upload the timetable again.", 409);
            }
            $termId = (int)$upload['term_id'];

            $stmt = $conn->prepare(
                "INSERT INTO timetable_entries
                    (upload_id, day_of_week, start_time, end_time, course_code_raw, course_title_raw,
                     hall_id, block_raw, hall_raw, block_key, hall_key, lecturer_name)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            foreach ($weekday as $r) {
                $day = $r['_day'];
                $hallId = $r['_hall_id'] ?? null;
                $title = $r['course_title'] === '' ? null : $r['course_title'];
                $block = $r['block'] === '' ? null : $r['block'];
                $lecturer = $r['lecturer'] === '' ? null : $r['lecturer'];
                $bk = block_key($r['block']);
                $hk = place_key($r['hall']);
                $stmt->bind_param("iissssisssss", $uploadId, $day, $r['start_time'], $r['end_time'],
                    $r['course_code'], $title, $hallId, $block, $r['hall'], $bk, $hk, $lecturer);
                $stmt->execute();
            }
            $stmt->close();

            // Passed-on lectures belong to the timetable being replaced.
            $stmt = $conn->prepare(
                "DELETE r FROM lecture_releases r
                 JOIN timetable_entries e ON e.id = r.entry_id
                 JOIN timetable_uploads u ON u.id = e.upload_id
                 WHERE u.rep_id = ? AND u.term_id = ? AND u.id <> ?"
            );
            $stmt->bind_param("iii", $repId, $termId, $uploadId);
            $stmt->execute();
            $releasesDropped = $stmt->affected_rows;
            $stmt->close();

            $stmt = $conn->prepare("UPDATE timetable_uploads SET is_current = 0 WHERE rep_id = ? AND term_id = ? AND id <> ?");
            $stmt->bind_param("iii", $repId, $termId, $uploadId);
            $stmt->execute();
            $replaced = $stmt->affected_rows > 0;
            $stmt->close();

            $stmt = $conn->prepare(
                "UPDATE timetable_uploads SET status = 'verified', is_current = 1, processed_at = UTC_TIMESTAMP() WHERE id = ?"
            );
            $stmt->bind_param("i", $uploadId);
            $stmt->execute();
            $stmt->close();

            if ($onboardRep) {
                $stmt = $conn->prepare("UPDATE course_reps SET onboarded_at = COALESCE(onboarded_at, UTC_TIMESTAMP()) WHERE id = ?");
                $stmt->bind_param("i", $repId);
                $stmt->execute();
                $stmt->close();
            }
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            throw $e;
        }

        $stmt = $conn->prepare("CALL sp_rebuild_free_slots(?)");
        $stmt->bind_param("i", $termId);
        $stmt->execute();
        $stmt->close();

        return [
            "saved"             => count($weekday),
            "weekend_skipped"   => count($checked) - count($weekday),
            "halls_not_found"   => count(array_filter($weekday, fn($r) => ($r['_hall_id'] ?? null) === null)),
            "clashes"           => count(array_filter($weekday, fn($r) => !empty($r['check']['clashes']))),
            "replaced"          => $replaced,
            "releases_dropped"  => $releasesDropped,
        ];
    }

    // ------------------------------------------------------------------

    // "Computing Year 3" from academics.php; "another class" when the rep was deleted.
    function timetable_class_name(?string $dept, ?string $cohort): string {
        if ($dept === null) {
            return 'another class';
        }
        static $a = null;
        $a ??= require __DIR__ . '/academics.php';
        $d = $a['departments'][$dept]['short'] ?? $a['departments'][$dept]['name'] ?? $dept;
        $c = $a['cohorts'][$cohort]['short'] ?? $a['cohorts'][$cohort]['name'] ?? $cohort;
        return trim("$d $c");
    }

    function timetable_current_term(): ?int {
        $row = db()->query("SELECT id FROM academic_terms WHERE is_current = 1 LIMIT 1")->fetch_assoc();
        return $row ? (int)$row['id'] : null;
    }

    function timetable_hall_info(int $hallId): array {
        $stmt = db()->prepare(
            "SELECT h.name, bl.name AS block_name,
                    (h.is_restricted = 1 OR bl.is_restricted = 1 OR COALESCE(fl.is_restricted, 0) = 1) AS hidden
             FROM halls h JOIN blocks bl ON bl.id = h.block_id LEFT JOIN floors fl ON fl.id = h.floor_id
             WHERE h.id = ?"
        );
        $stmt->bind_param("i", $hallId);
        $stmt->execute();
        $h = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return ["found" => true, "name" => $h['name'], "block" => $h['block_name'], "hidden" => (bool)$h['hidden']];
    }

    // Other classes' current lectures in this hall that overlap [start, end) on this day.
    function timetable_clashes(int $termId, int $hallId, int $day, string $start, string $end, ?int $repId): array {
        $exclude = $repId ?? 0;
        $stmt = db()->prepare(
            "SELECT e.course_code_raw, e.start_time, e.end_time, r.full_name, r.department_code, r.cohort_code
             FROM timetable_entries e
             JOIN timetable_uploads u ON u.id = e.upload_id
                  AND u.term_id = ? AND u.is_current = 1 AND u.status = 'verified'
             LEFT JOIN course_reps r ON r.id = u.rep_id
             WHERE e.hall_id = ? AND e.day_of_week = ? AND e.start_time < ? AND e.end_time > ?
               AND (u.rep_id IS NULL OR u.rep_id <> ?)
               AND NOT EXISTS (SELECT 1 FROM lecture_releases lr WHERE lr.entry_id = e.id)
             LIMIT 5"
        );
        $endFull = "$end:00";
        $startFull = "$start:00";
        $stmt->bind_param("iiissi", $termId, $hallId, $day, $endFull, $startFull, $exclude);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return array_map(fn($c) => [
            "course" => $c['course_code_raw'],
            "start"  => substr($c['start_time'], 0, 5),
            "end"    => substr($c['end_time'], 0, 5),
            "class"  => timetable_class_name($c['department_code'], $c['cohort_code']),
        ], $rows);
    }
?>
