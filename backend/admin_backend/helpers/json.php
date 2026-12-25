<?php
    function send_json($data, $status = 200) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code($status);
        echo json_encode($data);
        exit;
    }

    // Shorthand for a failed request with a message the frontend can show.
    function send_error(string $message, int $status = 400, array $extra = []) {
        send_json(array_merge(['success' => false, 'message' => $message], $extra), $status);
    }
?>
