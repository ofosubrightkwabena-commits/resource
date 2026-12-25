<?php
/**
 * Booking rules shared by the rep app (client_backend) and the admin portal
 * (admin_backend). This is the only place to change them.
 *
 * Example for a 10:00–12:00 booking:
 *   09:55  "Start lecture" opens (START_OPENS_BEFORE_MINUTES)
 *   10:30  not started yet = Overdue: the admin may revoke it (OVERDUE_AFTER_MINUTES)
 *   12:00  "Start lecture" closes; never started = No-show
 * A free period can still be booked until 10:30 (BOOKING_CLOSES_AFTER_MINUTES).
 * Bookings are for today only and open at BOOKINGS_OPEN_AT each morning.
 */

const CAMPUS_TIMEZONE = 'Africa/Accra';
const MAX_BOOKINGS_PER_DAY = 2;           // booked + activated bookings per rep per day
const START_OPENS_BEFORE_MINUTES = 5;
const OVERDUE_AFTER_MINUTES = 30;
const BOOKING_CLOSES_AFTER_MINUTES = 30;
const BOOKINGS_OPEN_AT = '06:00';         // campus time; before this, today's halls can't be booked yet

// Bookings that hold their hall (the others were revoked or cancelled).
const ACTIVE_BOOKING_STATUSES = ['booked', 'activated'];

function campus_now(): DateTimeImmutable {
    return new DateTimeImmutable('now', new DateTimeZone(CAMPUS_TIMEZONE));
}

// Start, "Start lecture" opening, overdue point and end of a booking, in campus time.
function booking_times(string $date, string $start, string $end): array {
    $tz = new DateTimeZone(CAMPUS_TIMEZONE);
    $startAt = new DateTimeImmutable("$date $start", $tz);
    return [
        'start'      => $startAt,
        'opens'      => $startAt->modify('-' . START_OPENS_BEFORE_MINUTES . ' minutes'),
        'overdue'    => $startAt->modify('+' . OVERDUE_AFTER_MINUTES . ' minutes'),
        'book_until' => $startAt->modify('+' . BOOKING_CLOSES_AFTER_MINUTES . ' minutes'),
        'end'        => new DateTimeImmutable("$date $end", $tz),
    ];
}

/**
 * What a booking is right now, worked out from its stored status and the clock:
 *   scheduled           booked, "Start lecture" not open yet
 *   pending_activation  booked, "Start lecture" open, not overdue yet
 *   overdue             booked, not started 30+ min after the start (admin may revoke)
 *   no_show             booked, never started, period over
 *   in_session          activated, period running
 *   completed           activated, period over
 *   revoked / cancelled as stored
 */
function booking_display_status(string $status, string $date, string $start, string $end, ?DateTimeImmutable $now = null): string {
    if ($status === 'revoked' || $status === 'cancelled') {
        return $status;
    }
    $now ??= campus_now();
    $t = booking_times($date, $start, $end);
    if ($status === 'activated') {
        return $now >= $t['end'] ? 'completed' : 'in_session';
    }
    if ($now < $t['opens'])   return 'scheduled';
    if ($now < $t['overdue']) return 'pending_activation';
    return $now < $t['end'] ? 'overdue' : 'no_show';
}

// The rep may press "Start lecture": booked, from 5 min before the start until the end.
function booking_can_start(string $status, string $date, string $start, string $end, ?DateTimeImmutable $now = null): bool {
    if ($status !== 'booked') {
        return false;
    }
    $now ??= campus_now();
    $t = booking_times($date, $start, $end);
    return $now >= $t['opens'] && $now < $t['end'];
}
