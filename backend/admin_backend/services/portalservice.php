<?php
    require_once __DIR__ . '/../helpers/session.php';
    require_once __DIR__ . '/../api/reps.php';
    require_once __DIR__ . '/../api/profile.php';
    require_once __DIR__ . '/../api/bookings.php';
    require_once __DIR__ . '/../api/terms.php';
    require_once __DIR__ . '/../api/halls.php';
    require_once __DIR__ . '/../api/school.php';
    require_once __DIR__ . '/../../shared/accounts.php';

    // Dashboard actions. Every method starts with require_admin(), so only a
    // signed-in admin with a valid session reaches the database code.
    class Portal{
        const MIN_PASSWORD_LENGTH = 12;
        const MAX_PASSWORD_LENGTH = 1024;

        // Lists the frontend needs for its forms and labels (from config/academics.php).
        public static function OptionsService(array $request_body){
            require_admin();
            $a = academics();
            $toList = function(array $items){
                $list = [];
                foreach($items as $code => $item){
                    $list[] = ["code" => (string)$code, "name" => $item['name'], "short" => $item['short'] ?? $item['name']];
                }
                return $list;
            };
            send_json([
                "success" => true,
                "departments" => $toList($a['departments']),
                "cohorts" => $toList($a['cohorts']),
                "rep_email_domain" => rep_email_domain(),
                "rep_min_password_length" => REP_MIN_PASSWORD_LENGTH
            ]);
        }

        public static function OverviewService(array $request_body){
            $admin = require_admin();
            AdminProfile::Overview($admin['id']);
        }

        public static function ProfileService(array $request_body){
            $admin = require_admin();
            AdminProfile::Get($admin['id']);
        }

        public static function ProfileUpdateService(array $request_body){
            $admin = require_admin();
            $fullName = self::text($request_body,'full_name',120,"Full name");
            $staffId = self::text($request_body,'staff_id',40,"Staff ID");
            $current = $request_body['current_password'] ?? '';
            $new = $request_body['new_password'] ?? '';
            if(!is_string($current) || !is_string($new)){
                send_error("The request was not understood.", 400);
            }
            if($new !== ''){
                if(mb_strlen($new) < self::MIN_PASSWORD_LENGTH){
                    send_error("Your new passphrase must be at least ".self::MIN_PASSWORD_LENGTH." characters long.", 422);
                }
                if(strlen($new) > self::MAX_PASSWORD_LENGTH){
                    send_error("That passphrase is too long.", 422);
                }
                if($current === ''){
                    send_error("Enter your current passphrase to set a new one.", 422);
                }
            }
            AdminProfile::Update($admin['id'],$fullName,$staffId,$current,$new);
        }

        public static function RepsListService(array $request_body){
            require_admin();
            $search = $request_body['search'] ?? '';
            $search = is_string($search) ? mb_substr(trim($search),0,100) : '';
            $status = $request_body['status'] ?? 'all';
            if(!in_array($status,['all','pending','active','suspended'],true)){
                $status = 'all';
            }
            $page = (int)($request_body['page'] ?? 1);
            $pageSize = (int)($request_body['page_size'] ?? 10);
            $pageSize = min(max($pageSize,1),CourseReps::PAGE_SIZE_MAX);
            CourseReps::ListReps($search,$status,$page,$pageSize);
        }

        public static function RepsCreateService(array $request_body){
            $admin = require_admin();
            CourseReps::Create(self::repInput($request_body,true),$admin['id']);
        }

        public static function RepsUpdateService(array $request_body){
            require_admin();
            CourseReps::Update(self::id($request_body),self::repInput($request_body,false));
        }

        public static function RepsSuspendService(array $request_body){
            require_admin();
            $reason = self::text($request_body,'reason',255,"Reason");
            CourseReps::Suspend(self::id($request_body),$reason === '' ? null : $reason);
        }

        public static function RepsReinstateService(array $request_body){
            require_admin();
            CourseReps::Reinstate(self::id($request_body));
        }

        public static function RepsDeleteService(array $request_body){
            require_admin();
            CourseReps::Delete(self::id($request_body));
        }

        public static function TimetableTodayService(array $request_body){
            require_admin();
            Bookings::Today();
        }

        public static function BookingsRevokeService(array $request_body){
            $admin = require_admin();
            Bookings::Revoke(self::id($request_body),$admin['id']);
        }

        public static function BookingsHistoryService(array $request_body){
            require_admin();
            $from = self::date($request_body,'from');
            $to = self::date($request_body,'to');
            $outcome = $request_body['outcome'] ?? 'all';
            if(!in_array($outcome,['all','completed','no_show','revoked','cancelled'],true)){
                $outcome = 'all';
            }
            $search = $request_body['search'] ?? '';
            $search = is_string($search) ? mb_substr(trim($search),0,100) : '';
            Bookings::History($from,$to,$outcome,$search,(int)($request_body['page'] ?? 1));
        }

        // ---------- Semesters ----------
        public static function TermsListService(array $request_body){
            require_admin();
            Terms::ListTerms();
        }

        public static function TermsCreateService(array $request_body){
            require_admin();
            [$name, $start, $end] = self::termInput($request_body);
            Terms::Create($name, $start, $end);
        }

        public static function TermsUpdateService(array $request_body){
            require_admin();
            [$name, $start, $end] = self::termInput($request_body);
            Terms::Update(self::id($request_body), $name, $start, $end);
        }

        public static function TermsSetCurrentService(array $request_body){
            require_admin();
            Terms::SetCurrent(self::id($request_body));
        }

        public static function FreeHallsCalculateService(array $request_body){
            require_admin();
            Terms::CalculateFreeHalls();
        }

        // "Import school timetable" (Overview page): read the file, then save it.
        public static function SchoolPreviewService(array $request_body){
            $admin = require_admin();
            $html = $request_body['html'] ?? null;
            if(!is_string($html) || trim($html) === ''){
                send_error("Choose the school's timetable file (.html) to import.", 422);
            }
            $name = is_string($request_body['name'] ?? null) ? $request_body['name'] : '';
            School::Preview($admin, $html, $name);
        }

        public static function SchoolSaveService(array $request_body){
            $admin = require_admin();
            School::Save($admin, self::id($request_body, 'upload_id'));
        }

        public static function TermsDeleteService(array $request_body){
            require_admin();
            Terms::Delete(self::id($request_body));
        }

        // Halls page: blocks and halls with their Restricted switches.
        public static function HallsListService(array $request_body){
            require_admin();
            Places::ListAll();
        }

        public static function BlocksCreateService(array $request_body){
            require_admin();
            [$name, $restricted, $note] = self::placeInput($request_body, "Block name");
            Places::CreateBlock($name, $restricted, $note);
        }

        public static function BlocksUpdateService(array $request_body){
            require_admin();
            [$name, $restricted, $note] = self::placeInput($request_body, "Block name");
            Places::UpdateBlock(self::id($request_body), $name, $restricted, $note);
        }

        public static function BlocksDeleteService(array $request_body){
            require_admin();
            Places::DeleteBlock(self::id($request_body));
        }

        public static function HallsCreateService(array $request_body){
            require_admin();
            [$name, $restricted, $note] = self::placeInput($request_body, "Hall name");
            Places::CreateHall(self::id($request_body, 'block_id'), self::optionalId($request_body, 'floor_id'), $name, $restricted, $note);
        }

        public static function HallsUpdateService(array $request_body){
            require_admin();
            [$name, $restricted, $note] = self::placeInput($request_body, "Hall name");
            Places::UpdateHall(self::id($request_body), self::id($request_body, 'block_id'), self::optionalId($request_body, 'floor_id'), $name, $restricted, $note);
        }

        public static function HallsDeleteService(array $request_body){
            require_admin();
            Places::DeleteHall(self::id($request_body));
        }

        public static function FloorsCreateService(array $request_body){
            require_admin();
            [$name, $restricted, $note] = self::placeInput($request_body, "Floor name");
            Places::CreateFloor(self::id($request_body, 'block_id'), $name, $restricted, $note);
        }

        public static function FloorsUpdateService(array $request_body){
            require_admin();
            [$name, $restricted, $note] = self::placeInput($request_body, "Floor name");
            Places::UpdateFloor(self::id($request_body), $name, $restricted, $note);
        }

        public static function FloorsDeleteService(array $request_body){
            require_admin();
            Places::DeleteFloor(self::id($request_body));
        }

        public static function HallsLinkService(array $request_body){
            require_admin();
            $blockKey = $request_body['block_key'] ?? '';
            $hallKey = $request_body['hall_key'] ?? '';
            if(!is_string($blockKey) || !is_string($hallKey) || !preg_match('/^[A-Z0-9]{0,100}$/',$blockKey) || !preg_match('/^[A-Z0-9]{1,100}$/',$hallKey)){
                send_error("The request was not understood.", 400);
            }
            Places::LinkUnmatched($blockKey, $hallKey, self::id($request_body, 'hall_id'));
        }

        // Block, floor or hall form: name (stored in capitals), Restricted switch, optional note.
        private static function placeInput(array $body, string $label): array{
            $name = place_name(self::text($body,'name',100,$label)); // '' is refused by Places
            $restricted = ($body['is_restricted'] ?? false) === true;
            $note = self::text($body,'note',255,"Note");
            return [$name, $restricted, $note === '' ? null : $note];
        }

        // Semester form: name, start date, end date (YYYY-MM-DD).
        private static function termInput(array $body): array{
            $name = self::text($body,'name',60,"Semester name");
            if(mb_strlen($name) < 3){
                send_error("Enter the semester's name, e.g. 2026/2027 Semester 2.", 422);
            }
            $start = self::date($body,'start_date');
            $end = self::date($body,'end_date');
            if(!$start || !$end){
                send_error("Enter a valid start date and end date.", 422);
            }
            if($end <= $start){
                send_error("The end date must be after the start date.", 422);
            }
            return [$name, $start, $end];
        }

        // A YYYY-MM-DD date, or null when missing/invalid.
        private static function date(array $body, string $key): ?string{
            $value = $body[$key] ?? '';
            if(!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/',$value)){
                return null;
            }
            [$y,$m,$d] = array_map('intval',explode('-',$value));
            return checkdate($m,$d,$y) ? $value : null;
        }

        // Validates the Add / Edit Rep form. Department and cohort must exist in
        // backend/shared/academics.php. A password is required when adding a rep;
        // when editing, an empty password keeps the current one.
        private static function repInput(array $body, bool $creating): array{
            $a = academics();
            $fullName = self::text($body,'full_name',120,"Full name");
            if(mb_strlen($fullName) < 2){
                send_error("Enter the representative's full name.", 422);
            }

            $studentId = strtoupper(self::text($body,'student_id',30,"Student ID"));
            if(!preg_match('/^[A-Z0-9][A-Z0-9\-\/]{2,29}$/',$studentId)){
                send_error("Enter a valid student ID (letters, numbers and dashes only).", 422);
            }

            $email = strtolower(self::text($body,'email',254,"Email"));
            $suffix = '@'.rep_email_domain();
            if(!filter_var($email,FILTER_VALIDATE_EMAIL) || substr($email,-strlen($suffix)) !== $suffix){
                send_error("Enter the representative's institutional email ending in {$suffix}.", 422);
            }

            $department = self::text($body,'department_code',20,"Department");
            if(!array_key_exists($department,$a['departments'])){
                send_error("Choose a department from the list.", 422);
            }
            $cohort = self::text($body,'cohort_code',20,"Cohort");
            if(!array_key_exists($cohort,$a['cohorts'])){
                send_error("Choose an academic cohort from the list.", 422);
            }

            $password = $body['password'] ?? '';
            if(!is_string($password)){
                send_error("The password is not valid.", 422);
            }
            if($password === ''){
                if($creating){
                    send_error("Set a first password for the representative.", 422);
                }
                $password = null;
            }elseif(($problem = rep_password_problem($password)) !== null){
                send_error($problem, 422);
            }

            return [
                'full_name' => $fullName,
                'student_id' => $studentId,
                'email' => $email,
                'department_code' => $department,
                'cohort_code' => $cohort,
                'password' => $password,
            ];
        }

        // An id, or null when missing/null/"" (e.g. a hall with no floor).
        private static function optionalId(array $body, string $key): ?int{
            $value = $body[$key] ?? null;
            return ($value === null || $value === '') ? null : self::id($body, $key);
        }

        private static function id(array $body, string $key = 'id'): int{
            $id = $body[$key] ?? null;
            if(!is_numeric($id) || (int)$id < 1){
                send_error("The request was not understood.", 400);
            }
            return (int)$id;
        }

        // A trimmed string field, '' when missing.
        private static function text(array $body, string $key, int $max, string $label): string{
            $value = $body[$key] ?? '';
            if(!is_string($value)){
                send_error("{$label} is not valid.", 422);
            }
            $value = trim(preg_replace('/\s+/u',' ',$value));
            if(mb_strlen($value) > $max){
                send_error("{$label} is too long (maximum {$max} characters).", 422);
            }
            return $value;
        }
    }
?>
