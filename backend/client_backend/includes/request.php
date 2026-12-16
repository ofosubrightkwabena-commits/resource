<?php
    // The decoded JSON request body, or [] when it is missing or invalid.
    function json_body(): array {
        static $body = null;
        if ($body === null) {
            $decoded = json_decode(file_get_contents('php://input') ?: '', true);
            $body = is_array($decoded) ? $decoded : [];
        }
        return $body;
    }

    // A positive integer, or null when the value isn't one.
    function positive_int($value): ?int {
        $int = filter_var($value, FILTER_VALIDATE_INT, ["options" => ["min_range" => 1]]);
        return $int === false ? null : $int;
    }

    // A trimmed string cut to $max characters, or null when empty.
    function optional_text($value, int $max): ?string {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        return $value === '' ? null : mb_substr($value, 0, $max);
    }
?>
