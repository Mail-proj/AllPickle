<?php

session_start();

//Accept only the named Manage Courts destination
if(filter_input(INPUT_GET, 'continue')==='manage-courts') {
    if(isset($_SESSION['userID']) && ($_SESSION['role'] ?? '')==='VENUE_MANAGER') {
        unset($_SESSION['manageCourtsAfterLogin']);
        header("Location: ../managers/courts.php");
        exit();
    }
    if(isset($_SESSION['userID']) && ($_SESSION['role'] ?? '')==='PLAYER') {
        unset($_SESSION['manageCourtsAfterLogin']);
        header("Location: ../players/player_dashboard.php?msg=manager-required");
        exit();
    }
    $_SESSION['manageCourtsAfterLogin']=true;
}

$manageCourts=($_SESSION['manageCourtsAfterLogin'] ?? false)===true;
$error='';
if(($_SERVER['REQUEST_METHOD'] ?? '')==='POST') {
    $email=trim((string)filter_input(INPUT_POST, 'email'));
    $password=(string)filter_input(INPUT_POST, 'password');
    $error='Invalid email or password. Please try again.';

    if($email!=='' && $password!=='') {
        $serverName='LAPTOP-IRQ0IHOT\SQLEXPRESS';
        $connectionOptions=["Database"=>"DLSU", "Uid"=>"", "PWD"=>""];
        $conn=sqlsrv_connect($serverName, $connectionOptions);
        if($conn===false) {
            $error='Database request failed. Please try again.';
        }else{
            $sqlUser="SELECT userID, role, fullName, passwordHash FROM Users WHERE email=?";
            $userQueryValues=[$email];
            $resultUser=sqlsrv_query($conn, $sqlUser, $userQueryValues);
            $user=$resultUser===false ? false : sqlsrv_fetch_array($resultUser, SQLSRV_FETCH_ASSOC);

            if($user===false) {
                $error='Database request failed. Please try again.';
            }elseif($user && in_array($user['role'], ['PLAYER', 'VENUE_MANAGER'], true)
                && password_verify($password, $user['passwordHash'])) {
                if(session_regenerate_id(true)) {
                    unset($_SESSION['manageCourtsAfterLogin'], $_SESSION['formToken']);
                    $_SESSION['userID']=$user['userID'];
                    $_SESSION['role']=$user['role'];
                    $_SESSION['fullName']=$user['fullName'];

                    if($user['role']==='VENUE_MANAGER') {
                        $destination=$manageCourts ? '../managers/courts.php' : '../managers/manager_dashboard.php';
                    }else{
                        $destination=$manageCourts ? '../players/player_dashboard.php?msg=manager-required' : '../players/player_dashboard.php';
                    }
                    header("Location: ".$destination);
                    exit();
                }
                $error='Sign-in could not be completed. Please try again.';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Login</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="../style.css?v=final-polish">
</head>
<body class="ap">
<header class="ap-top">
    <div class="ap-shell ap-top-inner">
        <a class="ap-brand" href="brand.php">ALL PICKLE</a>
        <nav class="ap-nav" aria-label="Page navigation"><a href="courts.php">Browse Courts</a> <a href="open-plays.php">Open Plays</a></nav>
        <?php require __DIR__.'/../all-pickle/logout-form.php'; ?>
        
    </div>
</header>
<main class="ap-shell ap-main ap-auth ap-login">
<h1>Login</h1>
    <?php if($manageCourts): ?><p class="ap-notice">Sign in with your venue manager account to register or manage courts.</p><?php endif; ?>
    <?php if($error!==''): ?><p role="alert"><?= htmlspecialchars($error) ?></p><?php endif; ?>
    <?php if(filter_input(INPUT_GET, 'msg')==='registered'): ?><p role="status">Registration complete. You can now log in.</p><?php endif; ?>
    <div class="ap-inline"><a href="../registration/registration.php?account=player">Register as a Player</a> <a href="../registration/registration.php?account=venue">Register Your Venue</a></div>
    <form class="ap-panel ap-form" method="POST" action="login.php">
        <label for="email">Email:</label>
        <input autocomplete="username" type="email" name="email" id="email" required><br><br>

        <label for="password">Password:</label>
        <input autocomplete="current-password" type="password" name="password" id="password" required><br><br>

        <input type="submit" name="login" value="Login">
    </form>
</main>
<footer class="ap-footer"><div class="ap-shell">© 2026 ALL PICKLE</div></footer>
</body>
</html>
