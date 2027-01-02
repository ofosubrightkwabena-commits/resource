<?php
    require_once __DIR__ . '/json.php';
    require_once __DIR__ . '/../db_connect/config.php';
    require_once __DIR__ . '/policy.php';

    function start_rep_session(): void {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        session_name('WIUCRF');
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        ]);
        session_start();
    }

    // Returns the signed-in rep's id, or ends the request with 401.
    // Also rejects reps who were suspended after signing in.
    // Reps who haven't uploaded their own timetable for the current semester get 403
    // everywhere except the endpoints that pass $onboardingAllowed = true: me and the
    // timetable upload (see rep_needs_timetable() in policy.php).
    function require_rep(bool $onboardingAllowed = false): int {
        start_rep_session();
        $repId = $_SESSION['rep_id'] ?? null;
        session_write_close(); // release the session lock so parallel requests aren't serialised

        if ($repId) {
            $stmt = db()->prepare("SELECT 1 FROM course_reps WHERE id = ? AND status = 'active'");
            $stmt->bind_param("i", $repId);
            $stmt->execute();
            if ($stmt->get_result()->num_rows === 1) {
                if (!$onboardingAllowed && rep_needs_timetable((int)$repId)) {
                    send_json([
                        "success"  => false,
                        "error"    => "Upload your class timetable before using the app.",
                        "redirect" => "/public/onboard.html",
                    ], 403);
                }
                return (int)$repId;
            }
            end_rep_session();
        }
        send_json(["success" => false, "error" => "Please sign in to continue."], 401);
    }

    function end_rep_session(): void {
        start_rep_session();
        $_SESSION = [];
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires'  => time() - 3600,
            'path'     => $params['path'],
            'httponly' => true,
            'samesite' => 'Lax',
            'secure'   => $params['secure'],
        ]);
        session_destroy();
    }
?>
