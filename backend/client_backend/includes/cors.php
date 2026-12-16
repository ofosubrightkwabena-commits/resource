<?php
    // Requests through the Vite proxy are same-origin, and browsers send no
    // Origin header on same-origin GETs, so a missing Origin is allowed.
    // Cross-origin requests must come from a listed origin.
    $allowedOrigins = ["http://localhost:5173"];
    $origin = $_SERVER['HTTP_ORIGIN'] ?? null;

    if ($origin !== null) {
        if (!in_array($origin, $allowedOrigins, true)) {
            header("X-Error-Message: Blocked");
            http_response_code(403);
            exit;
        }
        header("Access-Control-Allow-Origin: " . $origin);
        header('Access-Control-Allow-Credentials: true');
        header('Access-Control-Max-Age: 86400');
        header('Vary: Origin');
    }

    if($_SERVER['REQUEST_METHOD'] === 'OPTIONS'){
        header("Access-Control-Allow-Methods: GET,POST,OPTIONS");
        header("Access-Control-Allow-Headers: Content-Type, Authorization");
        http_response_code(204);
        exit;
    }

    $method = $_SERVER['REQUEST_METHOD'];
    if($method !== 'POST' && $method !== 'GET'){
        http_response_code(405);
        exit;
    }
?>
