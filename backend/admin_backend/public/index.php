<?php
    require_once __DIR__ . '/../helpers/json.php';

    // Any unexpected error (database down, mail server unreachable...) is logged
    // on the server and the browser gets a plain message instead of details.
    set_exception_handler(function(Throwable $e){
        error_log('admin_backend: '.$e);
        send_error("Something went wrong on the server. Please try again shortly.", 500);
    });

    require_once __DIR__ . '/../helpers/cors.php';
    require_once __DIR__ . '/../helpers/actions.php';
?>
