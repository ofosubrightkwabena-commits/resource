<?php
    require_once __DIR__ . '/../db/config.php';
    require_once __DIR__ . '/../helpers/json.php';
    require_once __DIR__ . '/reps.php';
    require_once __DIR__ . '/bookings.php';
    require_once __DIR__ . '/../../shared/free_halls.php';

    // The signed-in admin's own details, and the Overview summary.
    class AdminProfile{
        const ROLE = "System Administrator";

        public static function Get(int $adminId){
            send_json(["success" => true, "profile" => self::load($adminId)]);
        }

        public static function Update(int $adminId, string $fullName, string $staffId, string $currentPassword, string $newPassword){
            $conn = db();
            if($newPassword !== ''){
                $stmt = $conn->prepare("SELECT admin_password FROM admins WHERE id = ?");
                $stmt->bind_param("i",$adminId);
                $stmt->execute();
                $hash = $stmt->get_result()->fetch_assoc()['admin_password'] ?? '';
                $stmt->close();
                if(!$hash || !password_verify($currentPassword,$hash)){
                    send_error("Your current passphrase is not correct.", 401);
                }
                $newHash = password_hash($newPassword,PASSWORD_DEFAULT);
                $stmt = $conn->prepare("UPDATE admins SET admin_password = ? WHERE id = ?");
                $stmt->bind_param("si",$newHash,$adminId);
                $stmt->execute();
                $stmt->close();
            }

            $name = $fullName === '' ? null : $fullName;
            $staff = $staffId === '' ? null : $staffId;
            $stmt = $conn->prepare("UPDATE admins SET full_name = ?, staff_id = ? WHERE id = ?");
            $stmt->bind_param("ssi",$name,$staff,$adminId);
            $stmt->execute();
            $stmt->close();

            send_json([
                "success" => true,
                "message" => $newPassword !== '' ? "Your profile and passphrase have been updated." : "Your profile has been updated.",
                "profile" => self::load($adminId)
            ]);
        }

        public static function Overview(int $adminId){
            $active = db()->query("SELECT COUNT(*) AS n FROM admins WHERE status = 'active'")->fetch_assoc();
            $recent = db()->query(
                "SELECT full_name, student_id, status, created_at FROM course_reps ORDER BY created_at DESC, id DESC LIMIT 5"
            )->fetch_all(MYSQLI_ASSOC);

            send_json([
                "success" => true,
                "profile" => self::load($adminId),
                "reps" => CourseReps::counts(),
                "bookings_today" => Bookings::todaySummary(),
                "free_halls" => free_halls_status(),
                "recent_reps" => $recent,
                "active_admins" => (int)$active['n'],
                "signed_in_at" => isset($_SESSION['signed_in_at']) ? gmdate('Y-m-d H:i:s',(int)$_SESSION['signed_in_at']) : null
            ]);
        }

        public static function load(int $adminId): array{
            $stmt = db()->prepare("SELECT admin_email, full_name, staff_id, signed_up_at, last_login_at FROM admins WHERE id = ?");
            $stmt->bind_param("i",$adminId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            return [
                "email" => $row['admin_email'],
                "full_name" => $row['full_name'],
                "staff_id" => $row['staff_id'],
                "role" => self::ROLE,
                "signed_up_at" => $row['signed_up_at'],
                "last_login_at" => $row['last_login_at'],
            ];
        }
    }
?>
