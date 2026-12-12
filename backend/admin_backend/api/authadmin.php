<?php
    include '../helpers/json.php';
    
    class AuthenticateAdmin{
        public static function Authadmin(string $email, string $password){
            include "../db/config.php";
            $query = "SELECT admin_password FROM admins WHERE admin_email = ?";
            $stmt = $conn->prepare($query);
            $stmt->bind("s",$email);
            $stmt->execute();
            $result = $stmt->get_result();
            if($result->num_rows > 0){
                $row = $result->fetch_assoc();
                if (password_verify($password,$row['admin_password'])) {
                    // Write code to send otp
                } else {
                    send_json([
                        "success" => false,
                        "otp_required" => false,
                        "challenge_token" => "Invalid Credentials",
                        "message" => "Invalid Credentials",
                        "expires_in" => 0
                    ]);
                }
                $stmt->close();
                $conn->close();
            }else{
                $hashed_password = password_hash($password,PASSWORD_DEFAULT);
                $query = "INSERT INTO admin_table (email,password) VALUES (?,?)";
                $stmt = $conn->prepare($query);
                $stmt->bind_param("ss",$email,$hashed_password);
                if ($stmt->execute()) {
                    // Write code to send otp
                } else {
                    send_json([
                        "success" => false,
                        "otp_required" => false,
                        "challenge_token" => "Server Timeout",
                        "message" => "Server Timeout",
                        "expires_in" => 0
                    ]);
                }
                $stmt->close();
                $conn->close();
            }
        }
    }
?>