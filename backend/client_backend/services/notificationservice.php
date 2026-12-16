<?php
    require_once __DIR__ . '/../api/notifications.php';
    require_once __DIR__ . '/../api/bookings.php';
    require_once __DIR__ . '/../includes/request.php';
    require_once __DIR__ . '/../includes/session.php';

    class NotificationService{
        // GET /notifications
        public static function List(){
            $repId = require_rep();
            try {
                Bookings::expireStale(); // so "booking released" notices are up to date
                $items = Notifications::listForRep($repId);
                send_json([
                    "success"       => true,
                    "unread_count"  => count(array_filter($items, fn($n) => !$n['is_read'])),
                    "notifications" => $items,
                ]);
            } catch (Throwable $e) {
                error_log("Notifications request failed: " . $e);
                send_json(["success" => false, "error" => "Something went wrong, please try again."], 500);
            }
        }

        // POST /mark-notifications-read  {ids: [1, 2]}  or  {all: true}
        public static function MarkRead(){
            $repId = require_rep();
            $body = json_body();

            if (($body['all'] ?? false) === true) {
                $ids = null;
            } elseif (isset($body['ids']) && is_array($body['ids']) && count($body['ids']) <= 500) {
                $ids = [];
                foreach ($body['ids'] as $id) {
                    $id = positive_int($id);
                    if ($id === null) {
                        send_json(["success" => false, "error" => "ids must be positive integers."], 422);
                    }
                    $ids[] = $id;
                }
                $ids = array_values(array_unique($ids));
            } else {
                send_json(["success" => false, "error" => "Send {\"ids\": [...]} or {\"all\": true}."], 422);
            }

            try {
                send_json(["success" => true, "updated" => Notifications::markRead($repId, $ids)]);
            } catch (Throwable $e) {
                error_log("Mark notifications read failed: " . $e);
                send_json(["success" => false, "error" => "Something went wrong, please try again."], 500);
            }
        }
    }
?>
