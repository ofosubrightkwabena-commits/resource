<?php
    require_once 'helpers/router.php';
    require_once '../services/adminservice.php';

    Router::post('admin.login',[Auth::class,'AdminAuthService']);
    Router::dispatch();
?>