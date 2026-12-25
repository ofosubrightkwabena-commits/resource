<?php
// Account rules shared by the rep app and the admin portal.

// Course rep passwords: set by an admin when adding/editing a rep, or by the rep
// in Account Settings. bcrypt ignores anything after 72 bytes.
const REP_MIN_PASSWORD_LENGTH = 8;
const REP_MAX_PASSWORD_BYTES = 72;

// null when the password is acceptable, otherwise a message to show.
function rep_password_problem(string $password): ?string {
    if (mb_strlen($password) < REP_MIN_PASSWORD_LENGTH) {
        return "The password must be at least " . REP_MIN_PASSWORD_LENGTH . " characters long.";
    }
    if (strlen($password) > REP_MAX_PASSWORD_BYTES) {
        return "The password must be at most " . REP_MAX_PASSWORD_BYTES . " characters long.";
    }
    return null;
}
