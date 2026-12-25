<?php
    require_once __DIR__ . '/includes/json.php';

    // Any unexpected error (database down, out-of-date schema...) is logged on the
    // server, and the browser gets a plain JSON message instead of an empty 500.
    set_exception_handler(function (Throwable $e) {
        error_log('client_backend: ' . $e);
        send_json(["success" => false, "error" => "Something went wrong on the server. Please try again shortly."], 500);
    });

    include __DIR__ . '/includes/cors.php';
    include __DIR__ . '/includes/pages.php';
?>
