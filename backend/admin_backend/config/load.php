<?php
require_once __DIR__ . '/../../shared/booking_rules.php';

function app_settings(): array
{
    static $settings = null;
    if ($settings === null) {
        $file = getenv('WIUC_ADMIN_SETTINGS') ?: __DIR__ . '/settings.php';
        if (!is_file($file)) {
            error_log('admin_backend: config/settings.php is missing. Copy settings.example.php to settings.php.');
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'message' => 'The server is not configured yet.']);
            exit;
        }
        $settings = require $file;
    }
    return $settings;
}

// Departments and cohorts, shared with the rep app (backend/shared/academics.php).
function academics(): array
{
    static $academics = null;
    if ($academics === null) {
        $academics = require __DIR__ . '/../../shared/academics.php';
    }
    return $academics;
}

// Email domain for course reps (index number @ this domain). Defaults to the admin domain.
function rep_email_domain(): string
{
    $s = app_settings();
    return strtolower($s['rep_email_domain'] ?? $s['admin_email_domain']);
}

// Booking settings. The rules themselves (start window, overdue, daily limit)
// are in backend/shared/booking_rules.php; only retention is configured here.
function booking_settings(): array
{
    $b = app_settings()['bookings'] ?? [];
    return [
        'timezone' => CAMPUS_TIMEZONE,
        'before'   => START_OPENS_BEFORE_MINUTES,
        'after'    => OVERDUE_AFTER_MINUTES,
        'retention_months' => max(1, (int)($b['retention_months'] ?? 5)),
    ];
}
