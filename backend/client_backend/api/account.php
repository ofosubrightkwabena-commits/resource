<?php
    require_once __DIR__ . '/../db_connect/config.php';
    require_once __DIR__ . '/login.php';

    // A field failed validation; the message is safe to show to the rep.
    class AccountError extends RuntimeException{
        public function __construct(string $message, public readonly int $status = 422){
            parent::__construct($message);
        }
    }

    // Changes a rep may make to their own account. Name, email, student ID,
    // school, programme and level are managed by the admin. Reps can't delete
    // their account.
    class Account{
        public const MIN_PASSWORD_LENGTH = 8;

        // Saves the phone number (null or "" removes it). Returns the updated profile.
        public static function updatePhone(int $repId, ?string $phone): array {
            $phone = self::normalisePhone($phone);
            $stmt = db()->prepare("UPDATE course_reps SET phone = ? WHERE id = ?");
            $stmt->bind_param("si", $phone, $repId);
            $stmt->execute();
            return AuthenticateUser::profile($repId);
        }

        public static function changePassword(int $repId, string $current, string $new): void {
            $conn = db();
            $stmt = $conn->prepare("SELECT password_hash FROM course_reps WHERE id = ?");
            $stmt->bind_param("i", $repId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();

            if (!$row || !password_verify($current, $row['password_hash'])) {
                throw new AccountError("Your current password is incorrect.", 403);
            }
            if (mb_strlen($new) < self::MIN_PASSWORD_LENGTH) {
                throw new AccountError("The new password must be at least " . self::MIN_PASSWORD_LENGTH . " characters long.");
            }
            if (strlen($new) > 72) { // bcrypt ignores anything after 72 bytes
                throw new AccountError("The new password must be at most 72 characters long.");
            }
            if (password_verify($new, $row['password_hash'])) {
                throw new AccountError("The new password must be different from the current one.");
            }

            $hash = password_hash($new, PASSWORD_DEFAULT);
            $stmt = $conn->prepare("UPDATE course_reps SET password_hash = ? WHERE id = ?");
            $stmt->bind_param("si", $hash, $repId);
            $stmt->execute();

            // A record the rep will notice if someone else changed it.
            $stmt = $conn->prepare(
                "INSERT INTO notifications (rep_id, type, title, message)
                 VALUES (?, 'password_changed', 'Password changed',
                         'Your password was changed. If this wasn''t you, contact the admin immediately.')"
            );
            $stmt->bind_param("i", $repId);
            $stmt->execute();
        }

        // "024 123 4567" -> "0241234567"; "+233 24 123 4567" -> "+233241234567".
        private static function normalisePhone(?string $phone): ?string {
            $phone = trim($phone ?? '');
            if ($phone === '') {
                return null;
            }
            if (!preg_match('/^\+?[0-9 ()\-]+$/', $phone)) {
                throw new AccountError("Phone numbers may only contain digits, spaces, dashes and a leading +.");
            }
            $digits = preg_replace('/\D/', '', $phone);
            if (strlen($digits) < 9 || strlen($digits) > 15) {
                throw new AccountError("Enter a valid phone number (9 to 15 digits).");
            }
            return (str_starts_with($phone, '+') ? '+' : '') . $digits;
        }
    }
?>
