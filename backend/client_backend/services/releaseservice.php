<?php
    require_once __DIR__ . '/../api/releases.php';
    require_once __DIR__ . '/../includes/request.php';
    require_once __DIR__ . '/../includes/session.php';

    class ReleaseService{
        // GET /my-releases
        public static function MyReleases(){
            $repId = require_rep();
            self::run(fn() => ["releases" => Releases::listForRep($repId)]);
        }

        // POST /pass-on  {hall, day, start_time, end_time, course_code, note?}  (all typed by the rep)
        public static function PassOn(){
            $repId = require_rep();
            $body = json_body();
            $hall = optional_text($body['hall'] ?? null, 100);
            $dayText = optional_text($body['day'] ?? null, 20);
            $startText = optional_text($body['start_time'] ?? null, 10);
            $endText = optional_text($body['end_time'] ?? null, 10);
            $courseCode = optional_text($body['course_code'] ?? null, 50);
            $note = optional_text($body['note'] ?? null, 255);

            if ($hall === null || $dayText === null || $startText === null || $endText === null || $courseCode === null) {
                self::fail("Fill in the hall, day, start time, end time and course code of the lecture you're passing on.");
            }
            $day = Releases::parseDay($dayText);
            if ($day === null) {
                self::fail("Enter the day as a weekday name, e.g. Monday.");
            }
            $start = Releases::parseTime($startText);
            $end = Releases::parseTime($endText);
            if ($start === null || $end === null) {
                self::fail("Enter the times as hours and minutes, e.g. 08:00 or 13:30.");
            }
            if ($end <= $start) {
                self::fail("The end time must be after the start time.");
            }

            self::run(fn() => ["release" => Releases::passOn($repId, $hall, $day, $start, $end, $courseCode, $note)], 201);
        }

        // POST /reclaim  {release_id}
        public static function Reclaim(){
            $repId = require_rep();
            $releaseId = positive_int(json_body()['release_id'] ?? null);
            if ($releaseId === null) {
                self::fail("release_id is required.");
            }
            self::run(fn() => Releases::reclaim($repId, $releaseId));
        }

        private static function fail(string $message): void {
            send_json(["success" => false, "error" => $message], 422);
        }

        private static function run(callable $action, int $status = 200): void {
            try {
                send_json(["success" => true] + $action(), $status);
            } catch (BookingError $e) {
                send_json(["success" => false, "error" => $e->getMessage()], $e->status);
            } catch (Throwable $e) {
                error_log("Pass it on request failed: " . $e);
                send_json(["success" => false, "error" => "Something went wrong, please try again."], 500);
            }
        }
    }
?>
