<?php
session_start();
require_once __DIR__.'/../all-pickle/court-photo.php';
date_default_timezone_set('Asia/Manila');
if(!isset($_SESSION['userID'])) {
    header("Location: ../all-pickle/login.php");
    exit();
}
if(($_SESSION['role'] ?? '')!=='PLAYER') {
    header("Location: ../managers/manager_dashboard.php");
    exit();
}

$serverName='LAPTOP-IRQ0IHOT\SQLEXPRESS';
$connectionOptions=[
    "Database"=>"DLSU",
    "Uid"=>"",
    "PWD"=>"",
    "ReturnDatesAsStrings"=>true
];
$conn=sqlsrv_connect($serverName, $connectionOptions);
if($conn===false) {
    die("Database connection failed.");
}

$playerID=$_SESSION['userID'];
$now=date('Y-m-d H:i:s');

//Load this player's court bookings
$sqlBookings="SELECT v.venueName, c.courtName, b.courtID, b.bookingDate, b.startTime, b.endTime, b.totalPrice
    FROM CourtBookings AS b INNER JOIN Courts AS c ON c.courtID=b.courtID
    INNER JOIN Venues AS v ON v.venueID=c.venueID
    WHERE b.playerUserID=? ORDER BY b.bookingDate, b.startTime, b.bookingID";
$courtBookingsQueryValues=[$playerID];
$resultBookings=sqlsrv_query($conn, $sqlBookings, $courtBookingsQueryValues);
$courtBookings=['Upcoming'=>[], 'Past'=>[]];
if($resultBookings!==false) {
    while($booking=sqlsrv_fetch_array($resultBookings, SQLSRV_FETCH_ASSOC)) {
        $end=$booking['bookingDate'].' '.substr($booking['endTime'], 0, 8);
        $group=$end>$now ? 'Upcoming' : 'Past';
        $courtBookings[$group][]=$booking;
    }
}

//Load this player's Open Play reservations
$sqlPlays="SELECT v.venueName, c.courtName, o.title, o.sessionDate, o.startTime, o.endTime, o.status,
        p.slotsReserved, o.pricePerPlayer*p.slotsReserved AS amount
    FROM OpenPlayParticipants AS p INNER JOIN OpenPlays AS o ON o.openPlayID=p.openPlayID
    INNER JOIN Courts AS c ON c.courtID=o.courtID INNER JOIN Venues AS v ON v.venueID=c.venueID
    WHERE p.playerUserID=? ORDER BY o.sessionDate, o.startTime, o.openPlayID";
$openPlaysQueryValues=[$playerID];
$resultPlays=sqlsrv_query($conn, $sqlPlays, $openPlaysQueryValues);
$openPlays=['Upcoming'=>[], 'Past'=>[]];
if($resultPlays!==false) {
    while($play=sqlsrv_fetch_array($resultPlays, SQLSRV_FETCH_ASSOC)) {
        $end=$play['sessionDate'].' '.substr($play['endTime'], 0, 8);
        $group=$end>$now ? 'Upcoming' : 'Past';
        $openPlays[$group][]=$play;
    }
}
$msg=filter_input(INPUT_GET, 'msg');
?>
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><title>My Bookings</title>    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="../style.css?v=final-polish">
</head>
<body class="ap">
<header class="ap-top">
    <div class="ap-shell ap-top-inner">
        <a class="ap-brand" href="../all-pickle/brand.php">ALL PICKLE</a>
        <nav class="ap-nav" aria-label="Page navigation"><a href="player_dashboard.php">Player Dashboard</a> <a href="../all-pickle/courts.php">Browse Courts</a> <a href="../all-pickle/open-plays.php">Open Plays</a></nav>
        <?php require __DIR__.'/../all-pickle/logout-form.php'; ?>
        
    </div>
</header>
<main class="ap-shell ap-main">
<h1>My Bookings</h1>
    <?php if($msg==='booked'): ?><p role="status">Court booked successfully.</p><?php endif; ?>
    <?php if($msg==='joined'): ?><p role="status">Open Play joined successfully.</p><?php endif; ?>
    <section>
        <h2>Court Bookings</h2>
        <?php if($resultBookings===false): ?>
            <p role="alert">Court bookings could not be loaded.</p>
        <?php else: ?>
            <?php foreach($courtBookings as $group=>$bookings): ?>
                <h3><?= htmlspecialchars($group) ?></h3>
                <?php if(!$bookings): ?><p>No court bookings.</p><?php else: ?>
                <div class="ap-table-wrap" role="region" aria-label="Scrollable table" tabindex="0"><table>
                <thead><tr><th>Venue</th><th>Court</th><th>Date</th><th>Start</th><th>End</th><th>Total Price</th></tr></thead>
                <tbody>
                <?php foreach($bookings as $booking): ?>
                    <tr>
                        <td><?= htmlspecialchars($booking['venueName']) ?></td>
                        <td><div class="ap-booked-court"><?= htmlspecialchars($booking['courtName']) ?><?php showCourtPhoto((int)$booking['courtID']); ?></div></td>
                        <td><span class="ap-schedule"><?= htmlspecialchars($booking['bookingDate']) ?></span></td>
                        <td><span class="ap-schedule"><?= htmlspecialchars(substr($booking['startTime'], 0, 5)) ?></span></td>
                        <td><span class="ap-schedule"><?= htmlspecialchars(substr($booking['endTime'], 0, 5)) ?></span></td>
                        <td>₱<?= htmlspecialchars(number_format((float)$booking['totalPrice'], 2)) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody></table></div>
                <?php endif; ?>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>
    <section>
        <h2>Open Plays</h2>
        <?php if($resultPlays===false): ?>
            <p role="alert">Open Play reservations could not be loaded.</p>
        <?php else: ?>
            <?php foreach($openPlays as $group=>$plays): ?>
                <h3><?= htmlspecialchars($group) ?></h3>
                <?php if(!$plays): ?><p>No Open Play reservations.</p><?php else: ?>
                <div class="ap-table-wrap" role="region" aria-label="Scrollable table" tabindex="0"><table>
                <thead><tr><th>Venue</th><th>Court</th><th>Open Play</th><th>Date</th><th>Start</th><th>End</th><th>Slots Reserved</th><th>Amount</th><th>Status</th></tr></thead>
                <tbody>
                <?php foreach($plays as $play): ?>
                    <tr>
                        <td><?= htmlspecialchars($play['venueName']) ?></td>
                        <td><?= htmlspecialchars($play['courtName']) ?></td>
                        <td><?= htmlspecialchars($play['title']) ?></td>
                        <td><span class="ap-schedule"><?= htmlspecialchars($play['sessionDate']) ?></span></td>
                        <td><span class="ap-schedule"><?= htmlspecialchars(substr($play['startTime'], 0, 5)) ?></span></td>
                        <td><span class="ap-schedule"><?= htmlspecialchars(substr($play['endTime'], 0, 5)) ?></span></td>
                        <td><?= htmlspecialchars((string)$play['slotsReserved']) ?></td>
                        <td>₱<?= htmlspecialchars(number_format((float)$play['amount'], 2)) ?></td>
                        <td><span class="ap-chip" data-status="<?= htmlspecialchars($play['status']) ?>"><?= htmlspecialchars($play['status']) ?></span></td>
                    </tr>
                <?php endforeach; ?>
                </tbody></table></div>
                <?php endif; ?>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>
</main>
<footer class="ap-footer"><div class="ap-shell">© 2026 ALL PICKLE</div></footer>
</body>
</html>
