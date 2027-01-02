<?php
    // Booking and account rules are shared with the admin portal:
    // backend/shared/booking_rules.php and backend/shared/accounts.php.
    require_once __DIR__ . '/../../shared/booking_rules.php';
    require_once __DIR__ . '/../../shared/accounts.php';

    date_default_timezone_set(CAMPUS_TIMEZONE);

    function today(): string {
        return date('Y-m-d');
    }

    // 1 = Monday ... 7 = Sunday, same numbering as timetable_entries.day_of_week.
    function today_weekday(): int {
        return (int)date('N');
    }

    function now_time(): string {
        return date('H:i:s');
    }

    // A period can be booked until BOOKING_CLOSES_AFTER_MINUTES after it starts:
    // periods starting at or after this time can still be booked today.
    function earliest_bookable_start(): string {
        $earlier = time() - BOOKING_CLOSES_AFTER_MINUTES * 60;
        return date('Y-m-d', $earlier) === today() ? date('H:i:s', $earlier) : '00:00:00';
    }

    // "HH:MM:SS" shifted by $minutes, as "HH:MM" (for messages).
    function shift_time(string $time, int $minutes): string {
        return date('H:i', strtotime($time) + $minutes * 60);
    }

    function current_term_id(): ?int {
        $row = db()->query("SELECT id FROM academic_terms WHERE is_current = 1 ORDER BY start_date DESC LIMIT 1")->fetch_assoc();
        return $row ? (int)$row['id'] : null;
    }

    // True while the rep hasn't saved their own timetable for the current semester: every
    // semester they upload it again, and until then only the onboarding page works for them.
    // A timetable the admin entered for them doesn't count. With no current semester
    // nobody is held back (there is nothing to upload to).
    // Once the admin has imported the school timetable for the semester, it is the only
    // source: the rep must pick their class group in it instead (a screenshot no longer
    // counts), and pick again if a newer import no longer has their group.
    function rep_needs_timetable(int $repId): bool {
        $termId = current_term_id();
        if ($termId === null) {
            return false;
        }
        $stmt = db()->prepare(
            "SELECT 1 FROM timetable_uploads
             WHERE rep_id = ? AND term_id = ? AND status = 'verified'
               AND IF(EXISTS (SELECT 1 FROM timetable_uploads s
                              WHERE s.term_id = ? AND s.source = 'school_html' AND s.is_current = 1 AND s.status = 'verified'),
                      source = 'school_group' AND is_current = 1,
                      source = 'rep_screenshot')
             LIMIT 1"
        );
        $stmt->bind_param("iii", $repId, $termId, $termId);
        $stmt->execute();
        return $stmt->get_result()->num_rows === 0;
    }

    // Department and cohort names for codes (backend/shared/academics.php).
    function academic_names(?string $departmentCode, ?string $cohortCode): array {
        static $academics = null;
        $academics ??= require __DIR__ . '/../../shared/academics.php';
        $department = $academics['departments'][$departmentCode] ?? null;
        $cohort = $academics['cohorts'][$cohortCode] ?? null;
        return [
            "department_name"  => $department['name'] ?? $departmentCode,
            "department_short" => $department['short'] ?? $departmentCode,
            "cohort_name"      => $cohort['name'] ?? $cohortCode,
            "cohort_short"     => $cohort['short'] ?? $cohortCode,
        ];
    }
?>
