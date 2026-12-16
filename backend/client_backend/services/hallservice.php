<?php
    require_once __DIR__ . '/../api/halls.php';
    require_once __DIR__ . '/../api/bookings.php';
    require_once __DIR__ . '/../includes/request.php';
    require_once __DIR__ . '/../includes/session.php';

    class HallService{
        // GET /free-halls?day=1..5  (defaults to today; weekends fall back to Monday)
        public static function FreeHalls(){
            require_rep();
            $day = positive_int($_GET['day'] ?? null) ?? today_weekday();
            if ($day > 5) {
                $day = 1;
            }
            try {
                Bookings::expireStale();
                send_json(["success" => true] + Halls::freeHalls($day));
            } catch (Throwable $e) {
                error_log("Free halls request failed: " . $e);
                send_json(["success" => false, "error" => "Something went wrong, please try again."], 500);
            }
        }

        // GET /equipment-types
        public static function EquipmentTypes(){
            require_rep();
            send_json(["success" => true, "equipment_types" => Halls::equipmentTypes()]);
        }
    }
?>
