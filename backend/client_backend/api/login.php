<?php
    include 'includes/json.php';
    
    class AuthenticateUser{
        public static function Authlogin(string $email, string $password){
            include 'db_connect/config.php';
            $query = "SELECT usr_passcode FROM users WHERE user_name = ?";
            $stmt = $conn->prepare($query);
            $stmt->bind_param("s",$email);
            $stmt->execute();
            $result = $stmt->get_result();
            if($result->num_rows > 0){
                $row = $result->fetch_assoc();
                $retVal = (password_verify($password,$row['usr_passcode'])) ? send_json(["redirect"=>"/public/onboard.html"]) : send_json(["error" => "Invalid Credentials"]);
                echo $retVal;
                session_start();
            }else{
                send_json(["error"=>"Non-exsistent Account, Contact Admin"]);
            }
        }
    }
?>