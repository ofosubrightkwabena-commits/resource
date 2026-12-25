<?php
/**
 * Manage administrator access from the server's terminal. Only the system owner
 * (someone with access to this machine) can run it; it never runs over the web.
 *
 *   php backend/admin_backend/bin/admins.php list
 *   php backend/admin_backend/bin/admins.php invite  someone@wiuc-ghana.edu.gh
 *   php backend/admin_backend/bin/admins.php reset   someone@wiuc-ghana.edu.gh   (forgotten passphrase: new invite)
 *   php backend/admin_backend/bin/admins.php disable someone@wiuc-ghana.edu.gh
 *   php backend/admin_backend/bin/admins.php enable  someone@wiuc-ghana.edu.gh
 *   php backend/admin_backend/bin/admins.php unlock  someone@wiuc-ghana.edu.gh
 *
 * "invite" and "reset" print a one-time invite code. Give it to the person
 * directly (in person or by phone), not by email: with the code they choose
 * their passphrase under "Create your account" in the admin portal.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/load.php';
require_once __DIR__ . '/../db/config.php';
require_once __DIR__ . '/../api/authadmin.php';

function fail(string $message): never {
    fwrite(STDERR, "Error: $message\n");
    exit(1);
}

function usage(): never {
    fwrite(STDERR, "Usage: php " . basename(__FILE__) . " list | invite|reset|disable|enable|unlock <email>\n");
    exit(1);
}

// 12 characters from an alphabet without look-alikes (no 0/O, 1/I/L): about 60 bits.
function new_invite_code(): string {
    $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    $code = '';
    for ($i = 0; $i < 12; $i++) {
        $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }
    return implode('-', str_split($code, 4));
}

function find_admin(string $email): ?array {
    $stmt = db()->prepare("SELECT id, admin_email, status FROM admins WHERE admin_email = ?");
    $stmt->bind_param("s", $email);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc() ?: null;
}

// Stores a fresh invite (status back to "allowed", passphrase cleared) and prints the code.
function issue_invite(string $email, bool $isNew): void {
    $code = new_invite_code();
    $hash = password_hash(AuthenticateAdmin::normaliseInviteCode($code), PASSWORD_DEFAULT);
    $hours = max(1, (int)(app_settings()['invite_valid_hours'] ?? 48));

    if ($isNew) {
        $stmt = db()->prepare(
            "INSERT INTO admins (admin_email, status, invite_code_hash, invite_expires_at)
             VALUES (?, 'allowed', ?, NOW() + INTERVAL ? HOUR)"
        );
        $stmt->bind_param("ssi", $email, $hash, $hours);
    } else {
        $stmt = db()->prepare(
            "UPDATE admins SET status = 'allowed', admin_password = NULL, invite_code_hash = ?,
                    invite_expires_at = NOW() + INTERVAL ? HOUR, failed_logins = 0, locked_until = NULL
             WHERE admin_email = ?"
        );
        $stmt->bind_param("sis", $hash, $hours, $email);
    }
    $stmt->execute();

    echo "Invite for $email (valid for $hours hours):\n\n    $code\n\n";
    echo "Give this code to the person directly. They open the admin portal, choose\n";
    echo "\"Create your account\", and enter their email, this code and a new passphrase.\n";
}

$command = $argv[1] ?? '';
$email = strtolower(trim($argv[2] ?? ''));

if ($command === 'list') {
    $rows = db()->query(
        "SELECT admin_email, status, full_name, last_login_at,
                (status = 'allowed' AND invite_expires_at > NOW()) AS invite_valid,
                (locked_until > NOW()) AS locked
         FROM admins ORDER BY admin_email"
    )->fetch_all(MYSQLI_ASSOC);
    if (!$rows) {
        echo "No administrators yet. Add one with: invite <email>\n";
        exit(0);
    }
    foreach ($rows as $r) {
        $state = $r['status'];
        if ($state === 'allowed') {
            $state .= $r['invite_valid'] ? ' (invite pending)' : ' (invite expired: run reset)';
        }
        if ($r['locked']) {
            $state .= ', locked';
        }
        printf("%-40s %-30s last sign-in: %s\n", $r['admin_email'], $state, $r['last_login_at'] ?? 'never');
    }
    exit(0);
}

if (!in_array($command, ['invite', 'reset', 'disable', 'enable', 'unlock'], true) || $email === '') {
    usage();
}

$domain = strtolower(app_settings()['admin_email_domain']);
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !str_ends_with($email, '@' . $domain)) {
    fail("Admin emails must end in @$domain.");
}

$admin = find_admin($email);

switch ($command) {
    case 'invite':
        if ($admin) {
            fail("$email is already listed (status: {$admin['status']}). Use reset to issue a new invite.");
        }
        issue_invite($email, true);
        break;

    case 'reset':
        if (!$admin) {
            fail("$email is not listed. Use invite.");
        }
        issue_invite($email, false);
        echo "Their old passphrase no longer works.\n";
        break;

    case 'disable':
        if (!$admin) {
            fail("$email is not listed.");
        }
        $stmt = db()->prepare("UPDATE admins SET status = 'disabled', invite_code_hash = NULL, invite_expires_at = NULL WHERE id = ?");
        $stmt->bind_param("i", $admin['id']);
        $stmt->execute();
        echo "$email is disabled. Any open session ends on their next request.\n";
        break;

    case 'enable':
        if (!$admin || $admin['status'] !== 'disabled') {
            fail("$email is not disabled.");
        }
        $stmt = db()->prepare(
            "UPDATE admins SET status = IF(admin_password IS NULL, 'allowed', 'active') WHERE id = ?"
        );
        $stmt->bind_param("i", $admin['id']);
        $stmt->execute();
        echo "$email is enabled again. If they never created an account, run reset to give them an invite.\n";
        break;

    case 'unlock':
        if (!$admin) {
            fail("$email is not listed.");
        }
        $stmt = db()->prepare("UPDATE admins SET locked_until = NULL, failed_logins = 0 WHERE id = ?");
        $stmt->bind_param("i", $admin['id']);
        $stmt->execute();
        echo "$email is unlocked.\n";
        break;
}
