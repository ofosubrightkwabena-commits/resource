<?php
    // Talks to the timetable reader (backend/timetable_reader/app.py), the small Python
    // program on this computer that runs python_client.py. Used by the rep app (onboarding
    // upload) and the admin portal (portal HTML backup).
    //
    // PHP reads READER_KEY and READER_PORT from the reader's own settings file,
    // backend/timetable_reader/.env (WIUC_READER_ENV can point elsewhere, e.g. for tests).
    // The Hugging Face token in that file is only used by the Python side.
    //
    // Every failure to reach the reader (not configured, not running, Space asleep or
    // unreachable) throws ReaderUnavailable. Its message is written for the person
    // using the app ("try again later"); details go to the PHP error log.

    class ReaderUnavailable extends RuntimeException {}

    // The reader answered, but refused the request (e.g. an empty file). Safe to show.
    class ReaderRefused extends RuntimeException {}

    const READER_UNAVAILABLE_MESSAGE = "The timetable reader isn't available right now. Please try again later.";

    // KEY=VALUE lines of a .env file; "#" lines and blank lines are skipped, and
    // surrounding quotes are removed.
    function reader_env_values(string $file): array {
        $values = [];
        foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                continue;
            }
            [$key, $value] = array_map('trim', explode('=', $line, 2));
            if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[-1] === $value[0]) {
                $value = substr($value, 1, -1);
            }
            $values[$key] = $value;
        }
        return $values;
    }

    function reader_settings(): array {
        static $settings = null;
        if ($settings !== null) {
            return $settings;
        }
        $file = getenv('WIUC_READER_ENV') ?: __DIR__ . '/../timetable_reader/.env';
        $values = is_readable($file) ? reader_env_values($file) : [];
        if (empty($values['READER_KEY'])) {
            error_log("Timetable reader settings missing or without READER_KEY: $file (run backend/setup/reader_setup.sh)");
            throw new ReaderUnavailable(READER_UNAVAILABLE_MESSAGE);
        }
        $port = (int)($values['READER_PORT'] ?? 8765) ?: 8765;
        $settings = ['url' => "http://127.0.0.1:$port", 'key' => $values['READER_KEY']];
        return $settings;
    }

    /**
     * One request to the reader. Returns [HTTP status, decoded JSON body].
     * $body: null, an array (sent as JSON) or a CURLFile under "image" (multipart).
     */
    function reader_call(string $method, string $path, $body = null, int $timeout = 20): array {
        $s = reader_settings();
        $ch = curl_init($s['url'] . $path);
        $headers = ['X-Reader-Key: ' . $s['key'], 'Accept: application/json'];
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ];
        if ($body instanceof CURLFile) {
            $opts[CURLOPT_POSTFIELDS] = ['image' => $body];
        } elseif (is_array($body)) {
            $opts[CURLOPT_POSTFIELDS] = json_encode($body);
            $headers[] = 'Content-Type: application/json';
        }
        $opts[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $opts);

        $raw = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);

        if ($raw === false) {
            error_log("Timetable reader unreachable ($method $path): $error");
            throw new ReaderUnavailable(READER_UNAVAILABLE_MESSAGE);
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            error_log("Timetable reader sent a non-JSON reply ($method $path, HTTP $status)");
            throw new ReaderUnavailable(READER_UNAVAILABLE_MESSAGE);
        }
        if ($status === 401) {
            error_log("Timetable reader refused the key: restart it after changing READER_KEY (sudo systemctl restart wiuc-timetable-reader)");
            throw new ReaderUnavailable(READER_UNAVAILABLE_MESSAGE);
        }
        if ($status >= 500) {
            error_log("Timetable reader error ($method $path, HTTP $status): " . ($data['error'] ?? ''));
            throw new ReaderUnavailable(READER_UNAVAILABLE_MESSAGE);
        }
        return [$status, $data];
    }

    // {"ok": true, "configured": true|false}
    function reader_health(): array {
        [, $data] = reader_call('GET', '/health', null, 5);
        return $data;
    }

    // Queues a screenshot; returns the reader's job token.
    function reader_submit(string $filePath, string $fileName, string $mime): string {
        [$status, $data] = reader_call('POST', '/jobs', new CURLFile($filePath, $mime, $fileName), 60);
        if ($status !== 202 || !isset($data['token']) || !is_string($data['token'])) {
            throw new ReaderRefused($data['error'] ?? "The screenshot couldn't be sent to the timetable reader.");
        }
        return $data['token'];
    }

    /**
     * A job's state:
     *   queued    position, estimated_seconds (may be null)
     *   running
     *   done      result: {"timetable": [...], "warnings": [...], "meta": {...}}
     *   error     error (message), quota (true when today's GPU time is used up)
     *   cancelled
     *   lost      the reader restarted or the job is over an hour old: upload again
     * (from python_client.py's check())
     */
    function reader_check(string $token): array {
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
            return ['status' => 'lost'];
        }
        [$status, $data] = reader_call('GET', '/jobs/' . $token, null, 20);
        if ($status === 404) {
            return ['status' => 'lost'];
        }
        return $data;
    }

    // The portal timetable page's HTML -> the same result as a screenshot (no GPU time).
    function reader_parse_html(string $html): array {
        [$status, $data] = reader_call('POST', '/parse-html', ['html' => $html], 90);
        if ($status !== 200 || !isset($data['result']) || !is_array($data['result'])) {
            throw new ReaderRefused($data['error'] ?? "The timetable page couldn't be read.");
        }
        return $data['result'];
    }

    // The whole school's timetable page (FET export) -> ["groups" => [["name", "timetable", "warnings"], ...]].
    // Read on this computer by html_parser.py: no Hugging Face call.
    function reader_parse_school_html(string $html): array {
        [$status, $data] = reader_call('POST', '/parse-school-html', ['html' => $html], 120);
        if ($status === 404) {
            error_log("Timetable reader has no /parse-school-html: re-run sudo bash backend/setup/reader_setup.sh");
            throw new ReaderUnavailable(READER_UNAVAILABLE_MESSAGE);
        }
        if ($status !== 200 || !isset($data['result']['groups']) || !is_array($data['result']['groups'])) {
            throw new ReaderRefused($data['error'] ?? "The school timetable page couldn't be read.");
        }
        return $data['result'];
    }
?>
