<?php
    require_once __DIR__ . '/../api/bookings.php';
    require_once __DIR__ . '/../api/halls.php';
    require_once __DIR__ . '/../includes/request.php';
    require_once __DIR__ . '/../includes/session.php';
    require_once __DIR__ . '/../../shared/features.php';

    class BookingService{
        // POST /book  {hall_id, period_id, course_code, course_title, purpose?}
        public static function Book(){
            $repId = require_rep();
            $body = json_body();
            $hallId = positive_int($body['hall_id'] ?? null);
            $periodId = positive_int($body['period_id'] ?? null);
            if ($hallId === null || $periodId === null) {
                send_json(["success" => false, "error" => "hall_id and period_id are required."], 422);
            }
            // The course is required and typed by the rep (shown on the admin timetable).
            $courseCode = optional_text($body['course_code'] ?? null, 100);
            $courseTitle = optional_text($body['course_title'] ?? null, 200);
            if ($courseCode === null || $courseTitle === null) {
                send_json(["success" => false, "error" => "Enter the course code and course title you're booking for."], 422);
            }
            $courseCode = strtoupper(preg_replace('/\s+/', ' ', $courseCode));
            if (mb_strlen($courseCode) > 20 || !preg_match('/^[A-Z0-9][A-Z0-9 \-\/.]*$/', $courseCode)) {
                send_json(["success" => false, "error" => "Enter a valid course code (letters and numbers, e.g. CSC 201)."], 422);
            }
            if (mb_strlen($courseTitle) > 150) {
                send_json(["success" => false, "error" => "The course title is too long (maximum 150 characters)."], 422);
            }
            $purpose = optional_text($body['purpose'] ?? null, 255);

            self::run(fn() => ["booking" => Bookings::create($repId, $hallId, $periodId, $courseCode, $courseTitle, $purpose)], 201);
        }

        // POST /start-lecture  {booking_id}
        public static function StartLecture(){
            $repId = require_rep();
            $bookingId = self::bookingId();
            self::run(fn() => ["booking" => Bookings::start($repId, $bookingId)]);
        }

        // POST /cancel-booking  {booking_id}
        public static function Cancel(){
            $repId = require_rep();
            $bookingId = self::bookingId();
            self::run(fn() => ["booking" => Bookings::cancel($repId, $bookingId)]);
        }

        // GET /my-bookings
        // GET /my-bookings
        public static function MyBookings(){
            $repId = require_rep();
            self::run(fn() => [
                "today"                => today(),
                "max_bookings_per_day" => MAX_BOOKINGS_PER_DAY,
                "equipment_requests_enabled" => EQUIPMENT_REQUESTS_ENABLED,
                "bookings"             => Bookings::listForRep($repId),
            ]);
        }

        // POST /withdraw-equipment  {request_id}
        public static function WithdrawEquipment(){
            $repId = require_rep();
            $requestId = positive_int(json_body()['request_id'] ?? null);
            if ($requestId === null) {
                send_json(["success" => false, "error" => "request_id is required."], 422);
            }
            self::run(function () use ($repId, $requestId) {
                Bookings::withdrawEquipment($repId, $requestId);
                return ["withdrawn" => $requestId];
            });
        }

        // GET /dashboard
        public static function Dashboard(){
            $repId = require_rep();
            self::run(fn() => ["dashboard" => Bookings::dashboard($repId, Halls::vacantNow())]);
        }

        // POST /request-equipment  {booking_id, type_id, quantity?, notes?}
        public static function RequestEquipment(){
            $repId = require_rep();
            if (!EQUIPMENT_REQUESTS_ENABLED) { // backend/shared/features.php
                send_json(["success" => false, "error" => EQUIPMENT_NOT_AVAILABLE_MESSAGE], 503);
            }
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

        // Runs the action and turns rule errors into JSON.
        private static function run(callable $action, int $status = 200): void {
            try {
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
