<?php
    require_once '../api/authadmin.php';
    class Auth{
        public static function AdminAuthService(array $request_body){
            $email = $request_body['email'];
            $password = $request_body['password'];
            
            AuthenticateAdmin::Authadmin($email,$password);
        }
    }
?>