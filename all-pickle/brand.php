<?php

session_start();
header('Cache-Control: no-store');

$destination='../home2.html';
if(isset($_SESSION['userID'])) {
    if(($_SESSION['role'] ?? '')==='PLAYER') {
        $destination='../players/player_dashboard.php';
    }elseif(($_SESSION['role'] ?? '')==='VENUE_MANAGER') {
        $destination='../managers/manager_dashboard.php';
    }
}

header('Location: '.$destination, true, 302);
exit;
