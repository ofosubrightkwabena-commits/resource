<?php
    // The school timetable import (the admin's "HTML backup"), shared by both backends.
    //
    // Optional. The normal cycle (reps upload screenshots, the admin clicks "Calculate
    // free halls" at 20 reps) works without it. At any time the admin may upload the
    // school's whole timetable page (FET export: one table per class group). Saving it:
    //   - makes it the semester's only source: reps' screenshots stop counting (they stay
    //     stored) and reps pick their class group instead of uploading;
    //   - merges shared lectures (same day, times, hall and course in several groups);
    //   - adds the venues the admin hasn't got to the Halls page (block and floor taken
    //     from the name; rooms with no block go under OTHER ROOMS, not restricted);
    //   - makes "Calculate free halls" clickable at once (the admin still clicks it);
    //   - moves passed-on lectures to the matching school lecture (same day, times,
    //     hall and course); the others are dropped and their rep is notified.
    // Today's bookings are not touched. A newer file replaces the import the same way.
    //
    // A rep's class group is a school_group upload holding a copy of the group's
    // lectures, so their timetable, "Pass it on" and "Reclaim" work as with a screenshot.
    //
    // Needs db(), backend/shared/halls.php and backend/shared/timetables.php.

    require_once __DIR__ . '/halls.php';
    require_once __DIR__ . '/timetables.php';

    const SCHOOL_MAX_BYTES = 5 * 1024 * 1024;
    const SCHOOL_OTHER_BLOCK = 'OTHER ROOMS';
    const SCHOOL_MAX_WARNINGS = 20;

    // The semester's current (saved) import, or null:
    // {id, original_name, imported_at (UTC), classes, lectures}.
    function school_import(int $termId): ?array {
        $stmt = db()->prepare(
            "SELECT u.id, u.original_name, u.processed_at,
                    (SELECT COUNT(*) FROM timetable_groups g WHERE g.upload_id = u.id) AS classes,
                    (SELECT COUNT(*) FROM timetable_entries e WHERE e.upload_id = u.id) AS lectures
             FROM timetable_uploads u
             WHERE u.term_id = ? AND u.source = 'school_html' AND u.is_current = 1 AND u.status = 'verified'
             ORDER BY u.id DESC LIMIT 1"
        );
        $stmt->bind_param("i", $termId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) {
            return null;
        }
        return [
            "id"            => (int)$row['id'],
            "original_name" => $row['original_name'],
            "imported_at"   => $row['processed_at'],
            "classes"       => (int)$row['classes'],
            "lectures"      => (int)$row['lectures'],
        ];
    }

    // ------------------------------------------------------------------
    // Reading the reader's result
    // ------------------------------------------------------------------

    /**
     * The reader's {"groups": [{name, timetable, warnings}]} -> what will be saved:
     *   groups    group key (the name in capitals) => {name, name_key, lectures: [lecture key, ...]}
     *   lectures  key => {day, start_time, end_time, course_code, course_title, block, hall,
     *                     lecturer, block_key, hall_key, course_key, groups: [name_key, ...]}
     *             one per distinct lecture: a shared lecture once, with all its groups' keys
     *   counts    rows, weekend (not saved), no_venue (not saved), invalid (not saved)
     *   warnings  the reader's notes, without repeats and without FET's footer
     */
    function school_parse(array $result): array {
        $groups = [];
        $lectures = [];
        $counts = ["rows" => 0, "weekend" => 0, "no_venue" => 0, "invalid" => 0];
        $warnings = [];
        $number = 0;
        foreach ($result['groups'] ?? [] as $g) {
            if (!is_array($g)) {
                continue;
            }
            $number++;
            $name = timetable_text($g['name'] ?? '', 100);
            if ($name === '' || place_key($name) === '') {
                $name = "Class $number";
            }
            $gk = mb_strtoupper($name, 'UTF-8');
            $groups[$gk] ??= ["name" => $name, "name_key" => place_key($name), "lectures" => []];

            foreach ($g['warnings'] ?? [] as $w) {
                $w = timetable_text($w, 255);
                if ($w !== '' && stripos($w, 'generated with FET') === false
                    && stripos($w, 'No identifiable lecture entries') === false) {
                    $warnings[$w] = true;
                }
            }
            foreach ($g['timetable'] ?? [] as $r) {
                if (!is_array($r)) {
                    continue;
                }
                $counts['rows']++;
                $day = timetable_day($r['day'] ?? null);
                $start = timetable_time($r['start_time'] ?? null);
                $end = timetable_time($r['end_time'] ?? null);
                if ($day === null || $start === null || $end === null || $end <= $start) {
                    $counts['invalid']++;
                    continue;
                }
                if ($day > 5) {
                    $counts['weekend']++;
                    continue;
                }
                $hall = timetable_text($r['hall'] ?? '', 100);
                if (place_key($hall) === '') {
                    $counts['no_venue']++;
                    continue;
                }
                $block = timetable_text($r['block'] ?? '', 100);
                $code = timetable_text($r['course_code'] ?? '', 50);
                $bk = block_key($block);
                $hk = place_key($hall);
                $ck = place_key($code);
                $key = "$day|$start|$end|$bk|$hk|$ck";
                if (!isset($lectures[$key])) {
                    $title = timetable_text($r['course_title'] ?? '', 150);
                    $lecturer = timetable_text($r['lecturer'] ?? '', 120);
                    $lectures[$key] = [
                        "day" => $day, "start_time" => $start, "end_time" => $end,
                        "course_code" => $code, "course_title" => $title, "block" => $block, "hall" => $hall,
                        "lecturer" => $lecturer, "block_key" => $bk, "hall_key" => $hk, "course_key" => $ck,
                        "groups" => [],
                    ];
                }
                if (!in_array($gk, $lectures[$key]['groups'], true)) {
                    $lectures[$key]['groups'][] = $gk;
                    $groups[$gk]['lectures'][] = $key;
                }
            }
        }
        ksort($groups, SORT_NATURAL);
        return [
            "groups"   => $groups,
            "lectures" => $lectures,
            "counts"   => $counts,
            "warnings" => array_keys($warnings),
        ];
    }

    // "2ND FLOOR HALL A" -> "2ND FLOOR", "GROUND FLOOR LAB" -> "GROUND FLOOR", else null.
    function school_floor_name(string $hall): ?string {
        if (preg_match('/^\s*((?:GROUND|FIRST|SECOND|THIRD|FOURTH|FIFTH|SIXTH|SEVENTH|\d+\s*(?:ST|ND|RD|TH)?)\s+FLOOR)\b/i', $hall, $m)) {
            return place_name($m[1]);
        }
        return null;
    }

    /**
     * The venues of the lectures: key "block_key|hall_key" => {block, hall, lectures,
     * hall_id (the admin's hall, or null = will be added), block_name and floor_name
     * (where a new hall goes), hidden (the admin's hall or the block/floor it goes into
     * is restricted, so it won't show in Browse Halls)}.
     */
    function school_venues(array $lectures): array {
        $venues = [];
        foreach ($lectures as $l) {
            $vk = $l['block_key'] . '|' . $l['hall_key'];
            if (isset($venues[$vk])) {
                $venues[$vk]['lectures']++;
                continue;
            }
            $venues[$vk] = ["block" => $l['block'], "hall" => $l['hall'], "lectures" => 1];
        }
        foreach ($venues as $vk => $v) {
            $hallId = match_hall($v['block'], $v['hall']);
            $blockName = $v['block'] !== '' ? place_name($v['block']) : SCHOOL_OTHER_BLOCK;
            $floorName = school_floor_name($v['hall']);
            if ($hallId !== null) {
                $info = timetable_hall_info($hallId);
                $venues[$vk] += ["hall_id" => $hallId, "block_name" => $info['block'], "hall_name" => $info['name'],
                                 "floor_name" => null, "hidden" => $info['hidden']];
                continue;
            }
            // A new hall: hidden only if it goes into a block or onto a floor the admin restricted.
            $stmt = db()->prepare(
                "SELECT bl.is_restricted AS block_restricted,
                        (SELECT fl.is_restricted FROM floors fl WHERE fl.block_id = bl.id AND fl.name_key = ?) AS floor_restricted
                 FROM blocks bl WHERE bl.name_key = ?"
            );
            $fk = place_key($floorName ?? '');
            $bk = block_key($blockName);
            $stmt->bind_param("ss", $fk, $bk);
            $stmt->execute();
            $b = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            $venues[$vk] += [
                "hall_id"    => null,
                "block_name" => $blockName,
                "hall_name"  => place_name($v['hall']),
                "floor_name" => $floorName,
                "hidden"     => $b !== null && ((int)$b['block_restricted'] === 1 || (int)($b['floor_restricted'] ?? 0) === 1),
            ];
        }
        uksort($venues, fn($a, $b) => strnatcmp($venues[$a]['block_name'] . ' ' . $venues[$a]['hall_name'],
                                                 $venues[$b]['block_name'] . ' ' . $venues[$b]['hall_name']));
        return $venues;
    }

    // Adds a venue the admin hasn't got (inside the save's transaction). Returns the hall id.
    function school_add_venue(array $v): int {
        $conn = db();
        $blockName = $v['block_name'];
        $bk = block_key($blockName);
        $stmt = $conn->prepare("SELECT id FROM blocks WHERE name_key = ?");
        $stmt->bind_param("s", $bk);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row) {
            $blockId = (int)$row['id'];
        } else {
            $note = $v['block'] === '' ? 'Rooms with no block on the school timetable' : null;
            $stmt = $conn->prepare("INSERT INTO blocks (name, name_key, note) VALUES (?, ?, ?)");
            $stmt->bind_param("sss", $blockName, $bk, $note);
            $stmt->execute();
            $blockId = $conn->insert_id;
            $stmt->close();
        }

        $floorId = null;
        if ($v['floor_name'] !== null) {
            $fk = place_key($v['floor_name']);
            $stmt = $conn->prepare("SELECT id FROM floors WHERE block_id = ? AND name_key = ?");
            $stmt->bind_param("is", $blockId, $fk);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($row) {
                $floorId = (int)$row['id'];
            } else {
                $stmt = $conn->prepare("INSERT INTO floors (block_id, name, name_key) VALUES (?, ?, ?)");
                $stmt->bind_param("iss", $blockId, $v['floor_name'], $fk);
                $stmt->execute();
                $floorId = $conn->insert_id;
                $stmt->close();
            }
        }

        $hallName = $v['hall_name'];
        $hk = place_key($hallName);
        $stmt = $conn->prepare("SELECT id FROM halls WHERE block_id = ? AND name_key = ?");
        $stmt->bind_param("is", $blockId, $hk);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row) {
            $hallId = (int)$row['id'];
        } else {
            $stmt = $conn->prepare("INSERT INTO halls (block_id, floor_id, name, name_key) VALUES (?, ?, ?, ?)");
            $stmt->bind_param("iiss", $blockId, $floorId, $hallName, $hk);
            $stmt->execute();
            $hallId = $conn->insert_id;
            $stmt->close();
        }
        if ($v['block'] === '') {
            // Timetables name these rooms without a block: remember where they went.
            $empty = '';
            $stmt = $conn->prepare("INSERT IGNORE INTO hall_aliases (hall_id, block_key, hall_key) VALUES (?, ?, ?)");
            $stmt->bind_param("iss", $hallId, $empty, $hk);
            $stmt->execute();
            $stmt->close();
        }
        return $hallId;
    }

    // The periods the lectures would give (as sp_derive_periods works them out), for the preview.
    function school_periods(array $lectures): array {
        $pairs = [];
        foreach ($lectures as $l) {
            $pk = $l['start_time'] . '-' . $l['end_time'];
            $pairs[$pk] ??= ["start" => $l['start_time'], "end" => $l['end_time'], "lectures" => 0];
            $pairs[$pk]['lectures']++;
        }
        $min = count(array_filter($pairs, fn($p) => $p['lectures'] >= 2)) > 0 ? 2 : 1;
        $pairs = array_values(array_filter($pairs, fn($p) => $p['lectures'] >= $min));
        usort($pairs, fn($a, $b) => [$b['lectures'], $a['start'], $a['end']] <=> [$a['lectures'], $b['start'], $b['end']]);
        $chosen = [];
        foreach ($pairs as $p) {
            foreach ($chosen as $c) {
                if ($c['start'] < $p['end'] && $c['end'] > $p['start']) {
                    continue 2;
                }
            }
            $chosen[] = $p;
        }
        usort($chosen, fn($a, $b) => $a['start'] <=> $b['start']);
        return $chosen;
    }

    // What the admin sees before saving.
    function school_summary(array $parsed, array $venues): array {
        $groups = $parsed['groups'];
        $lectures = $parsed['lectures'];
        $shared = count(array_filter($lectures, fn($l) => count($l['groups']) > 1));
        $empty = array_values(array_map(fn($g) => $g['name'], array_filter($groups, fn($g) => count($g['lectures']) === 0)));
        $warnings = $parsed['warnings'];
        return [
            "classes"         => count($groups),
            "empty_classes"   => $empty,
            "lectures"        => count($lectures),
            "shared_lectures" => $shared,
            "rows"            => $parsed['counts']['rows'],
            "weekend_skipped" => $parsed['counts']['weekend'],
            "no_venue"        => $parsed['counts']['no_venue'],
            "invalid"         => $parsed['counts']['invalid'],
            "venues"          => array_values(array_map(fn($v) => [
                "block"    => $v['block_name'],
                "floor"    => $v['floor_name'],
                "hall"     => $v['hall_name'],
                "found"    => $v['hall_id'] !== null,
                "hidden"   => $v['hidden'],
                "lectures" => $v['lectures'],
            ], $venues)),
            "new_venues"      => count(array_filter($venues, fn($v) => $v['hall_id'] === null)),
            "periods"         => school_periods($lectures),
            "warnings"        => array_slice($warnings, 0, SCHOOL_MAX_WARNINGS),
            "more_warnings"   => max(0, count($warnings) - SCHOOL_MAX_WARNINGS),
        ];
    }

    // ------------------------------------------------------------------
    // Saving
    // ------------------------------------------------------------------

    /**
     * Saves a previewed import (status 'extracted') as the current semester's school
     * timetable, in one transaction, then works out the free halls again.
     * Returns {summary, halls_added, reps_moved, reps_to_choose, releases_moved, releases_dropped}.
     */
    function school_save(int $uploadId, int $adminId): array {
        $conn = db();
        $conn->begin_transaction();
        try {
            $stmt = $conn->prepare(
                "SELECT u.id, u.term_id, u.status, u.extracted_json, t.is_current
                 FROM timetable_uploads u JOIN academic_terms t ON t.id = u.term_id
                 WHERE u.id = ? AND u.source = 'school_html' FOR UPDATE"
            );
            $stmt->bind_param("i", $uploadId);
            $stmt->execute();
            $upload = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$upload) {
                throw new TimetableError("That import no longer exists. Upload the file again.", 404);
            }
            if ($upload['status'] === 'verified') {
                throw new TimetableError("This school timetable has already been saved.", 409);
            }
            if ($upload['status'] !== 'extracted') {
                throw new TimetableError("This import isn't ready to save. Upload the file again.", 409);
            }
            if ((int)$upload['is_current'] !== 1) {
                throw new TimetableError("The current semester changed since this file was read. Upload it again.", 409);
            }
            $termId = (int)$upload['term_id'];
            $parsed = school_parse(json_decode($upload['extracted_json'] ?? '', true) ?: []);
            if (count($parsed['lectures']) === 0) {
                throw new TimetableError("No Monday to Friday lectures with a venue were found in this file.");
            }

            // Venues: the admin's halls, or new ones.
            $venues = school_venues($parsed['lectures']);
            $added = 0;
            foreach ($venues as $vk => $v) {
                if ($v['hall_id'] === null) {
                    $venues[$vk]['hall_id'] = school_add_venue($v);
                    $added++;
                }
            }

            // Class groups, lectures, and which groups attend each lecture.
            $groupIds = [];
            $stmt = $conn->prepare("INSERT INTO timetable_groups (upload_id, name, name_key, lectures) VALUES (?, ?, ?, ?)");
            foreach ($parsed['groups'] as $gk => $g) {
                $n = count($g['lectures']);
                $stmt->bind_param("issi", $uploadId, $g['name'], $g['name_key'], $n);
                $stmt->execute();
                $groupIds[$gk] = $conn->insert_id;
            }
            $stmt->close();

            $insert = $conn->prepare(
                "INSERT INTO timetable_entries
                    (upload_id, day_of_week, start_time, end_time, course_code_raw, course_title_raw,
                     hall_id, block_raw, hall_raw, block_key, hall_key, lecturer_name)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $link = $conn->prepare("INSERT INTO timetable_entry_groups (entry_id, group_id) VALUES (?, ?)");
            foreach ($parsed['lectures'] as $l) {
                $hallId = $venues[$l['block_key'] . '|' . $l['hall_key']]['hall_id'];
                $code = $l['course_code'] === '' ? null : $l['course_code'];
                $title = $l['course_title'] === '' ? null : $l['course_title'];
                $block = $l['block'] === '' ? null : $l['block'];
                $lecturer = $l['lecturer'] === '' ? null : $l['lecturer'];
                $start = $l['start_time'];
                $end = $l['end_time'];
                $insert->bind_param("iissssisssss", $uploadId, $l['day'], $start, $end, $code, $title,
                    $hallId, $block, $l['hall'], $l['block_key'], $l['hall_key'], $lecturer);
                $insert->execute();
                $entryId = $conn->insert_id;
                foreach ($l['groups'] as $gk) {
                    $link->bind_param("ii", $entryId, $groupIds[$gk]);
                    $link->execute();
                }
            }
            $insert->close();
            $link->close();

            // The import becomes the only source: older imports and reps' own timetables stop counting.
            $stmt = $conn->prepare(
                "UPDATE timetable_uploads SET is_current = 0
                 WHERE term_id = ? AND id <> ? AND is_current = 1 AND source IN ('school_html','rep_screenshot','admin_html')"
            );
            $stmt->bind_param("ii", $termId, $uploadId);
            $stmt->execute();
            $stmt->close();
            $stmt = $conn->prepare(
                "UPDATE timetable_uploads SET status = 'verified', is_current = 1, processed_at = UTC_TIMESTAMP(), entered_by = ?
                 WHERE id = ?"
            );
            $stmt->bind_param("ii", $adminId, $uploadId);
            $stmt->execute();
            $stmt->close();

            // Reps who had picked a group of an older import: the same group in this one,
            // or they pick again at their next sign-in.
            $stmt = $conn->prepare(
                "SELECT id, rep_id, class_group FROM timetable_uploads
                 WHERE term_id = ? AND source = 'school_group' AND is_current = 1 AND rep_id IS NOT NULL"
            );
            $stmt->bind_param("i", $termId);
            $stmt->execute();
            $picked = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
            $moved = 0;
            $toChoose = 0;
            $dropped = 0;
            foreach ($picked as $p) {
                try {
                    $group = school_find_group($uploadId, (string)$p['class_group']);
                } catch (TimetableError $e) {
                    $group = null;          // several near matches: the rep picks
                }
                if ($group !== null) {
                    $r = school_assign_group((int)$p['rep_id'], $termId, $group);
                    $dropped += $r['releases_dropped'];
                    $moved++;
                } else {
                    $stmt = $conn->prepare("UPDATE timetable_uploads SET is_current = 0 WHERE id = ?");
                    $id = (int)$p['id'];
                    $stmt->bind_param("i", $id);
                    $stmt->execute();
                    $stmt->close();
                    $toChoose++;
                }
            }

            // Passed-on lectures of reps who haven't picked a group (yet): to the import's lecture.
            [$releasesMoved, $releasesDropped] = school_releases_to_import($termId, $uploadId);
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
            "summary"          => school_summary($parsed, $venues),
            "halls_added"      => $added,
            "reps_moved"       => $moved,
            "reps_to_choose"   => $toChoose,
            "releases_moved"   => $releasesMoved,
            "releases_dropped" => $releasesDropped + $dropped,
        ];
    }

    /**
     * Makes a class group of the current import the rep's timetable for the semester
     * (inside the caller's transaction): a school_group upload with a copy of the group's
     * lectures; the rep's other timetables stop counting and their passed-on lectures
     * follow (see school_follow_releases). Returns {upload_id, lectures, releases_dropped}.
     * $group: {id, name}.
     */
    function school_assign_group(int $repId, int $termId, array $group): array {
        $conn = db();
        $name = $group['name'];
        $groupId = (int)$group['id'];
        $stmt = $conn->prepare(
            "INSERT INTO timetable_uploads
                (rep_id, term_id, file_path, original_name, mime_type, file_size, source, class_group, group_id, status, is_current, processed_at)
             VALUES (?, ?, '', ?, 'text/html', 0, 'school_group', ?, ?, 'verified', 0, UTC_TIMESTAMP())"
        );
        $stmt->bind_param("iissi", $repId, $termId, $name, $name, $groupId);
        $stmt->execute();
        $newId = $conn->insert_id;
        $stmt->close();

        $stmt = $conn->prepare(
            "INSERT INTO timetable_entries
                (upload_id, day_of_week, start_time, end_time, course_code_raw, course_title_raw,
                 hall_id, block_raw, hall_raw, block_key, hall_key, lecturer_name)
             SELECT ?, e.day_of_week, e.start_time, e.end_time, e.course_code_raw, e.course_title_raw,
                    e.hall_id, e.block_raw, e.hall_raw, e.block_key, e.hall_key, e.lecturer_name
             FROM timetable_entries e JOIN timetable_entry_groups eg ON eg.entry_id = e.id
             WHERE eg.group_id = ?
             ORDER BY e.day_of_week, e.start_time"
        );
        $stmt->bind_param("ii", $newId, $groupId);
        $stmt->execute();
        $lectures = $stmt->affected_rows;
        $stmt->close();

        $stmt = $conn->prepare("UPDATE timetable_uploads SET is_current = 0 WHERE rep_id = ? AND term_id = ? AND id <> ?");
        $stmt->bind_param("iii", $repId, $termId, $newId);
        $stmt->execute();
        $stmt->close();
        $stmt = $conn->prepare("UPDATE timetable_uploads SET is_current = 1 WHERE id = ?");
        $stmt->bind_param("i", $newId);
        $stmt->execute();
        $stmt->close();
        $stmt = $conn->prepare("UPDATE course_reps SET onboarded_at = COALESCE(onboarded_at, UTC_TIMESTAMP()) WHERE id = ?");
        $stmt->bind_param("i", $repId);
        $stmt->execute();
        $stmt->close();

        return ["upload_id" => $newId, "lectures" => max(0, $lectures),
                "releases_dropped" => school_follow_releases($repId, $termId, $newId)];
    }

    // The rep's passed-on lectures of the semester move to the same lecture in their new
    // class group (same hall, day, times and course); the others are dropped and the rep
    // is told. Returns how many were dropped.
    function school_follow_releases(int $repId, int $termId, int $uploadId): int {
        $dropped = 0;
        foreach (school_releases_where("r.rep_id = ? AND e.upload_id <> ?", "iii", [$termId, $repId, $uploadId]) as $r) {
            $dropped += school_move_release($r, $uploadId) ? 0 : 1;
        }
        return $dropped;
    }

    // Passed-on lectures on timetables that stopped counting, of reps with no current
    // timetable (they haven't picked their group yet) or deleted reps, move to the
    // import's matching lecture. Returns [moved, dropped].
    function school_releases_to_import(int $termId, int $schoolUploadId): array {
        $rows = school_releases_where(
            "(u.is_current = 0 OR u.status <> 'verified') AND NOT EXISTS (
                 SELECT 1 FROM timetable_uploads cu
                 WHERE cu.rep_id = r.rep_id AND cu.term_id = u.term_id AND cu.is_current = 1 AND cu.status = 'verified')",
            "i", [$termId]
        );
        $moved = 0;
        $dropped = 0;
        foreach ($rows as $r) {
            if (school_move_release($r, $schoolUploadId)) {
                $moved++;
            } else {
                $dropped++;
            }
        }
        return [$moved, $dropped];
    }

    // Releases of the term (with their lecture) matching a condition on r (release),
    // e (entry) and u (upload). The term id is the first parameter.
    function school_releases_where(string $condition, string $types, array $params): array {
        $stmt = db()->prepare(
            "SELECT r.id, r.rep_id, e.hall_id, e.day_of_week, e.start_time, e.end_time, e.course_key,
                    e.course_code_raw, e.hall_raw
             FROM lecture_releases r
             JOIN timetable_entries e ON e.id = r.entry_id
             JOIN timetable_uploads u ON u.id = e.upload_id AND u.term_id = ?
             WHERE $condition
             ORDER BY r.released_at, r.id"
        );
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    }

    // Moves one release to the same lecture in the given upload. If there is none, or
    // that lecture is already passed on by someone else, the release is deleted and its
    // rep (if any) is notified. Returns true when moved.
    function school_move_release(array $r, int $uploadId): bool {
        $conn = db();
        $target = null;
        if ($r['course_key'] !== '' && $r['hall_id'] !== null) {
            $stmt = $conn->prepare(
                "SELECT e.id,
                        EXISTS (SELECT 1 FROM v_released_lectures v
                                WHERE v.release_id <> ? AND v.hall_id = e.hall_id AND v.day_of_week = e.day_of_week
                                  AND v.start_time = e.start_time AND v.end_time = e.end_time
                                  AND (v.entry_id = e.id OR v.course_key = e.course_key)) AS taken
                 FROM timetable_entries e
                 WHERE e.upload_id = ? AND e.hall_id = ? AND e.day_of_week = ?
                   AND e.start_time = ? AND e.end_time = ? AND e.course_key = ?
                 LIMIT 1"
            );
            $hallId = (int)$r['hall_id'];
            $day = (int)$r['day_of_week'];
            $releaseId = (int)$r['id'];
            $stmt->bind_param("iiiisss", $releaseId, $uploadId, $hallId, $day, $r['start_time'], $r['end_time'], $r['course_key']);
            $stmt->execute();
            $target = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        }
        if ($target && !(int)$target['taken']) {
            $stmt = $conn->prepare("UPDATE lecture_releases SET entry_id = ? WHERE id = ?");
            $entryId = (int)$target['id'];
            $releaseId = (int)$r['id'];
            $stmt->bind_param("ii", $entryId, $releaseId);
            $stmt->execute();
            $stmt->close();
            return true;
        }

        $stmt = $conn->prepare("DELETE FROM lecture_releases WHERE id = ?");
        $releaseId = (int)$r['id'];
        $stmt->bind_param("i", $releaseId);
        $stmt->execute();
        $stmt->close();
        if ($r['rep_id'] !== null) {
            $what = trim(($r['course_code_raw'] ?? '') . ' in ' . ($r['hall_raw'] ?? 'its hall'))
                  . ' on ' . (TIMETABLE_DAY_NAMES[(int)$r['day_of_week']] ?? '')
                  . ' ' . substr($r['start_time'], 0, 5) . '–' . substr($r['end_time'], 0, 5);
            $message = $target
                ? "Your passed-on lecture $what was also passed on by another class's rep, so it stays passed on, but only they can reclaim it now."
                : "The school timetable now used for this semester has no lecture $what for your class, so it is no longer passed on. If your class still has it, pass it on again.";
            $stmt = $conn->prepare(
                "INSERT INTO notifications (rep_id, type, title, message) VALUES (?, 'release_dropped', 'Passed-on lecture removed', ?)"
            );
            $repId = (int)$r['rep_id'];
            $stmt->bind_param("is", $repId, $message);
            $stmt->execute();
            $stmt->close();
        }
        return false;
    }

    // ------------------------------------------------------------------
    // Class groups (for reps)
    // ------------------------------------------------------------------

    // The import's groups: [{name, lectures}], by name.
    function school_groups(int $uploadId): array {
        $stmt = db()->prepare("SELECT name, lectures FROM timetable_groups WHERE upload_id = ?");
        $stmt->bind_param("i", $uploadId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        usort($rows, fn($a, $b) => strnatcasecmp($a['name'], $b['name']));
        return array_map(fn($g) => ["name" => $g['name'], "lectures" => (int)$g['lectures']], $rows);
    }

    // The group with this name, or null: {id, name, lectures}. Capitals and extra spaces
    // don't matter; spaces and punctuation don't either when only one group then fits
    // ("100l bacomm" finds 100L-BACOMM). Several fits: TimetableError asking to pick one.
    function school_find_group(int $uploadId, string $name): ?array {
        $name = timetable_text($name, 100);
        $key = place_key($name);
        if ($key === '') {
            return null;
        }
        $stmt = db()->prepare(
            "SELECT id, name, lectures, name = ? AS exact FROM timetable_groups
             WHERE upload_id = ? AND (name = ? OR name_key = ?)
             ORDER BY exact DESC, name"
        );
        $stmt->bind_param("siss", $name, $uploadId, $name, $key);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        if (count($rows) > 1 && !(int)$rows[0]['exact']) {
            throw new TimetableError("Several class groups match \"$name\": " . implode(', ', array_column($rows, 'name'))
                . ". Type it exactly as in the list.", 409);
        }
        $row = $rows[0] ?? null;
        return $row ? ["id" => (int)$row['id'], "name" => $row['name'], "lectures" => (int)$row['lectures']] : null;
    }

    // The group whose lectures best match the rep's own timetable of the semester (their
    // latest saved screenshot): most lectures with the same day, times and course, then
    // the fewest group lectures missing from the rep's own timetable. Null when nothing matches.
    function school_suggest_group(int $repId, int $termId, int $uploadId): ?string {
        $stmt = db()->prepare(
            "SELECT id FROM timetable_uploads
             WHERE rep_id = ? AND term_id = ? AND status = 'verified' AND source IN ('rep_screenshot','admin_html')
             ORDER BY processed_at DESC, id DESC LIMIT 1"
        );
        $stmt->bind_param("ii", $repId, $termId);
        $stmt->execute();
        $own = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$own) {
            return null;
        }
        $ownId = (int)$own['id'];
        $stmt = db()->prepare(
            "SELECT g.name, COUNT(DISTINCT re.id) AS score,
                    CAST(g.lectures AS SIGNED) - COUNT(DISTINCT ge.id) AS extra
             FROM timetable_groups g
             JOIN timetable_entry_groups eg ON eg.group_id = g.id
             JOIN timetable_entries ge ON ge.id = eg.entry_id
             JOIN timetable_entries re ON re.upload_id = ? AND re.day_of_week = ge.day_of_week
                  AND re.start_time = ge.start_time AND re.end_time = ge.end_time
                  AND re.course_key = ge.course_key AND re.course_key <> ''
             WHERE g.upload_id = ?
             GROUP BY g.id, g.name, g.lectures
             ORDER BY score DESC, extra, g.name
             LIMIT 1"
        );
        $stmt->bind_param("ii", $ownId, $uploadId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row['name'] ?? null;
    }
?>
