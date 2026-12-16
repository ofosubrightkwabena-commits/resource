<?php
    require_once __DIR__ . '/../api/account.php';
    require_once __DIR__ . '/../includes/request.php';
    require_once __DIR__ . '/../includes/session.php';

    class AccountService{
        // POST /update-profile  {phone}
        public static function UpdateProfile(){
            $repId = require_rep();
            $body = json_body();
            if (!array_key_exists('phone', $body) || !(is_string($body['phone']) || $body['phone'] === null)) {
                send_json(["success" => false, "error" => "phone is required (use an empty string to remove it)."], 422);
            }
            self::run(fn() => ["rep" => Account::updatePhone($repId, $body['phone'])]);
        }

        // POST /change-password  {current_password, new_password}
        public static function ChangePassword(){
            $repId = require_rep();
            $body = json_body();
            $current = $body['current_password'] ?? null;
            $new = $body['new_password'] ?? null;
            if (!is_string($current) || $current === '' || !is_string($new) || $new === '') {
                send_json(["success" => false, "error" => "Current and new password are required."], 422);
            }

            self::run(function () use ($repId, $current, $new) {
                Account::changePassword($repId, $current, $new);
                // New session id after a password change.
                start_rep_session();
                session_regenerate_id(true);
                session_write_close();
                return ["message" => "Password changed."];
            });
        }

        private static function run(callable $action): void {
            try {
                send_json(["success" => true] + $action());
            } catch (AccountError $e) {
                send_json(["success" => false, "error" => $e->getMessage()], $e->status);
            } catch (Throwable $e) {
                error_log("Account request failed: " . $e);
                send_json(["success" => false, "error" => "Something went wrong, please try again."], 500);
            }
        }
    }
?>
