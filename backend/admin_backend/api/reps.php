<?php
    require_once __DIR__ . '/../db/config.php';
    require_once __DIR__ . '/../helpers/json.php';
    require_once __DIR__ . '/bookings.php';

    // Database work for course representatives. Input is already validated by RepService.
    class CourseReps{
        const PAGE_SIZE_MAX = 50;

        // One page of reps plus the counts for the stat cards and filter tabs.
        public static function ListReps(string $search, string $status, int $page, int $pageSize){
            $conn = db();
            $where = [];
            $types = "";
            $params = [];

            if($status !== 'all'){
                $where[] = "status = ?";
                $types .= "s";
                $params[] = $status;
            }

            if($search !== ''){
                $like = '%'.str_replace(['\\','%','_'],['\\\\','\\%','\\_'],$search).'%';
                $parts = ["full_name LIKE ?", "email LIKE ?", "student_id LIKE ?"];
                $types .= "sss";
                array_push($params,$like,$like,$like);

                // Department and cohort names live in config, so match them here
                // and search by their codes.
                foreach(['departments' => 'department_code', 'cohorts' => 'cohort_code'] as $list => $column){
                    $codes = self::codesMatching(academics()[$list],$search);
                    if($codes){
                        $parts[] = "$column IN (".implode(',',array_fill(0,count($codes),'?')).")";
                        $types .= str_repeat("s",count($codes));
                        array_push($params,...$codes);
                    }
                }
                $where[] = "(".implode(" OR ",$parts).")";
            }

            $whereSql = $where ? "WHERE ".implode(" AND ",$where) : "";

            $stmt = $conn->prepare("SELECT COUNT(*) AS n FROM course_reps $whereSql");
            if($types !== ""){ $stmt->bind_param($types,...$params); }
            $stmt->execute();
            $total = (int)$stmt->get_result()->fetch_assoc()['n'];
            $stmt->close();

            $pages = max(1,(int)ceil($total / $pageSize));
            $page = min(max(1,$page),$pages);
            $offset = ($page - 1) * $pageSize;

            // bookings is filled in below from the bookings table (one query for the page).
            $stmt = $conn->prepare(
                "SELECT id, full_name, email, student_id, department_code, cohort_code,
                        status, suspension_reason, suspended_at, first_login_at, created_at,
                        0 AS bookings
                 FROM course_reps $whereSql
                 ORDER BY FIELD(status,'pending','active','suspended'), full_name
                 LIMIT ? OFFSET ?"
            );
            $allTypes = $types."ii";
            $allParams = array_merge($params,[$pageSize,$offset]);
            $stmt->bind_param($allTypes,...$allParams);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();

            $bookingCounts = Bookings::countsForReps(array_map(fn($r) => (int)$r['id'],$rows));
            foreach($rows as &$row){
                $row['bookings'] = $bookingCounts[(int)$row['id']] ?? 0;
            }
            unset($row);

            send_json([
                "success" => true,
                "reps" => array_map([self::class,'present'],$rows),
                "total" => $total,
                "page" => $page,
                "pages" => $pages,
                "page_size" => $pageSize,
                "counts" => self::counts()
            ]);
        }

        // $rep['password'] is the rep's first password, chosen by the admin.
        public static function Create(array $rep, int $adminId){
            $hash = password_hash($rep['password'],PASSWORD_DEFAULT);
            $stmt = db()->prepare(
                "INSERT INTO course_reps (full_name, email, student_id, department_code, cohort_code, password_hash, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?)"
            );
            $stmt->bind_param("ssssssi",$rep['full_name'],$rep['email'],$rep['student_id'],
                $rep['department_code'],$rep['cohort_code'],$hash,$adminId);
            self::runUnique($stmt);
            $id = $stmt->insert_id;
            $stmt->close();
            send_json(["success" => true, "message" => "{$rep['full_name']} has been added. They'll show as Pending until their first sign-in.", "rep" => self::present(self::find($id))]);
        }

        // $rep['password'] is null to keep the current password, or a new one to set.
        public static function Update(int $id, array $rep){
            self::findOrFail($id);
            $stmt = db()->prepare(
                "UPDATE course_reps SET full_name = ?, email = ?, student_id = ?, department_code = ?,
                        cohort_code = ? WHERE id = ?"
            );
            $stmt->bind_param("sssssi",$rep['full_name'],$rep['email'],$rep['student_id'],
                $rep['department_code'],$rep['cohort_code'],$id);
            self::runUnique($stmt);
            $stmt->close();

            $message = "{$rep['full_name']}'s details have been updated.";
            if($rep['password'] !== null){
                $hash = password_hash($rep['password'],PASSWORD_DEFAULT);
                $stmt = db()->prepare("UPDATE course_reps SET password_hash = ? WHERE id = ?");
                $stmt->bind_param("si",$hash,$id);
                $stmt->execute();
                $stmt->close();
                $message = "{$rep['full_name']}'s details and password have been updated. Give them the new password.";
                self::notifyRep($id, 'password_reset', 'Password reset',
                    "An administrator set a new password for your account. If you didn't ask for this, contact the admin.");
            }
            send_json(["success" => true, "message" => $message, "rep" => self::present(self::find($id))]);
        }

        public static function Suspend(int $id, ?string $reason){
            $rep = self::findOrFail($id);
            if($rep['status'] === 'suspended'){
                send_error("{$rep['full_name']} is already suspended.", 409);
            }
            $stmt = db()->prepare("UPDATE course_reps SET status = 'suspended', suspension_reason = ?, suspended_at = NOW() WHERE id = ?");
            $stmt->bind_param("si",$reason,$id);
            $stmt->execute();
            $stmt->close();
            send_json(["success" => true, "message" => "{$rep['full_name']} has been suspended."]);
        }

        // A reinstated rep goes back to Active if they have signed in before, otherwise Pending.
        public static function Reinstate(int $id){
            $rep = self::findOrFail($id);
            if($rep['status'] !== 'suspended'){
                send_error("{$rep['full_name']} is not suspended.", 409);
            }
            $stmt = db()->prepare(
                "UPDATE course_reps SET status = IF(first_login_at IS NULL,'pending','active'),
                        suspension_reason = NULL, suspended_at = NULL WHERE id = ?"
            );
            $stmt->bind_param("i",$id);
            $stmt->execute();
            $stmt->close();
            self::notifyRep($id, 'account_reinstated', 'Access restored',
                "An administrator restored your booking access. You can book lecture halls again.");
            send_json(["success" => true, "message" => "{$rep['full_name']}'s booking access has been reinstated."]);
        }

        // Deleting a rep also deletes their bookings and notifications (ON DELETE
        // CASCADE). Their uploaded timetables are kept (rep_id becomes NULL): the
        // lectures in them still happen, so the halls stay blocked as before.
        public static function Delete(int $id){
            $rep = self::findOrFail($id);
            $stmt = db()->prepare("DELETE FROM course_reps WHERE id = ?");
            $stmt->bind_param("i",$id);
            $stmt->execute();
            $stmt->close();
            send_json(["success" => true, "message" => "{$rep['full_name']}'s account has been deleted."]);
        }

        // A notice in the rep's Notifications page.
        private static function notifyRep(int $repId, string $type, string $title, string $message){
            $stmt = db()->prepare("INSERT INTO notifications (rep_id, type, title, message) VALUES (?, ?, ?, ?)");
            $stmt->bind_param("isss",$repId,$type,$title,$message);
            $stmt->execute();
            $stmt->close();
        }

        public static function counts(): array{
            $counts = ['all' => 0, 'pending' => 0, 'active' => 0, 'suspended' => 0];
            $result = db()->query("SELECT status, COUNT(*) AS n FROM course_reps GROUP BY status");
            foreach($result->fetch_all(MYSQLI_ASSOC) as $row){
                $counts[$row['status']] = (int)$row['n'];
                $counts['all'] += (int)$row['n'];
            }
            return $counts;
        }

        private static function find(int $id){
            $row = self::findRow($id);
            if($row){
                $row['bookings'] = Bookings::countsForReps([$id])[$id] ?? 0;
            }
            return $row;
        }

        private static function findRow(int $id){
            $stmt = db()->prepare(
                "SELECT id, full_name, email, student_id, department_code, cohort_code,
                        status, suspension_reason, suspended_at, first_login_at, created_at, 0 AS bookings
                 FROM course_reps WHERE id = ?"
            );
            $stmt->bind_param("i",$id);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            return $row ?: null;
        }

        private static function findOrFail(int $id){
            $rep = self::find($id);
            if(!$rep){
                send_error("That representative no longer exists. Refresh the list.", 404);
            }
            return $rep;
        }

        // Runs an insert/update and turns duplicate email or student ID into a clear message.
        private static function runUnique(mysqli_stmt $stmt){
            try{
                $stmt->execute();
            }catch(mysqli_sql_exception $e){
                if($e->getCode() === 1062){
                    $field = str_contains($e->getMessage(),'student_id') ? 'student ID' : 'email address';
                    send_error("Another representative already uses this {$field}.", 409);
                }
                throw $e;
            }
        }

        private static function codesMatching(array $list, string $search): array{
            $needle = mb_strtolower($search);
            $codes = [];
            foreach($list as $code => $item){
                if(str_contains(mb_strtolower($item['name']),$needle) || str_contains(mb_strtolower($item['short']),$needle)
                    || mb_strtolower($code) === $needle){
                    $codes[] = (string)$code;
                }
            }
            return $codes;
        }

        // Shape of a rep sent to the frontend.
        private static function present(array $row): array{
            return [
                "id" => (int)$row['id'],
                "full_name" => $row['full_name'],
                "email" => $row['email'],
                "student_id" => $row['student_id'],
                "department_code" => $row['department_code'],
                "cohort_code" => $row['cohort_code'],
                "status" => $row['status'],
                "suspension_reason" => $row['suspension_reason'],
                "suspended_at" => $row['suspended_at'],
                "first_login_at" => $row['first_login_at'],
                "created_at" => $row['created_at'],
                "bookings" => (int)$row['bookings'],
            ];
        }
    }
?>
