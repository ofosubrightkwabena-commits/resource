<?php
    // Booking policy (matches the "Booking Registry Protocol" card on the Dashboard).
    const MAX_BOOKINGS_PER_DAY = 2;    // active (pending + confirmed) bookings per rep per day
    const CONFIRM_LEAD_MINUTES = 45;   // book and confirm at least this long before the period starts

    date_default_timezone_set('Africa/Accra');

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

    // Latest period start time that can still be booked or confirmed right now.
    function confirm_cutoff_time(): string {
        $later = time() + CONFIRM_LEAD_MINUTES * 60;
        return date('Y-m-d', $later) === today() ? date('H:i:s', $later) : '23:59:59';
    }

    // "HH:MM:SS" minus the lead time, for messages ("confirm by 09:15").
    function confirm_by(string $startTime): string {
        return date('H:i', strtotime($startTime) - CONFIRM_LEAD_MINUTES * 60);
    }

    function current_term_id(): ?int {
        $row = db()->query("SELECT id FROM academic_terms WHERE is_current = 1 ORDER BY start_date DESC LIMIT 1")->fetch_assoc();
        return $row ? (int)$row['id'] : null;
    }
?>
