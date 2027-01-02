<?php
    // When free halls are first calculated for a semester (the user's decision, 2027-01-02).
    //
    // Until the admin clicks "Calculate free halls", only passed-on lectures are free:
    // with few timetables in, any other "free" period could belong to a class that hasn't
    // uploaded yet. The button is always visible and becomes clickable once
    // FREE_HALLS_MIN_REPS reps have saved this semester's timetable, or once every rep has.
    // Afterwards free halls are recalculated automatically as now. The rule itself is in
    // sp_rebuild_free_slots (academic_terms.free_halls_calculated_at). Needs db().
    //
    // Once the admin saves the school timetable import for the semester, the button is
    // clickable at once: the import covers every class (backend/shared/school_timetable.php).
    //
    // Why 20: with about 25 halls and each class using about 3 of them a week, a hall
    // appears in none of k timetables with a chance of 0.88^k: 28% at 10 timetables,
    // 8% at 20, 4% at 25. At 20 over 9 in 10 halls have real data.
    const FREE_HALLS_MIN_REPS = 20;

    require_once __DIR__ . '/school_timetable.php';

    // The current semester's state for the admin's Overview card, or null with no
    // current semester. school: the saved school timetable import, or null.
    function free_halls_status(): ?array {
        $term = db()->query(
            "SELECT id, name, free_halls_calculated_at FROM academic_terms WHERE is_current = 1 LIMIT 1"
        )->fetch_assoc();
        if (!$term) {
            return null;
        }
        $termId = (int)$term['id'];

        // Reps who can use the app (not suspended); each counts once, however often
        // they replaced their timetable (or picked their class group).
        $total = (int)db()->query(
            "SELECT COUNT(*) AS n FROM course_reps WHERE status IN ('pending','active')"
        )->fetch_assoc()['n'];
        $stmt = db()->prepare(
            "SELECT COUNT(DISTINCT u.rep_id) AS n
             FROM timetable_uploads u
             JOIN course_reps r ON r.id = u.rep_id AND r.status IN ('pending','active')
             WHERE u.term_id = ? AND u.source IN ('rep_screenshot','school_group') AND u.status = 'verified'"
        );
        $stmt->bind_param("i", $termId);
        $stmt->execute();
        $uploaded = (int)$stmt->get_result()->fetch_assoc()['n'];
        $stmt->close();

        $calculatedAt = $term['free_halls_calculated_at'];
        $school = school_import($termId);
        return [
            "semester_id"   => $termId,
            "semester_name" => $term['name'],
            "calculated_at" => $calculatedAt,               // UTC, null = not yet
            "reps_uploaded" => $uploaded,
            "reps_total"    => $total,
            "reps_needed"   => FREE_HALLS_MIN_REPS,
            "can_calculate" => $calculatedAt === null && ($school !== null || ($uploaded > 0
                               && ($uploaded >= FREE_HALLS_MIN_REPS || $uploaded >= $total))),
            "school"        => $school === null ? null : [
                "file_name"   => $school['original_name'],
                "imported_at" => $school['imported_at'],        // UTC
                "classes"     => $school['classes'],
                "lectures"    => $school['lectures'],
            ],
        ];
    }

    function free_halls_calculated(int $termId): bool {
        $stmt = db()->prepare("SELECT free_halls_calculated_at IS NOT NULL AS done FROM academic_terms WHERE id = ?");
        $stmt->bind_param("i", $termId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row && (int)$row['done'] === 1;
    }
?>
