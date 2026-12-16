<?php
    require_once __DIR__ . '/../api/bookings.php';
    require_once __DIR__ . '/../api/halls.php';
    require_once __DIR__ . '/../includes/request.php';
    require_once __DIR__ . '/../includes/session.php';

    class BookingService{
        // POST /book  {hall_id, period_id, course_id?, purpose?}
        public static function Book(){
            $repId = require_rep();
            $body = json_body();
            $hallId = positive_int($body['hall_id'] ?? null);
            $periodId = positive_int($body['period_id'] ?? null);
            if ($hallId === null || $periodId === null) {
                send_json(["success" => false, "error" => "hall_id and period_id are required."], 422);
            }
            $courseId = positive_int($body['course_id'] ?? null);
            $purpose = optional_text($body['purpose'] ?? null, 255);

            self::run(fn() => ["booking" => Bookings::create($repId, $hallId, $periodId, $courseId, $purpose)], 201);
        }

        // POST /confirm-booking  {booking_id}
        public static function Confirm(){
            $repId = require_rep();
            $bookingId = self::bookingId();
            self::run(fn() => ["booking" => Bookings::confirm($repId, $bookingId)]);
        }

        // POST /cancel-booking  {booking_id}
        public static function Cancel(){
            $repId = require_rep();
            $bookingId = self::bookingId();
            self::run(fn() => ["booking" => Bookings::cancel($repId, $bookingId)]);
        }

        // GET /my-bookings
        public static function MyBookings(){
            $repId = require_rep();
            self::run(fn() => ["bookings" => Bookings::listForRep($repId)]);
        }

        // GET /dashboard
        public static function Dashboard(){
            $repId = require_rep();
            self::run(fn() => ["dashboard" => Bookings::dashboard($repId, Halls::vacantNow())]);
        }

        // POST /request-equipment  {booking_id, type_id, quantity?, notes?}
        public static function RequestEquipment(){
            $repId = require_rep();
            $body = json_body();
            $bookingId = self::bookingId();
            $typeId = positive_int($body['type_id'] ?? null);
            if ($typeId === null) {
                send_json(["success" => false, "error" => "type_id is required."], 422);
            }
            $quantity = positive_int($body['quantity'] ?? 1) ?? 0;
            $notes = optional_text($body['notes'] ?? null, 255);

            self::run(fn() => ["request" => Bookings::requestEquipment($repId, $bookingId, $typeId, $quantity, $notes)], 201);
        }

        // ------------------------------------------------------------------

        private static function bookingId(): int {
            $bookingId = positive_int(json_body()['booking_id'] ?? null);
            if ($bookingId === null) {
                send_json(["success" => false, "error" => "booking_id is required."], 422);
            }
            return $bookingId;
        }

        // Releases stale bookings, runs the action, and turns rule errors into JSON.
        private static function run(callable $action, int $status = 200): void {
            try {
                Bookings::expireStale();
                send_json(["success" => true] + $action(), $status);
            } catch (BookingError $e) {
                send_json(["success" => false, "error" => $e->getMessage()], $e->status);
            } catch (Throwable $e) {
                error_log("Booking request failed: " . $e);
                send_json(["success" => false, "error" => "Something went wrong, please try again."], 500);
            }
        }
    }
?>
