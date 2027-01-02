<?php
    // Where timetable screenshots are stored, and deleting them after a few months.
    // The lecture rows stay in the database; only the image files go.
    // Shared by both backends. Needs db().

    const TIMETABLE_FILE_KEEP_MONTHS = 3;   // the user's decision

    // backend/uploads/timetables (git-ignored; created by setup.sh, writable by PHP).
    // WIUC_UPLOAD_DIR replaces backend/uploads (used by tests). Returns null if the
    // folder is missing and can't be created.
    function timetable_upload_dir(): ?string {
        $base = getenv('WIUC_UPLOAD_DIR') ?: __DIR__ . '/../uploads';
        $dir = rtrim($base, '/') . '/timetables';
        if (!is_dir($dir) && !@mkdir($dir, 0750, true)) {
            error_log("Timetable upload folder missing and can't be created: $dir (run backend/setup/setup.sh)");
            return null;
        }
        return $dir;
    }

    // Deletes screenshots older than TIMETABLE_FILE_KEEP_MONTHS. Runs at most once a day,
    // on the first rep sign-in or admin bookings request of the day, so it works on any
    // host without cron. It never stops the request it runs in.
    function timetable_files_cleanup_if_due(): void {
        try {
            $conn = db();
            $job = 'timetable_files_cleanup';
            $stmt = $conn->prepare("SELECT last_run_at > UTC_TIMESTAMP() - INTERVAL 1 DAY AS recent FROM app_jobs WHERE name = ?");
            $stmt->bind_param("s", $job);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($row && (int)$row['recent'] === 1) {
                return;
            }
            $stmt = $conn->prepare(
                "INSERT INTO app_jobs (name, last_run_at) VALUES (?, UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE last_run_at = UTC_TIMESTAMP()"
            );
            $stmt->bind_param("s", $job);
            $stmt->execute();
            $stmt->close();

            timetable_files_cleanup();
        } catch (Throwable $e) {
            error_log("Timetable screenshot clean-up failed: " . $e->getMessage());
        }
    }

    // Returns how many files were deleted.
    function timetable_files_cleanup(): int {
        $dir = timetable_upload_dir();
        if ($dir === null) {
            return 0;
        }
        $cutoff = strtotime('-' . TIMETABLE_FILE_KEEP_MONTHS . ' months');
        $deleted = 0;
        foreach (new DirectoryIterator($dir) as $file) {
            if ($file->isFile() && !$file->isDot() && $file->getMTime() < $cutoff) {
                if (@unlink($file->getPathname())) {
                    $deleted++;
                } else {
                    error_log("Couldn't delete old timetable screenshot " . $file->getPathname());
                }
            }
        }

        // Mark the uploads whose file is gone ('' = deleted).
        $months = TIMETABLE_FILE_KEEP_MONTHS;
        $stmt = db()->prepare(
            "UPDATE timetable_uploads SET file_path = ''
             WHERE file_path <> '' AND uploaded_at < UTC_TIMESTAMP() - INTERVAL ? MONTH"
        );
        $stmt->bind_param("i", $months);
        $stmt->execute();
        $stmt->close();
        return $deleted;
    }
?>
