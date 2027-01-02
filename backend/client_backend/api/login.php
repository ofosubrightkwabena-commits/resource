<?php
    require_once __DIR__ . '/../includes/json.php';
    require_once __DIR__ . '/../includes/session.php';
    require_once __DIR__ . '/../db_connect/config.php';
    require_once __DIR__ . '/../includes/policy.php';
    require_once __DIR__ . '/../../shared/timetable_files.php';

    class AuthenticateUser{
        // Hash used when the email is unknown, so a wrong email takes as long as a wrong password.
        private const DUMMY_HASH = '$2y$12$yoccNoTktZocWL0uaGFokuGepzG3cWW0Lh8xS.TskYqnSs6TJFmbG';

        public static function Authlogin(string $email, string $password){
            $conn = db();
            // Pending = added by an admin, never signed in. Suspended reps can't sign in.
            $stmt = $conn->prepare("SELECT id, password_hash FROM course_reps WHERE email = ? AND status IN ('pending','active')");
            $stmt->bind_param("s",$email);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();

            $valid = password_verify($password, $row['password_hash'] ?? self::DUMMY_HASH);
            if (!$row || !$valid) {
                send_json(["error" => "Invalid email or password. If you don't have an account, contact the admin."], 401);
            }

            if (password_needs_rehash($row['password_hash'], PASSWORD_DEFAULT)) {
                $newHash = password_hash($password, PASSWORD_DEFAULT);
                $update = $conn->prepare("UPDATE course_reps SET password_hash = ? WHERE id = ?");
                $update->bind_param("si", $newHash, $row['id']);
                $update->execute();
            }

            // The first sign-in moves the rep from Pending to Active (shown in the admin portal).
            $update = $conn->prepare(
                "UPDATE course_reps SET status = 'active', first_login_at = COALESCE(first_login_at, NOW()), last_login_at = NOW()
                 WHERE id = ? AND status IN ('pending','active')"
            );
            $update->bind_param("i", $row['id']);
            $update->execute();

            // Start the session before responding: send_json() ends the request.
            start_rep_session();
            session_regenerate_id(true);
            $_SESSION['rep_id'] = (int)$row['id'];
            session_write_close();

            timetable_files_cleanup_if_due(); // at most once a day

            // Reps who haven't uploaded their timetable for this semester go to onboarding first.
            $redirect = rep_needs_timetable((int)$row['id']) ? "/public/onboard.html" : "/dashboard";
            send_json(["success" => true, "redirect" => $redirect]);
        }

        public static function profile(int $repId): array {
            $stmt = db()->prepare(
                "SELECT id, student_id, full_name, email, phone, department_code, cohort_code, onboarded_at
                 FROM course_reps WHERE id = ?"
            );
            $stmt->bind_param("i", $repId);
            $stmt->execute();
            $rep = $stmt->get_result()->fetch_assoc();
            return $rep + academic_names($rep['department_code'], $rep['cohort_code'])
                + ["needs_timetable" => rep_needs_timetable($repId)];
        }
    }
?>
