<?php
    require_once __DIR__ . '/router.php';
    require_once __DIR__ . '/../services/authservice.php';
    require_once __DIR__ . '/../services/bookingservice.php';
    require_once __DIR__ . '/../services/hallservice.php';
    require_once __DIR__ . '/../services/accountservice.php';
    require_once __DIR__ . '/../services/notificationservice.php';
    require_once __DIR__ . '/../services/releaseservice.php';

    // Session
    Router::post('login',  [Auth::class, 'Authservice']);
    Router::post('logout', [Auth::class, 'Logout']);
    Router::get('me',      [Auth::class, 'Me']);

    // Account settings (no account deletion for reps)
    Router::post('update-profile',  [AccountService::class, 'UpdateProfile']);
    Router::post('change-password', [AccountService::class, 'ChangePassword']);

    // Halls and bookings (all require a signed-in rep)
    Router::get('free-halls',          [HallService::class, 'FreeHalls']);
    Router::get('equipment-types',     [HallService::class, 'EquipmentTypes']);
    Router::get('dashboard',           [BookingService::class, 'Dashboard']);
    Router::get('my-bookings',         [BookingService::class, 'MyBookings']);
    Router::post('book',               [BookingService::class, 'Book']);
    Router::post('start-lecture',      [BookingService::class, 'StartLecture']);
    Router::post('cancel-booking',     [BookingService::class, 'Cancel']);
    Router::post('request-equipment',  [BookingService::class, 'RequestEquipment']);
    Router::post('withdraw-equipment', [BookingService::class, 'WithdrawEquipment']);

    // Notifications
    Router::get('notifications',            [NotificationService::class, 'List']);
    Router::post('mark-notifications-read', [NotificationService::class, 'MarkRead']);

    // Pass it on: give up a timetabled lecture that moved, and reclaim it
    Router::get('my-releases',  [ReleaseService::class, 'MyReleases']);
    Router::post('pass-on',     [ReleaseService::class, 'PassOn']);
    Router::post('reclaim',     [ReleaseService::class, 'Reclaim']);

    Router::dispatch();
?>
