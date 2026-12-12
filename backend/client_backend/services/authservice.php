<?php
    require_once 'api/login.php';
    class Auth{
        public static function Authservice(){
            $raw = file_get_contents('php://input');
            $data = json_decode($raw, true);
            $email = trim($data['email']);
            $password = $data['password'];

            AuthenticateUser::Authlogin($email,$password);
        }
    }
?>