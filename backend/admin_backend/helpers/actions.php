<?php
    require_once __DIR__ . '/router.php';
    require_once __DIR__ . '/../services/adminservice.php';
    require_once __DIR__ . '/../services/portalservice.php';

    // Sign-in
    Router::post('admin.signup',[Auth::class,'AdminSignupService']);
    Router::post('admin.login',[Auth::class,'AdminAuthService']);
    Router::post('admin.session',[Auth::class,'SessionService']);
    Router::post('admin.logout',[Auth::class,'LogoutService']);

    // Dashboard (all need a signed-in admin)
    Router::post('meta.options',[Portal::class,'OptionsService']);
    Router::post('overview.summary',[Portal::class,'OverviewService']);
    Router::post('admin.profile',[Portal::class,'ProfileService']);
    Router::post('admin.profile.update',[Portal::class,'ProfileUpdateService']);
    Router::post('reps.list',[Portal::class,'RepsListService']);
    Router::post('reps.create',[Portal::class,'RepsCreateService']);
    Router::post('reps.update',[Portal::class,'RepsUpdateService']);
    Router::post('reps.suspend',[Portal::class,'RepsSuspendService']);
    Router::post('reps.reinstate',[Portal::class,'RepsReinstateService']);
    Router::post('reps.delete',[Portal::class,'RepsDeleteService']);
    Router::post('timetable.today',[Portal::class,'TimetableTodayService']);
    Router::post('bookings.revoke',[Portal::class,'BookingsRevokeService']);
    Router::post('bookings.history',[Portal::class,'BookingsHistoryService']);
    Router::post('terms.list',[Portal::class,'TermsListService']);
    Router::post('terms.create',[Portal::class,'TermsCreateService']);
    Router::post('terms.update',[Portal::class,'TermsUpdateService']);
    Router::post('terms.set_current',[Portal::class,'TermsSetCurrentService']);
    Router::post('terms.delete',[Portal::class,'TermsDeleteService']);
    Router::post('freehalls.calculate',[Portal::class,'FreeHallsCalculateService']);
    Router::post('school.preview',[Portal::class,'SchoolPreviewService']);
    Router::post('school.save',[Portal::class,'SchoolSaveService']);
    Router::post('halls.list',[Portal::class,'HallsListService']);
    Router::post('blocks.create',[Portal::class,'BlocksCreateService']);
    Router::post('blocks.update',[Portal::class,'BlocksUpdateService']);
    Router::post('blocks.delete',[Portal::class,'BlocksDeleteService']);
    Router::post('halls.create',[Portal::class,'HallsCreateService']);
    Router::post('halls.update',[Portal::class,'HallsUpdateService']);
    Router::post('halls.delete',[Portal::class,'HallsDeleteService']);
    Router::post('floors.create',[Portal::class,'FloorsCreateService']);
    Router::post('floors.update',[Portal::class,'FloorsUpdateService']);
    Router::post('floors.delete',[Portal::class,'FloorsDeleteService']);
    Router::post('halls.link',[Portal::class,'HallsLinkService']);

    Router::dispatch();
?>
