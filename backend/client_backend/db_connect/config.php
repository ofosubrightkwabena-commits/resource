<?php
    $server = "localhost";
    $server_name = "root";
    $server_passcode = "";
    $server_db = "test_db";

    $conn = new mysqli($server,$server_name,$server_passcode,$server_db);
    $retVal = ($conn->connect_error) ? die("Connection: ".$conn->connect_error) : "" ;
    echo $retVal;
?>