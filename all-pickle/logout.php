<?php
session_start();
if($_SERVER['REQUEST_METHOD']!=='POST') {
    header('Allow: POST');
    http_response_code(405);
    exit;
}
$token=filter_input(INPUT_POST,'formToken');
if(isset($_SESSION['userID']) && (!is_string($token) || !isset($_SESSION['formToken']) || !hash_equals($_SESSION['formToken'],$token))) {
    http_response_code(403);
    exit('Reload the page and try again.');
}
session_unset();
session_destroy();
header('Location: login.php',true,303);
exit;
