<?php
// Checks the timetable reader from the command line (the same way the apps call it).
//
//   php backend/admin_backend/bin/reader.php health
//   php backend/admin_backend/bin/reader.php try  path/to/screenshot.png
//   php backend/admin_backend/bin/reader.php html path/to/timetable_page.html
//
// "try" sends a real screenshot to the Space, which uses the daily GPU quota
// (about 35 screenshots a day), so try one or two, not loops.
// It reads READER_KEY from backend/timetable_reader/.env, like the apps do.

require_once __DIR__ . '/../../shared/reader.php';

if (PHP_SAPI !== 'cli') {
    exit(1);
}

function out(string $line = ''): void { fwrite(STDOUT, $line . PHP_EOL); }
function fail(string $line): void { fwrite(STDERR, $line . PHP_EOL); exit(1); }

function show_result(array $result): void {
    $rows = $result['timetable'] ?? [];
    out(count($rows) . " lecture(s):");
    foreach ($rows as $r) {
        out(sprintf("  %-9s %s-%s  %-10s %-32s %s / %s",
            $r['day'] ?? '?', $r['start_time'] ?? '?', $r['end_time'] ?? '?',
            $r['course_code'] ?? '', mb_strimwidth((string)($r['course_title'] ?? ''), 0, 32, '…'),
            $r['block'] ?? '-', $r['hall'] ?? '-'));
    }
    foreach ($result['warnings'] ?? [] as $w) {
        out("  warning: $w");
    }
}

$command = $argv[1] ?? '';
try {
    switch ($command) {
        case 'health':
            $h = reader_health();
            out("The reader is running.");
            out($h['configured'] ? "Token and Space are set." : "TIMETABLE_SPACE or TIMETABLE_HF_TOKEN is empty in backend/timetable_reader/.env (restart the reader after setting them).");
            break;

        case 'try':
            $file = $argv[2] ?? '';
            if (!is_file($file)) {
                fail("Give the path of a screenshot: php reader.php try path/to/screenshot.png");
            }
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file) ?: 'application/octet-stream';
            $token = reader_submit($file, basename($file), $mime);
            out("Sent. Waiting for the result...");
            $deadline = time() + 300;
            while (true) {
                $info = reader_check($token);
                $status = $info['status'] ?? 'lost';
                if ($status === 'done') {
                    show_result($info['result'] ?? []);
                    break;
                }
                if (in_array($status, ['error', 'cancelled', 'lost'], true)) {
                    fail("Finished with status $status" . (isset($info['error']) ? ": {$info['error']}" : "")
                        . (!empty($info['quota']) ? " (today's GPU quota is used up)" : ""));
                }
                if (time() > $deadline) {
                    fail("No result after 5 minutes.");
                }
                out("  $status" . ($status === 'queued' && isset($info['position']) ? ", {$info['position']} ahead" : ""));
                sleep(2);
            }
            break;

        case 'html':
            $file = $argv[2] ?? '';
            if (!is_file($file)) {
                fail("Give the path of the saved timetable page: php reader.php html page.html");
            }
            show_result(reader_parse_html(file_get_contents($file)));
            break;

        default:
            fail("Usage: php reader.php health | try <screenshot> | html <page.html>");
    }
} catch (ReaderUnavailable $e) {
    fail("The reader can't be reached. Check: sudo systemctl status wiuc-timetable-reader"
        . " and sudo journalctl -u wiuc-timetable-reader -n 50 (details are also in the PHP error log).");
} catch (ReaderRefused $e) {
    fail("The reader refused it: " . $e->getMessage());
}
