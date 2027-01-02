<?php
    require_once __DIR__ . '/../api/timetables.php';
    require_once __DIR__ . '/../includes/request.php';
    require_once __DIR__ . '/../includes/session.php';

    class TimetableService{
        // GET /timetable-state
        public static function State(){
            $repId = require_rep(onboardingAllowed: true);
            self::run(fn() => Timetables::state($repId));
        }

        // POST /timetable-upload  multipart field "image": one screenshot
        public static function Upload(){
            $repId = require_rep(onboardingAllowed: true);
            self::run(fn() => ["upload_id" => Timetables::upload($repId, $_FILES['image'] ?? [])], 202);
        }

        // GET /timetable-status?upload_id=
        public static function Status(){
            $repId = require_rep(onboardingAllowed: true);
            $uploadId = positive_int($_GET['upload_id'] ?? null);
            if ($uploadId === null) {
                send_json(["success" => false, "error" => "upload_id is required."], 422);
            }
            self::run(fn() => Timetables::status($repId, $uploadId));
        }

        // POST /timetable-check  {rows}
        public static function Check(){
            $repId = require_rep(onboardingAllowed: true);
            $rows = json_body()['rows'] ?? null;
            if (!is_array($rows)) {
                send_json(["success" => false, "error" => "rows is required."], 422);
            }
            self::run(fn() => ["rows" => Timetables::check($repId, $rows)]);
        }

        // POST /timetable-submit  {upload_id, rows}
        public static function Submit(){
            $repId = require_rep(onboardingAllowed: true);
            $body = json_body();
            $uploadId = positive_int($body['upload_id'] ?? null);
            $rows = $body['rows'] ?? null;
            if ($uploadId === null || !is_array($rows)) {
                send_json(["success" => false, "error" => "upload_id and rows are required."], 422);
            }
            self::run(fn() => Timetables::submit($repId, $uploadId, $rows));
        }

        // POST /timetable-discard  {upload_id}
        public static function Discard(){
            $repId = require_rep(onboardingAllowed: true);
            $uploadId = positive_int(json_body()['upload_id'] ?? null);
            if ($uploadId === null) {
                send_json(["success" => false, "error" => "upload_id is required."], 422);
            }
            self::run(fn() => Timetables::discard($repId, $uploadId));
        }

        // POST /timetable-choose-group  {group}: school timetable mode
        public static function ChooseGroup(){
            $repId = require_rep(onboardingAllowed: true);
            $group = json_body()['group'] ?? null;
            if (!is_string($group)) {
                send_json(["success" => false, "error" => "group is required."], 422);
            }
            self::run(fn() => Timetables::chooseGroup($repId, $group));
        }

        private static function run(callable $action, int $status = 200): void {
            try {
                send_json(["success" => true] + $action(), $status);
            } catch (TimetableError $e) {
                send_json(["success" => false, "error" => $e->getMessage()], $e->status);
            } catch (Throwable $e) {
                error_log("Timetable request failed: " . $e);
                send_json(["success" => false, "error" => "Something went wrong, please try again."], 500);
            }
        }
    }
?>
