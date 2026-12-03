<?php
session_start();

if(!isset($_SESSION['formToken'])) {
    $_SESSION['formToken']=bin2hex(random_bytes(32));
}
$account=filter_input(INPUT_GET, 'account')==='venue' ? 'venue' : 'player';
$error='';
if(($_SERVER['REQUEST_METHOD'] ?? '')==='POST') {
    $account=filter_input(INPUT_POST, 'account')==='venue' ? 'venue' : 'player';
    $role=$account==='venue' ? 'VENUE_MANAGER' : 'PLAYER';
    $token=filter_input(INPUT_POST, 'formToken');
    $name=trim((string)filter_input(INPUT_POST, 'fullName'));
    $email=trim((string)filter_input(INPUT_POST, 'email'));
    $phone=trim((string)filter_input(INPUT_POST, 'phone'));
    $password=(string)filter_input(INPUT_POST, 'password');
    $skill=(string)filter_input(INPUT_POST, 'skillLevel');
    $location=trim((string)filter_input(INPUT_POST, 'preferredLocation'));
    $preferredTime=(string)filter_input(INPUT_POST, 'preferredPlayTime');
    $venueName=trim((string)filter_input(INPUT_POST, 'venueName'));
    $address=trim((string)filter_input(INPUT_POST, 'address'));
    $contact=trim((string)filter_input(INPUT_POST, 'contactNumber'));
    $description=trim((string)filter_input(INPUT_POST, 'description'));
    $opening=(string)filter_input(INPUT_POST, 'openingTime');
    $closing=(string)filter_input(INPUT_POST, 'closingTime');
    $timePattern='/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/';

    if(!is_string($token) || !hash_equals($_SESSION['formToken'], $token)) {
        $error='Please reload this form and try again.';
    }elseif($name==='' || !filter_var($email, FILTER_VALIDATE_EMAIL) || $phone==='') {
        $error='Enter your name, a valid email, and a phone number.';
    }elseif(strlen($password)<8 || strlen($password)>72 || strpos($password, "\0")!==false) {
        $error='Enter a password with at least 8 characters and at most 72 bytes.';
    }elseif($account==='player' && (!in_array($skill, ['Beginner', 'Intermediate', 'Advanced'], true)
        || $location==='' || !preg_match($timePattern, $preferredTime))) {
        $error='Enter your skill level, preferred location, and preferred play time.';
    }elseif($account==='venue' && ($venueName==='' || $address==='' || $contact===''
        || !preg_match($timePattern, $opening) || !preg_match($timePattern, $closing) || $closing<=$opening)) {
        $error='Enter the venue details and same-day operating hours.';
    }

    if($error==='') {
        $serverName='LAPTOP-IRQ0IHOT\SQLEXPRESS';
        $connectionOptions=["Database"=>"DLSU", "Uid"=>"", "PWD"=>"", "ReturnDatesAsStrings"=>true];
        $conn=sqlsrv_connect($serverName, $connectionOptions);
        if($conn===false) {
            die("Database connection failed.");
        }
        if(!sqlsrv_begin_transaction($conn)) {
            $error='Registration could not start. Please try again.';
        }else{
            //Protect the email check until both records are saved
            $sqlEmail="SELECT userID FROM Users WITH (UPDLOCK, HOLDLOCK) WHERE email=?";
            $emailLookupQueryValues=[$email];
            $resultEmail=sqlsrv_query($conn, $sqlEmail, $emailLookupQueryValues);
            $existing=$resultEmail===false ? false : sqlsrv_fetch_array($resultEmail, SQLSRV_FETCH_ASSOC);
            if($resultEmail!==false) {
                sqlsrv_free_stmt($resultEmail);
            }

            if($existing===false) {
                $error='Email could not be checked.';
            }elseif($existing) {
                $error='That email address is already registered.';
            }else{
                $passwordHash=password_hash($password, PASSWORD_DEFAULT);
                $sqlUser="INSERT INTO Users (fullName, email, passwordHash, phone, role)
                    OUTPUT INSERTED.userID VALUES (?, ?, ?, ?, ?)";
                $userQueryValues=[$name, $email, $passwordHash, $phone, $role];
                $resultUser=sqlsrv_query($conn, $sqlUser, $userQueryValues);
                $user=$resultUser===false ? false : sqlsrv_fetch_array($resultUser, SQLSRV_FETCH_ASSOC);
                if(!$user) {
                    $error='The account could not be created.';
                    foreach(sqlsrv_errors(SQLSRV_ERR_ERRORS) ?? [] as $sqlError) {
                        if(in_array($sqlError['code'], [2601, 2627], true)) {
                            $error='That email address is already registered.';
                        }
                    }
                }
                if($resultUser!==false) {
                    sqlsrv_free_stmt($resultUser);
                }

                if($user) {
                    if($account==='player') {
                        $sqlDetails="INSERT INTO Players (userID, skillLevel, preferredLocation, preferredPlayTime)
                            VALUES (?, ?, ?, ?)";
                        $detailsQueryValues=[$user['userID'], $skill, $location, $preferredTime];
                    }else{
                        $sqlDetails="INSERT INTO Venues (managerUserID, venueName, address, contactNumber, description, openingTime, closingTime)
                            VALUES (?, ?, ?, ?, ?, ?, ?)";
                        $detailsQueryValues=[$user['userID'], $venueName, $address, $contact, $description, $opening, $closing];
                    }
                    $resultDetails=sqlsrv_query($conn, $sqlDetails, $detailsQueryValues);
                    if($resultDetails!==false && sqlsrv_rows_affected($resultDetails)===1 && sqlsrv_commit($conn)) {
                        header("Location: ../all-pickle/login.php?msg=registered");
                        exit();
                    }
                    $error='Registration could not be saved. Please try again.';
                }
            }
            sqlsrv_rollback($conn);
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><title>Register</title>    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="../style.css?v=final-polish">
</head>
<body class="ap">
<header class="ap-top">
    <div class="ap-shell ap-top-inner">
        <a class="ap-brand" href="../all-pickle/brand.php">ALL PICKLE</a>
        <nav class="ap-nav" aria-label="Page navigation"><a href="../all-pickle/login.php">Login</a> <a href="../all-pickle/courts.php">Browse Courts</a></nav>
        <?php require __DIR__.'/../all-pickle/logout-form.php'; ?>
        
    </div>
</header>
<main class="ap-shell ap-main ap-auth">
<h1><?= $account==='venue' ? 'Register Your Venue' : 'Register as a Player' ?></h1>
    <nav class="ap-inline" aria-label="Registration type"><a href="?account=player">Player Registration</a> <a href="?account=venue">Venue Manager Registration</a></nav>
    <?php if($error!==''): ?><p role="alert"><?= htmlspecialchars($error) ?></p><?php endif; ?>
    <form class="ap-panel ap-form" method="post" action="registration.php">
        <input type="hidden" name="formToken" value="<?= htmlspecialchars($_SESSION['formToken']) ?>">
        <input type="hidden" name="account" value="<?= htmlspecialchars($account) ?>">
        <fieldset><legend>Account details</legend><div class="ap-fields">
        <p><label>Full Name <input name="fullName" required value="<?= htmlspecialchars($name ?? '') ?>"></label></p>
        <p><label>Email <input type="email" name="email" required value="<?= htmlspecialchars($email ?? '') ?>"></label></p>
        <p><label>Phone <input type="tel" name="phone" required value="<?= htmlspecialchars($phone ?? '') ?>"></label></p>
        <p><label>Password <input type="password" name="password" minlength="8" required></label></p>
        </div></fieldset>
        <?php if($account==='player'): ?>
            <fieldset><legend>Player profile</legend><div class="ap-fields">
            <p><label>Skill Level <select name="skillLevel">
                <?php foreach(['Beginner', 'Intermediate', 'Advanced'] as $option): ?>
                    <option value="<?= htmlspecialchars($option) ?>" <?= ($skill ?? '')===$option ? 'selected' : '' ?>><?= htmlspecialchars($option) ?></option>
                <?php endforeach; ?>
            </select></label></p>
            <p><label>Preferred Location <input name="preferredLocation" required value="<?= htmlspecialchars($location ?? '') ?>"></label></p>
            <p><label>Preferred Play Time <input type="time" name="preferredPlayTime" required value="<?= htmlspecialchars($preferredTime ?? '') ?>"></label></p>
            </div></fieldset>
        <?php else: ?>
            <fieldset><legend>Venue details</legend><div class="ap-fields">
            <p><label>Venue Name <input name="venueName" required value="<?= htmlspecialchars($venueName ?? '') ?>"></label></p>
            <p><label>Address <input name="address" required value="<?= htmlspecialchars($address ?? '') ?>"></label></p>
            <p><label>Venue Contact <input type="tel" name="contactNumber" required value="<?= htmlspecialchars($contact ?? '') ?>"></label></p>
            <p><label>Description <textarea name="description"><?= htmlspecialchars($description ?? '') ?></textarea></label></p>
            </div></fieldset>
            <fieldset><legend>Operating hours</legend><div class="ap-fields">
            <label>Opening Time <input type="time" name="openingTime" required value="<?= htmlspecialchars($opening ?? '') ?>"></label>
            <label>Closing Time <input type="time" name="closingTime" required value="<?= htmlspecialchars($closing ?? '') ?>"></label>
            </div></fieldset>
        <?php endif; ?>
        <button>Register</button>
    </form>
</main>
<footer class="ap-footer"><div class="ap-shell">© 2026 ALL PICKLE</div></footer>
</body>
</html>
