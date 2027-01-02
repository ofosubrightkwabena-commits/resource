<?php
    require_once __DIR__ . '/../api/login.php';
    require_once __DIR__ . '/../includes/request.php';
    require_once __DIR__ . '/../includes/session.php';

    class Auth{
        // POST /login  {email, password}
        public static function Authservice(){
            $data = json_body();
            $email = is_string($data['email'] ?? null) ? trim($data['email']) : '';
            $password = is_string($data['password'] ?? null) ? $data['password'] : '';

            if ($email === '' || $password === '') {
                send_json(["error" => "Email and password are required."], 422);
            }

            AuthenticateUser::Authlogin($email,$password);
        }

        // POST /logout
        public static function Logout(){
            end_rep_session();
            send_json(["success" => true, "redirect" => "/public/userin.html"]);
        }

        // GET /me  (name and role for the sidebar)
        public static function Me(){
            $repId = require_rep(onboardingAllowed: true);
            send_json(["success" => true, "rep" => AuthenticateUser::profile($repId)]);
        }
    }
?>
