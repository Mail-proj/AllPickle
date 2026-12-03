<?php

//Start PHP session
session_start();


//If user isn't logged in, redirect to login page
if(!isset($_SESSION['userID'])) {
    header("Location: ../all-pickle/login.php");
    exit();
}

//If not player, redirects to manager dashboard
if(($_SESSION['role'] ?? '')!=='PLAYER') {
    header("Location: ../managers/manager_dashboard.php");
    exit();
}


//CONNECT DB
$serverName='LAPTOP-IRQ0IHOT\SQLEXPRESS';

$connectionOptions=[
    "Database"=>"DLSU",
    "Uid"=>"",
    "PWD"=>""
];

$conn=sqlsrv_connect($serverName, $connectionOptions);

if($conn==false) {
    die("Database connection failed.");
}

require_once __DIR__.'/../all-pickle/court-photo.php';
date_default_timezone_set('Asia/Manila');
$now=date('Y-m-d H:i:s');
$sqlUpdates="SELECT c.courtID,c.courtName,c.status,v.venueName,s.title,
        CONVERT(char(10),s.sessionDate,23) AS sessionDay,CONVERT(char(5),s.startTime,108) AS startAt,
        CONVERT(char(5),s.endTime,108) AS endAt,s.maxPlayers-ISNULL(r.seats,0) AS seatsLeft
    FROM Courts c JOIN Venues v ON v.venueID=c.venueID
    OUTER APPLY (SELECT TOP (1) o.* FROM OpenPlays o WHERE o.courtID=c.courtID
        AND o.status IN ('ACTIVE','FULL') AND (o.sessionDate>? OR (o.sessionDate=? AND o.endTime>?))
        ORDER BY o.sessionDate,o.startTime,o.openPlayID) s
    OUTER APPLY (SELECT SUM(CAST(slotsReserved AS bigint)) AS seats FROM OpenPlayParticipants WHERE openPlayID=s.openPlayID) r";
$courtUpdatesQueryValues=[substr($now,0,10),substr($now,0,10),substr($now,11)];

$sqlUpdates.=" ORDER BY CASE WHEN s.openPlayID IS NULL THEN 1 ELSE 0 END,s.sessionDate,s.startTime,c.courtID";
$resultUpdates=sqlsrv_query($conn,$sqlUpdates,$courtUpdatesQueryValues);
$updates=[];
if($resultUpdates!==false) {
    while($update=sqlsrv_fetch_array($resultUpdates,SQLSRV_FETCH_ASSOC)) {
        $updates[]=$update;
    }
}
//Load every upcoming published Open Play, including later sessions on the same court.
$sqlUpcomingPlays="SELECT o.openPlayID,o.title,c.courtName,v.venueName,
        CONVERT(char(10),o.sessionDate,23) AS playDate,
        CONVERT(char(5),o.startTime,108) AS startAt,CONVERT(char(5),o.endTime,108) AS endAt
    FROM OpenPlays o JOIN Courts c ON c.courtID=o.courtID JOIN Venues v ON v.venueID=c.venueID
    WHERE o.status IN ('ACTIVE','FULL') AND (o.sessionDate>? OR (o.sessionDate=? AND o.endTime>?))
    ORDER BY o.sessionDate,o.startTime,o.openPlayID";
$resultUpcomingPlays=sqlsrv_query($conn,$sqlUpcomingPlays,$courtUpdatesQueryValues);
$upcomingPlays=[];
if($resultUpcomingPlays!==false) {
    while($play=sqlsrv_fetch_array($resultUpcomingPlays,SQLSRV_FETCH_ASSOC)) {
        $upcomingPlays[]=$play;
    }
}

//Show reservations for this player that have not ended.
$sqlUpcomingCourts="SELECT c.courtName,v.venueName,
        CONVERT(char(10),b.bookingDate,23) AS reservedDate,
        CONVERT(char(5),b.startTime,108) AS startAt,CONVERT(char(5),b.endTime,108) AS endAt
    FROM CourtBookings b JOIN Courts c ON c.courtID=b.courtID JOIN Venues v ON v.venueID=c.venueID
    WHERE b.playerUserID=? AND (b.bookingDate>? OR (b.bookingDate=? AND b.endTime>?))
    ORDER BY b.bookingDate,b.startTime,b.bookingID";
