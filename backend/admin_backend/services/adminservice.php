<?php
    require_once __DIR__ . '/../api/authadmin.php';
    require_once __DIR__ . '/../helpers/session.php';

    class Auth{
        const MIN_PASSWORD_LENGTH = 12;
        const MAX_PASSWORD_LENGTH = 1024;

        public static function AdminSignupService(array $request_body){
            $email = self::email($request_body);
            $password = self::password($request_body);
            if(mb_strlen($password) < self::MIN_PASSWORD_LENGTH){
                send_error("Your passphrase must be at least ".self::MIN_PASSWORD_LENGTH." characters long.", 422);
            }
            $inviteCode = $request_body['invite_code'] ?? '';
            if(!is_string($inviteCode) || trim($inviteCode) === '' || strlen($inviteCode) > 64){
                send_error("Enter the invite code you were given.", 422);
            }
            AuthenticateAdmin::Signup($email,$password,$inviteCode);
        }

        public static function AdminAuthService(array $request_body){
            $email = self::email($request_body);
            $password = self::password($request_body);

            AuthenticateAdmin::Authadmin($email,$password);
        }

        // Lets the frontend ask "is this browser signed in?" when the page loads.
        // Also counts as activity, so it keeps an active session alive.
        public static function SessionService(array $request_body){
            $admin = current_admin($reason);
            if(!$admin){
                $data = ["success" => true, "authenticated" => false];
                if($reason === 'expired'){
                    $data["message"] = "Your session has expired. Please sign in again.";
                }
                send_json($data);
            }
            send_json([
                "success" => true,
                "authenticated" => true,
                "admin" => ["email" => $admin['email'], "full_name" => $admin['full_name']]
            ]);
        }

        public static function LogoutService(array $request_body){
            end_admin_session();
            send_json(["success" => true, "message" => "You have been signed out."]);
        }

        // The server enforces the institutional domain, not just the browser.
        private static function email(array $body): string{
            $email = $body['email'] ?? '';
            $email = is_string($email) ? strtolower(trim($email)) : '';
            $domain = strtolower(app_settings()['admin_email_domain']);
            $suffix = '@'.$domain;
            if(strlen($email) > 254 || !filter_var($email,FILTER_VALIDATE_EMAIL)
                || substr($email,-strlen($suffix)) !== $suffix){
                send_error("Enter an approved institutional email address ending in {$suffix}.", 422);
            }
            return $email;
        }

        private static function password(array $body): string{
            $password = $body['password'] ?? '';
            if(!is_string($password) || $password === ''){
                send_error("Enter your administrative passphrase.", 422);
            }
            if(strlen($password) > self::MAX_PASSWORD_LENGTH){
                send_error("That passphrase is too long.", 422);
            }
            return $password;
        }
    }
?>
