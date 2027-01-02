<?php
    require_once __DIR__ . '/../db/config.php';
    require_once __DIR__ . '/../helpers/json.php';
    require_once __DIR__ . '/../../shared/reader.php';
    require_once __DIR__ . '/../../shared/timetable_files.php';
    require_once __DIR__ . '/../../shared/school_timetable.php';
    require_once __DIR__ . '/../../shared/free_halls.php';

    // "Import school timetable" on the Overview page (see backend/shared/school_timetable.php).
    // Preview reads the file and shows what would be saved; Save makes it the semester's
    // timetable. Optional: the normal cycle works without it.
    class School{
        // Reads the school's timetable page (the whole FET export as text) and stores it
        // as an import waiting to be saved. Returns the preview.
        public static function Preview(array $admin, string $html, string $name){
            $term = db()->query("SELECT id, name FROM academic_terms WHERE is_current = 1 LIMIT 1")->fetch_assoc();
            if (!$term) {
                send_error("There is no current semester. Make one current on the Semesters page first.", 409);
            }
            $termId = (int)$term['id'];
            if (strlen($html) > SCHOOL_MAX_BYTES) {
                send_error("The file is too large. The limit is " . (SCHOOL_MAX_BYTES / 1048576) . " MB.", 413);
            }
            if (stripos($html, '<table') === false) {
                send_error("This doesn't look like the school's timetable page. Choose the .html file exported from the timetable program (FET).", 415);
            }

            try {
                $result = reader_parse_school_html($html);
            } catch (ReaderUnavailable $e) {
                send_error(READER_UNAVAILABLE_MESSAGE, 503);
            } catch (ReaderRefused $e) {
                send_error("The file couldn't be read as a school timetable: " . $e->getMessage(), 422);
            }
            $parsed = school_parse($result);
            if (count($parsed['lectures']) === 0) {
                send_error("No Monday to Friday lectures with a venue were found in this file. Check that it is the school's timetable page with one table per class.", 422);
            }

            $dir = timetable_upload_dir();
            if ($dir === null) {
                send_error("The file couldn't be saved on the server. Please try again later.", 500);
            }
            $file = sprintf("school_%s_%s.html", gmdate('Ymd-His'), bin2hex(random_bytes(4)));
            if (file_put_contents("$dir/$file", $html) === false) {
                error_log("Couldn't store a school timetable in $dir");
                send_error("The file couldn't be saved on the server. Please try again later.", 500);
            }
            $path = "timetables/$file";
            $original = mb_substr(basename(trim($name)) ?: 'timetable.html', 0, 255);
            $size = strlen($html);
            $json = json_encode($result);
            $adminId = (int)$admin['id'];

            // An earlier preview that wasn't saved is set aside.
            $stmt = db()->prepare(
                "UPDATE timetable_uploads SET status = 'rejected', error_message = 'Replaced by a newer preview.'
                 WHERE term_id = ? AND source = 'school_html' AND status = 'extracted'"
            );
            $stmt->bind_param("i", $termId);
            $stmt->execute();
            $stmt->close();

            $stmt = db()->prepare(
                "INSERT INTO timetable_uploads
                    (rep_id, term_id, source, file_path, original_name, mime_type, file_size, entered_by, status, extracted_json, processed_at)
                 VALUES (NULL, ?, 'school_html', ?, ?, 'text/html', ?, ?, 'extracted', ?, UTC_TIMESTAMP())"
            );
            $stmt->bind_param("issiis", $termId, $path, $original, $size, $adminId, $json);
            $stmt->execute();
            $uploadId = db()->insert_id;
            $stmt->close();

            $current = school_import($termId);
            send_json([
                "success"       => true,
                "upload_id"     => $uploadId,
                "semester_name" => $term['name'],
                "file_name"     => $original,
                "replaces"      => $current,            // the import this one would replace, or null
                "summary"       => school_summary($parsed, school_venues($parsed['lectures'])),
            ]);
        }

        public static function Save(array $admin, int $uploadId){
            try {
                $r = school_save($uploadId, (int)$admin['id']);
            } catch (TimetableError $e) {
                send_error($e->getMessage(), $e->status);
            }
            $s = $r['summary'];
            $n = fn(int $count, string $one, string $many) => $count . ' ' . ($count === 1 ? $one : $many);
            $parts = ["The school timetable has been saved: " . $n($s['classes'], 'class', 'classes') . ", "
                . $n($s['lectures'], 'lecture', 'lectures') . "."];
            if ($r['halls_added'] > 0) {
                $parts[] = $n($r['halls_added'], 'new hall was', 'new halls were') . " added to the Halls page; check which should be restricted.";
            }
            if ($r['reps_moved'] > 0) {
                $parts[] = $n($r['reps_moved'], 'rep was', 'reps were') . " moved to the same class group in this file.";
            }
            if ($r['reps_to_choose'] > 0) {
                $parts[] = $n($r['reps_to_choose'], "rep's class group isn't", "reps' class groups aren't")
                    . " in this file; they will choose again when they next sign in.";
            }
            if ($r['releases_dropped'] > 0) {
                $parts[] = $n($r['releases_dropped'], 'passed-on lecture', 'passed-on lectures')
                    . " had no match and " . ($r['releases_dropped'] === 1 ? 'was' : 'were') . " removed; " . ($r['releases_dropped'] === 1 ? 'its rep has' : 'their reps have') . " been notified.";
            }
            $status = free_halls_status();
            if ($status && $status['calculated_at'] === null) {
                $parts[] = "You can now click \"Calculate free halls\".";
            }
            send_json([
                "success"    => true,
                "message"    => implode(' ', $parts),
                "result"     => $r,
                "free_halls" => $status,
            ]);
        }
    }
?>
