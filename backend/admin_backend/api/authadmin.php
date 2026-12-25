<?php
    require_once __DIR__ . '/../db/config.php';
    require_once __DIR__ . '/../helpers/json.php';
    require_once __DIR__ . '/../helpers/session.php';

    class AuthenticateAdmin{
        // Used when there is no real hash, so a missing account or invite takes as
        // long to check as a real one and response time reveals nothing.
        private const DUMMY_HASH = '$2y$10$buAPtF7fQ4Iq.gPyaqYMo.MNhebgMoAXiD6F9QCIvIBwYF8pQvZLa';

        // Invite codes are shown as XXXX-XXXX-XXXX; spaces, dashes and case don't matter.
        public static function normaliseInviteCode(string $code): string{
            return strtoupper(preg_replace('/[\s\-]+/','',$code));
        }

        /**
         * First-time account creation. Needs an email on the allowlist AND the
         * one-time invite code the system owner generated for it (bin/admins.php),
         * so knowing an allowlisted email is not enough to take the account.
         */
        public static function Signup(string $email, string $password, string $inviteCode){
            $admin = self::findByEmail($email);
            self::refuseIfLocked($admin);

            if($admin && $admin['status'] === 'active'){
                send_error("An account already exists for this email. Please sign in instead.", 409);
            }

            $codeOk = password_verify(self::normaliseInviteCode($inviteCode), $admin['invite_code_hash'] ?? self::DUMMY_HASH);
            $usable = $admin && $admin['status'] === 'allowed' && $admin['invite_code_hash'] && (int)$admin['invite_valid'] === 1;

            if(!$usable || !$codeOk){
                if($admin && $admin['status'] === 'allowed' && $admin['invite_code_hash'] && !$codeOk){
                    self::recordFailure((int)$admin['id']);
                }
                send_error("That email and invite code don't match a valid invitation, or the invite has expired. Ask the system owner for a new invite.", 403);
            }

            $hashed_password = password_hash($password,PASSWORD_DEFAULT);
            // The status check in WHERE stops two sign-ups for the same email racing each other.
            $stmt = db()->prepare(
                "UPDATE admins SET admin_password = ?, status = 'active', signed_up_at = NOW(), last_login_at = NOW(),
                        invite_code_hash = NULL, invite_expires_at = NULL, failed_logins = 0, locked_until = NULL
                 WHERE id = ? AND status = 'allowed'"
            );
            $stmt->bind_param("si",$hashed_password,$admin['id']);
            $stmt->execute();
            $changed = $stmt->affected_rows;
            $stmt->close();
            if($changed !== 1){
                send_error("An account already exists for this email. Please sign in instead.", 409);
            }

            sign_in_admin((int)$admin['id'],$admin['admin_email']);
            send_json([
                "success" => true,
                "authenticated" => true,
                "message" => "Your administrator account has been created and you are signed in.",
                "admin" => ["email" => $admin['admin_email'], "full_name" => $admin['full_name']]
            ]);
        }

        // Every sign-in: check the passphrase and start the session.
        public static function Authadmin(string $email, string $password){
            $admin = self::findByEmail($email);
            self::refuseIfLocked($admin);
            $hash = $admin['admin_password'] ?? null;

            $valid = password_verify($password,$hash ?: self::DUMMY_HASH);

            if(!$admin || !$hash || !$valid || $admin['status'] !== 'active'){
                if($admin && $hash){
                    self::recordFailure((int)$admin['id']);
                }
                send_error("Invalid email or passphrase.", 401);
            }

            $newHash = password_needs_rehash($hash,PASSWORD_DEFAULT) ? password_hash($password,PASSWORD_DEFAULT) : $hash;
            $stmt = db()->prepare("UPDATE admins SET admin_password = ?, failed_logins = 0, locked_until = NULL, last_login_at = NOW() WHERE id = ?");
            $stmt->bind_param("si",$newHash,$admin['id']);
            $stmt->execute();
            $stmt->close();

            sign_in_admin((int)$admin['id'],$admin['admin_email']);
            send_json([
                "success" => true,
                "authenticated" => true,
                "message" => "Administrator authentication was successful.",
                "admin" => ["email" => $admin['admin_email'], "full_name" => $admin['full_name']]
            ]);
        }

        private static function refuseIfLocked(?array $admin){
            if($admin && (int)$admin['locked_seconds'] > 0){
                $minutes = (int)ceil($admin['locked_seconds'] / 60);
                send_error("Too many incorrect attempts. Try again in {$minutes} ".($minutes === 1 ? "minute" : "minutes").".", 429);
            }
        }

        // A wrong passphrase or invite code. After max_failed_attempts in a row the
        // account is locked for lockout_minutes.
        private static function recordFailure(int $adminId){
            $limits = app_settings()['login'];
            $max = (int)$limits['max_failed_attempts'];
            $lock = (int)$limits['lockout_minutes'];
            $stmt = db()->prepare(
                "UPDATE admins SET failed_logins = failed_logins + 1,
                    locked_until = IF(failed_logins >= ?, NOW() + INTERVAL ? MINUTE, NULL),
                    failed_logins = IF(failed_logins >= ?, 0, failed_logins)
                 WHERE id = ?"
            );
            $stmt->bind_param("iiii",$max,$lock,$max,$adminId);
            $stmt->execute();
            $stmt->close();
        }

        private static function findByEmail(string $email){
            $stmt = db()->prepare(
                "SELECT id, admin_email, admin_password, status, full_name, invite_code_hash,
                        COALESCE(invite_expires_at > NOW(), 0) AS invite_valid,
                        GREATEST(TIMESTAMPDIFF(SECOND, NOW(), COALESCE(locked_until, NOW())), 0) AS locked_seconds
                 FROM admins WHERE admin_email = ?"
            );
            $stmt->bind_param("s",$email);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            return $row ?: null;
        }
    }
?>