$upcomingCourtsQueryValues=array_merge([$_SESSION['userID']],$courtUpdatesQueryValues);
$resultUpcomingCourts=sqlsrv_query($conn,$sqlUpcomingCourts,$upcomingCourtsQueryValues);
$upcomingCourts=[];
if($resultUpcomingCourts!==false) {
    while($booking=sqlsrv_fetch_array($resultUpcomingCourts,SQLSRV_FETCH_ASSOC)) {
        $upcomingCourts[]=$booking;
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Player Dashboard</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="../all-pickle/assets/bootstrap-5.2.3/bootstrap.min.css">
    <link rel="stylesheet" href="../style.css?v=final-polish">
    <script defer src="../all-pickle/assets/bootstrap-5.2.3/bootstrap.bundle.min.js"></script>
    <script defer src="../all-pickle/assets/dashboard.js?v=20261203"></script>
</head>
<body class="ap">
<header class="ap-top">
    <div class="ap-shell ap-top-inner">
        <a class="ap-brand" href="../all-pickle/brand.php">ALL PICKLE</a>
        <nav class="ap-nav" aria-label="Page navigation"><a href="../all-pickle/courts.php">Browse Courts</a> <a href="bookings.php">My Bookings</a> <a href="../all-pickle/open-plays.php">Open Plays</a></nav>
        <?php require __DIR__.'/../all-pickle/logout-form.php'; ?>
    </div>
</header>
<main class="ap-shell ap-main">
<h1>Player Dashboard</h1>
<?php if(filter_input(INPUT_GET, 'msg')==='manager-required'): ?>
            <p role="alert">Manage Courts is available to venue managers. Log out first, then sign in with a venue manager account.</p>
        <?php endif; ?>
<div class="ap-player-overview">
<section aria-label="Court updates" class="ap-updates">
    <h2>Court updates</h2>
    <?php if(!$updates): ?>
        <p><?= $resultUpdates===false ? 'Court updates could not be loaded.' : 'No courts to show yet.' ?></p>
    <?php else: ?>
        <div id="court-updates" class="carousel slide ap-dashboard-carousel" data-auto-updates tabindex="0" aria-label="Court status updates" aria-roledescription="carousel">
            <div class="carousel-inner">
                <?php foreach($updates as $index=>$update): ?>
                    <div class="carousel-item <?= $index===0 ? 'active' : '' ?>">
                        <article class="ap-status-slide">
                            <?php showCourtPhoto((int)$update['courtID']); ?>
                            <div>
                                <h3><?= htmlspecialchars($update['courtName']) ?></h3>
                                <p><?= htmlspecialchars($update['venueName']) ?></p>
                                <?php if($update['title']!==null): ?>
                                    <strong><?= htmlspecialchars($update['title']) ?></strong>
                                    <p><span class="ap-schedule"><?= htmlspecialchars($update['sessionDay'].' · '.$update['startAt'].'–'.$update['endAt']) ?></span>
                                    · <?= htmlspecialchars((string)max(0,$update['seatsLeft'])) ?> seats left</p>
                                <?php else: ?>
                                    <p>No upcoming published Open Play.</p>
                                <?php endif; ?>
                                <span class="ap-chip" data-status="<?= htmlspecialchars($update['status']) ?>"><?= htmlspecialchars($update['status']) ?></span>
                                <?php if($update['status']==='AVAILABLE'): ?>
                                    <a class="ap-button" href="../all-pickle/venue.php?courtID=<?= (int)$update['courtID'] ?>">Book this court</a>
                                <?php endif; ?>
                            </div>
                        </article>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php if(count($updates)>1): ?>
                <div class="ap-carousel-tools">
                    <button type="button" class="ap-secondary" data-bs-target="#court-updates" data-bs-slide="prev">Previous</button>
                    <button type="button" class="ap-secondary" data-bs-target="#court-updates" data-bs-slide="next">Next</button>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</section>
<div>
    <section class="ap-panel ap-upcoming" aria-labelledby="upcoming-plays">
        <h2 id="upcoming-plays">Upcoming Open Play Courts</h2>
        <?php if($upcomingPlays): ?>
            <ul>
                <?php foreach($upcomingPlays as $play): ?>
                    <li><strong><a href="../all-pickle/open-plays.php#session-<?= (int)$play['openPlayID'] ?>"><?= htmlspecialchars($play['title']) ?></a></strong><br>
                        <?= htmlspecialchars($play['courtName'].' · '.$play['venueName']) ?><br>
                        <span class="ap-schedule"><?= htmlspecialchars($play['playDate'].' · '.$play['startAt'].'–'.$play['endAt']) ?></span></li>
                <?php endforeach; ?>
            </ul>
        <?php else: ?>
            <p><?= $resultUpcomingPlays===false ? 'Upcoming Open Plays could not be loaded.' : 'No upcoming Open Plays.' ?></p>
        <?php endif; ?>
        <a href="../all-pickle/open-plays.php">Browse Open Plays</a>
    </section>
    <section class="ap-panel ap-upcoming mt-3" aria-labelledby="upcoming-courts">
        <h2 id="upcoming-courts">Upcoming Courts</h2>
        <?php if($upcomingCourts): ?>
            <ul>
                <?php foreach($upcomingCourts as $booking): ?>
                    <li><strong><?= htmlspecialchars($booking['courtName']) ?></strong><br>
                        <?= htmlspecialchars($booking['venueName']) ?><br>
                        <span class="ap-schedule"><?= htmlspecialchars($booking['reservedDate'].' · '.$booking['startAt'].'–'.$booking['endAt']) ?></span></li>
                <?php endforeach; ?>
            </ul>
        <?php else: ?>
            <p><?= $resultUpcomingCourts===false ? 'Your court reservations could not be loaded.' : 'You have no upcoming court reservations.' ?></p>
        <?php endif; ?>
        <div class="ap-inline"><a href="bookings.php">My Bookings</a><a href="../all-pickle/courts.php">Browse Courts</a></div>
    </section>
</div></div>
<p>Welcome, <?= htmlspecialchars($_SESSION['fullName'] ?? '') ?>!</p><div class="ap-grid"><a class="ap-card ap-dashboard-action rounded" href="../all-pickle/courts.php"><h2>Browse Courts</h2><p>Compare courts and choose your booking times.</p></a>
<a class="ap-card ap-dashboard-action rounded" href="bookings.php"><h2>My Bookings</h2><p>Review your bookings and reserved seats.</p></a>
<a class="ap-card ap-dashboard-action rounded" href="../all-pickle/open-plays.php"><h2>Open Plays</h2><p>Find a session and join other players.</p></a>
<a class="ap-card ap-dashboard-action rounded" href="profile.php"><h2>Player Profile</h2><p>View your profile and update your avatar.</p></a></div>
</main>
<footer class="ap-footer"><div class="ap-shell">© 2026 ALL PICKLE</div></footer>
</body>
</html>
