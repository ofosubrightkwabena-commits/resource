<?php
    require_once __DIR__ . '/../config/load.php';

    $allowedOrigins = app_settings()['allowed_origins'];
    if(isset($_SERVER['HTTP_ORIGIN']) && in_array($_SERVER['HTTP_ORIGIN'],$allowedOrigins,true)){
        header("Access-Control-Allow-Origin: ".$_SERVER['HTTP_ORIGIN']);
        header('Access-Control-Allow-Credentials: true');
        header('Access-Control-Max-Age: 86400');
        header('Vary: Origin');
    }else{
        header("X-Error-Message: Blocked");
        http_response_code(403);
        exit;
    }

    if($_SERVER['REQUEST_METHOD'] === 'OPTIONS'){
        header("Access-Control-Allow-Methods: GET,POST,OPTIONS");
        header("Access-Control-Allow-Headers: Content-Type, Authorization");
        http_response_code(204);
        exit;
    }

    $method = $_SERVER['REQUEST_METHOD'];
    if($method !== 'POST' && $method !== 'GET'){
        http_response_code(403);
        exit;
    }
?>
