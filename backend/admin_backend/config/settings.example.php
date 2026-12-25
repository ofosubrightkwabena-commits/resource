<?php
// Copy this file to settings.php in the same folder (backend/setup/setup.sh does
// this for you) and adjust the values. Keep settings.php out of git (see .gitignore).
//
// The database login is NOT here: the admin portal shares backend/db_credentials.php
// with the rep app. Booking rules are in backend/shared/booking_rules.php.
return [
    // Frontend origins allowed to call this API (scheme + host + port, no trailing slash).
    'allowed_origins' => [
        'http://localhost:5173',
    ],

    // Only these email domains may ever be admins. The allowlist in the
    // admins table decides which exact addresses may create an account.
    'admin_email_domain' => 'wiuc-ghana.edu.gh',

    // Course rep emails are their index number at this domain,
    // e.g. 1234567@wiuc-ghana.edu.gh. Leave as is to use the admin domain.
    'rep_email_domain' => 'wiuc-ghana.edu.gh',

    // Slows down password guessing: after this many wrong passphrases (or
    // invite codes) in a row the account is locked for lockout_minutes.
    'login' => [
        'max_failed_attempts' => 5,
        'lockout_minutes'     => 15,
    ],

    // Admins are signed out after idle_minutes without activity, and always
    // after max_hours, however active they are.
    'session' => [
        'idle_minutes' => 30,
        'max_hours'    => 12,
    ],

    // How long an invite code from bin/admins.php stays valid.
    'invite_valid_hours' => 48,

    // Past bookings older than this are deleted automatically.
    'bookings' => [
        'retention_months' => 5,
    ],
];
