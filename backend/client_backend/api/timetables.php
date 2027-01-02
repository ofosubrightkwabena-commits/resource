<?php
    require_once __DIR__ . '/../db_connect/config.php';
    require_once __DIR__ . '/../includes/policy.php';
    require_once __DIR__ . '/../../shared/reader.php';
    require_once __DIR__ . '/../../shared/timetables.php';
    require_once __DIR__ . '/../../shared/timetable_files.php';
    require_once __DIR__ . '/../../shared/school_timetable.php';

    /**
     * Onboarding: the rep uploads one screenshot of their timetable, the timetable reader
     * extracts the lectures, the rep corrects them and submits. No admin approval: a
     * submitted timetable counts straight away. If the reader fails, the rep is told to
     * try again later.
     *
     * Upload states (timetable_uploads.status):
     *   processing  sent to the reader (reader_job = its job token)
     *   extracted   rows read (extracted_json), waiting for the rep to check and submit
     *   verified    submitted: the rep's current timetable
     *   failed      couldn't be read (error_message)
     *
     * Once the admin has imported the school timetable for the semester, reps don't
     * upload: they pick their class group in it (chooseGroup), and that is their timetable.
     */
    class Timetables{
        const MAX_BYTES = 5 * 1024 * 1024;   // also in client_backend/.user.ini
        const UPLOADS_PER_DAY = 5;           // per rep: every read uses the school's daily GPU quota
        const MIME_EXT = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];
        const READ_TIMEOUT_MINUTES = 15;

        // What the onboarding page (and Account Settings) needs when it opens.
        // needs_timetable: the rep hasn't saved their own timetable for this semester yet,
        // so the app is closed to them. returning: they did for an earlier semester.
        public static function state(int $repId): array {
            $termId = current_term_id();
            $stmt = db()->prepare("SELECT onboarded_at FROM course_reps WHERE id = ?");
            $stmt->bind_param("i", $repId);
            $stmt->execute();
            $onboarded = $stmt->get_result()->fetch_assoc()['onboarded_at'] ?? null;
            $semesterName = null;
            if ($termId !== null) {
                $stmt = db()->prepare("SELECT name FROM academic_terms WHERE id = ?");
                $stmt->bind_param("i", $termId);
                $stmt->execute();
                $semesterName = $stmt->get_result()->fetch_assoc()['name'] ?? null;
            }

            $current = null;
            $inProgress = null;
            if ($termId !== null) {
                $stmt = db()->prepare(
                    "SELECT u.id, u.source, u.class_group, u.processed_at, (SELECT COUNT(*) FROM timetable_entries e WHERE e.upload_id = u.id) AS lectures
                     FROM timetable_uploads u
                     WHERE u.rep_id = ? AND u.term_id = ? AND u.is_current = 1 AND u.status = 'verified' LIMIT 1"
                );
                $stmt->bind_param("ii", $repId, $termId);
                $stmt->execute();
                if ($row = $stmt->get_result()->fetch_assoc()) {
                    $current = [
                        "lectures"   => (int)$row['lectures'],
                        "entered_by_admin" => $row['source'] === 'admin_html',
                        "class_group" => $row['source'] === 'school_group' ? $row['class_group'] : null,
                        "saved_at"   => $row['processed_at'],
                    ];
                }
                // An upload from the last hour that is still being read or waiting to be
                // submitted: the page picks it up again after a reload.
                $stmt = db()->prepare(
                    "SELECT id, status FROM timetable_uploads
                     WHERE rep_id = ? AND term_id = ? AND source = 'rep_screenshot' AND status IN ('processing','extracted')
                       AND uploaded_at > UTC_TIMESTAMP() - INTERVAL 1 HOUR
                     ORDER BY id DESC LIMIT 1"
                );
                $stmt->bind_param("ii", $repId, $termId);
                $stmt->execute();
                if ($row = $stmt->get_result()->fetch_assoc()) {
                    $inProgress = ["upload_id" => (int)$row['id'], "status" => $row['status']];
                }
            }
            // The school timetable import: the rep picks a class group instead of uploading.
            $school = null;
            $import = $termId !== null ? school_import($termId) : null;
            if ($import !== null) {
                $school = [
                    "imported_at"     => $import['imported_at'],
                    "groups"          => school_groups($import['id']),
                    "suggested_group" => $current['class_group'] ?? school_suggest_group($repId, $termId, $import['id']),
                    "suggested_from_screenshot" => ($current['class_group'] ?? null) === null,
                ];
                $inProgress = null;
            }
            return [
                "semester"           => $termId !== null,
                "semester_name"      => $semesterName,
                "needs_timetable"    => rep_needs_timetable($repId),
                "returning"          => $onboarded !== null,
                "current"            => $current,
                "in_progress"        => $inProgress,
                "school_timetable"   => $school,
                "uploads_left_today" => max(0, self::UPLOADS_PER_DAY - self::uploadsToday($repId)),
                "max_mb"             => self::MAX_BYTES / (1024 * 1024),
            ];
        }

        // Stores the screenshot and sends it to the reader. Returns the new upload's id.
        public static function upload(int $repId, array $file): int {
            $termId = current_term_id();
            if ($termId === null) {
                throw new TimetableError("There is no active semester yet, so timetables can't be uploaded. Please try again later.", 409);
            }
            self::refuseIfSchool($termId);
            $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
            if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE
                || ($error === UPLOAD_ERR_OK && ($file['size'] ?? 0) > self::MAX_BYTES)) {
                throw new TimetableError("The screenshot is too large. The limit is " . (self::MAX_BYTES / 1048576) . " MB.", 413);
            }
            if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'] ?? '')) {
                throw new TimetableError("Choose a screenshot of your timetable to upload.", 400);
            }
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
            if (!isset(self::MIME_EXT[$mime]) || @getimagesize($file['tmp_name']) === false) {
                throw new TimetableError("Upload a PNG, JPG or WebP image of your timetable.", 415);
            }
            if (self::uploadsToday($repId) >= self::UPLOADS_PER_DAY) {
                throw new TimetableError("You can upload up to " . self::UPLOADS_PER_DAY . " timetable screenshots a day. Please try again tomorrow.", 429);
            }

            $dir = timetable_upload_dir();
            if ($dir === null) {
                throw new TimetableError("The screenshot couldn't be saved on the server. Please try again later.", 500);
            }
            $name = sprintf("rep%d_%s_%s.%s", $repId, gmdate('Ymd-His'), bin2hex(random_bytes(4)), self::MIME_EXT[$mime]);
            if (!move_uploaded_file($file['tmp_name'], "$dir/$name")) {
                error_log("Couldn't store a timetable upload in $dir");
                throw new TimetableError("The screenshot couldn't be saved on the server. Please try again later.", 500);
            }
            $original = mb_substr(basename((string)($file['name'] ?? 'timetable')), 0, 255);
            $size = (int)filesize("$dir/$name");
            $path = "timetables/$name";

            $stmt = db()->prepare(
                "INSERT INTO timetable_uploads (rep_id, term_id, source, file_path, original_name, mime_type, file_size, status)
                 VALUES (?, ?, 'rep_screenshot', ?, ?, ?, ?, 'processing')"
            );
            $stmt->bind_param("iisssi", $repId, $termId, $path, $original, $mime, $size);
            $stmt->execute();
            $uploadId = db()->insert_id;

            try {
                $token = reader_submit("$dir/$name", $original, $mime);
            } catch (ReaderUnavailable | ReaderRefused $e) {
                self::markFailed($uploadId, READER_UNAVAILABLE_MESSAGE);
                throw new TimetableError(READER_UNAVAILABLE_MESSAGE, 503);
            }
            $stmt = db()->prepare("UPDATE timetable_uploads SET reader_job = ? WHERE id = ?");
            $stmt->bind_param("si", $token, $uploadId);
            $stmt->execute();
            return $uploadId;
        }

        /**
         * Where the reading is. "processing" asks the reader; once it's done the rows are
         * stored and come back checked ("extracted"). "failed" has the reason.
         */
        public static function status(int $repId, int $uploadId): array {
            $upload = self::findOwn($repId, $uploadId);

            if ($upload['status'] === 'processing') {
                if (strtotime($upload['uploaded_at'] . ' UTC') < time() - self::READ_TIMEOUT_MINUTES * 60) {
                    self::markFailed($uploadId, "Reading the timetable took too long. Please upload the screenshot again.");
                    return self::status($repId, $uploadId);
                }
                try {
                    $info = reader_check((string)$upload['reader_job']);
                } catch (ReaderUnavailable $e) {
                    self::markFailed($uploadId, READER_UNAVAILABLE_MESSAGE);
                    return self::status($repId, $uploadId);
                }
                switch ($info['status'] ?? 'lost') {
                    case 'queued':
                        return ["status" => "queued", "position" => (int)($info['position'] ?? 0),
                                "estimated_seconds" => isset($info['estimated_seconds']) ? (int)$info['estimated_seconds'] : null];
                    case 'running':
                        return ["status" => "running"];
                    case 'done':
                        $json = json_encode($info['result'] ?? ['timetable' => []]);
                        $stmt = db()->prepare(
                            "UPDATE timetable_uploads SET status = 'extracted', extracted_json = ?, processed_at = UTC_TIMESTAMP()
                             WHERE id = ? AND status = 'processing'"
                        );
                        $stmt->bind_param("si", $json, $uploadId);
                        $stmt->execute();
                        return self::status($repId, $uploadId);
                    case 'error':
                        if (!empty($info['quota'])) {
                            self::markFailed($uploadId, "Today's limit for reading timetables has been reached. Please try again tomorrow.");
                        } else {
                            error_log("Timetable reader couldn't read upload $uploadId: " . ($info['error'] ?? ''));
                            self::markFailed($uploadId, "Your timetable couldn't be read from this image. Make sure it's a clear screenshot of the whole week, then try again.");
                        }
                        return self::status($repId, $uploadId);
                    default: // cancelled, lost (the reader restarted)
                        self::markFailed($uploadId, "Reading the timetable was interrupted. Please upload the screenshot again.");
                        return self::status($repId, $uploadId);
                }
            }

            if ($upload['status'] === 'extracted') {
                $result = json_decode((string)$upload['extracted_json'], true) ?: [];
                $rows = timetable_check_rows(timetable_rows_from_result($result), $repId);
                return [
                    "status"   => "extracted",
                    "rows"     => timetable_public_rows($rows),
                    "warnings" => array_values(array_filter($result['warnings'] ?? [], 'is_string')),
                ];
            }
            if ($upload['status'] === 'failed') {
                return ["status" => "failed", "error" => $upload['error_message'] ?: READER_UNAVAILABLE_MESSAGE];
            }
            return ["status" => $upload['status']]; // verified
        }

        // The rows as the rep edits them, checked again.
        public static function check(int $repId, array $rows): array {
            return timetable_public_rows(timetable_check_rows($rows, $repId));
        }

        // Saves the corrected rows as the rep's timetable; the rep is now onboarded.
        public static function submit(int $repId, int $uploadId, array $rows): array {
            self::findOwn($repId, $uploadId);
            self::refuseIfSchool(current_term_id());
            $summary = timetable_save($uploadId, $repId, timetable_check_rows($rows, $repId), true);
            return $summary + ["redirect" => "/dashboard"];
        }

        /**
         * School timetable mode: the rep's class group (picked from the list or typed; capitals,
         * spaces and punctuation don't matter) becomes their timetable for the semester. Also
         * used to change it. Passed-on lectures that the group also has stay passed on.
         */
        public static function chooseGroup(int $repId, string $name): array {
            $termId = current_term_id();
            $import = $termId !== null ? school_import($termId) : null;
            if ($import === null) {
                throw new TimetableError("There is no school timetable for this semester. Upload a screenshot of your timetable instead.", 409);
            }
            $group = school_find_group($import['id'], $name);
            if ($group === null) {
                throw new TimetableError(trim($name) === ''
                    ? "Enter your class group, e.g. " . (school_groups($import['id'])[0]['name'] ?? '100L-BACOMM') . "."
                    : "There is no class group called \"" . mb_substr(trim($name), 0, 100) . "\" in the school timetable. Check the spelling, or pick it from the list.", 404);
            }
            $conn = db();
            $conn->begin_transaction();
            try {
                $r = school_assign_group($repId, $termId, $group);
                $conn->commit();
            } catch (Throwable $e) {
                $conn->rollback();
                throw $e;
            }
            $stmt = $conn->prepare("CALL sp_rebuild_free_slots(?)");
            $stmt->bind_param("i", $termId);
            $stmt->execute();
            $stmt->close();
            return [
                "class_group"      => $group['name'],
                "saved"            => $r['lectures'],
                "releases_dropped" => $r['releases_dropped'],
                "redirect"         => "/dashboard",
            ];
        }

        // The rep sets aside a read timetable to upload another screenshot, so it isn't resumed.
        public static function discard(int $repId, int $uploadId): array {
            self::findOwn($repId, $uploadId);
            $stmt = db()->prepare(
                "UPDATE timetable_uploads SET status = 'rejected', error_message = 'Set aside by the rep.', processed_at = UTC_TIMESTAMP()
                 WHERE id = ? AND status = 'extracted'"
            );
            $stmt->bind_param("i", $uploadId);
            $stmt->execute();
            return [];
        }

        // ------------------------------------------------------------------

        private static function findOwn(int $repId, int $uploadId): array {
            $stmt = db()->prepare(
                "SELECT id, status, reader_job, extracted_json, error_message, uploaded_at
                 FROM timetable_uploads WHERE id = ? AND rep_id = ? AND source = 'rep_screenshot'"
            );
            $stmt->bind_param("ii", $uploadId, $repId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            if (!$row) {
                throw new TimetableError("That upload wasn't found. Upload the timetable again.", 404);
            }
            return $row;
        }

        private static function refuseIfSchool(?int $termId): void {
            if ($termId !== null && school_import($termId) !== null) {
                throw new TimetableError("The school's timetable has been imported for this semester, so there's nothing to upload: choose your class group instead.", 409);
            }
        }

        private static function markFailed(int $uploadId, string $message): void {
            $stmt = db()->prepare(
                "UPDATE timetable_uploads SET status = 'failed', error_message = ?, processed_at = UTC_TIMESTAMP()
                 WHERE id = ? AND status = 'processing'"
            );
            $stmt->bind_param("si", $message, $uploadId);
            $stmt->execute();
        }

        // Uploads that never reached the reader (it was down) don't count.
        private static function uploadsToday(int $repId): int {
            $stmt = db()->prepare(
                "SELECT COUNT(*) AS n FROM timetable_uploads
                 WHERE rep_id = ? AND source = 'rep_screenshot' AND uploaded_at >= UTC_DATE()
                   AND NOT (status = 'failed' AND reader_job IS NULL)"
            );
            $stmt->bind_param("i", $repId);
            $stmt->execute();
            return (int)$stmt->get_result()->fetch_assoc()['n'];
        }
    }
?>
