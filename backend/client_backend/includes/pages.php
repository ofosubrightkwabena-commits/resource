<?php
    require_once 'includes/router.php';
    require_once 'services/authservice.php';

    Router::post('login',[Auth::class,'Authservice']);
    Router::dispatch();
?>