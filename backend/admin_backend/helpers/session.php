<?php
    require_once __DIR__ . '/../config/load.php';
    require_once __DIR__ . '/../db/config.php';
    require_once __DIR__ . '/json.php';

    // Session time limits, from config/settings.php -> 'session' (with defaults).
    function admin_session_limits(): array{
        $cfg = app_settings()['session'] ?? [];
        return [
            'idle' => 60 * (int)($cfg['idle_minutes'] ?? 30),
            'max'  => 3600 * (int)($cfg['max_hours'] ?? 12),
        ];
    }

    // Starts the PHP session with safe cookie settings. Call before using $_SESSION.
    function start_admin_session(){
        if(session_status() === PHP_SESSION_ACTIVE){
            return;
        }
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

        session_name('crf_admin');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $https,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        ini_set('session.use_strict_mode', '1');
        // PHP's default clean-up (24 min) would end sessions before the idle limit.
        ini_set('session.gc_maxlifetime', (string)(admin_session_limits()['idle'] + 300));
        session_start();
    }

    // Marks this browser as signed in as the given admin.
    function sign_in_admin(int $adminId, string $email){
        start_admin_session();
        session_regenerate_id(true);
        $_SESSION = [
            'admin_id' => $adminId,
            'admin_email' => $email,
            'signed_in_at' => time(),
            'last_activity' => time(),
        ];
    }

    // Ends the session and deletes the cookie.
    function end_admin_session(){
        start_admin_session();
        $_SESSION = [];
        $p = session_get_cookie_params();
        setcookie(session_name(),'',[
            'expires' => time() - 3600, 'path' => $p['path'], 'secure' => $p['secure'],
            'httponly' => true, 'samesite' => $p['samesite']
        ]);
        session_destroy();
    }

    /**
     * The signed-in admin, or null. Returns null (and ends the session) when the
     * session has been idle too long, is older than the maximum, or the admin is
     * no longer active (for example, disabled since signing in).
     * $reason is set to 'expired' or 'revoked' when a session was ended here.
     */
    function current_admin(?string &$reason = null): ?array{
        $reason = null;
        start_admin_session();
        if(empty($_SESSION['admin_id'])){
            return null;
        }

        $limits = admin_session_limits();
        $now = time();
        if($now - (int)($_SESSION['last_activity'] ?? 0) > $limits['idle']
            || $now - (int)($_SESSION['signed_in_at'] ?? 0) > $limits['max']){
            end_admin_session();
            $reason = 'expired';
            return null;
        }

        $id = (int)$_SESSION['admin_id'];
        $stmt = db()->prepare("SELECT id, admin_email, full_name FROM admins WHERE id = ? AND status = 'active'");
        $stmt->bind_param("i",$id);
        $stmt->execute();
        $admin = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if(!$admin){
            end_admin_session();
            $reason = 'revoked';
            return null;
        }

        $_SESSION['last_activity'] = $now;
        return ['id' => (int)$admin['id'], 'email' => $admin['admin_email'], 'full_name' => $admin['full_name']];
    }

    /**
     * Guard for admin-only actions: call it first in every dashboard service.
     *     $admin = require_admin();
     * Stops the request with 401 when nobody valid is signed in.
     */
    function require_admin(): array{
        $admin = current_admin($reason);
        if(!$admin){
            $message = match($reason){
                'expired' => "Your session has expired. Please sign in again.",
                'revoked' => "Your administrator access has been removed.",
                default   => "Please sign in to continue.",
            };
            send_error($message, 401, ["session_expired" => true]);
        }
        return $admin;
    }
?>
