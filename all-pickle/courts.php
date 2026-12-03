<?php
session_start();
require_once __DIR__.'/court-photo.php';
date_default_timezone_set('Asia/Manila');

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

$search=trim((string)filter_input(INPUT_GET, 'q'));
$searchPattern='%'.$search.'%';
$venue=trim((string)filter_input(INPUT_GET, 'venue'));
$address=trim((string)filter_input(INPUT_GET, 'address'));
$type=trim((string)filter_input(INPUT_GET, 'type'));
$sqlCourts="SELECT c.courtID, v.venueName, v.address, c.courtName, c.courtType, c.hourlyRate, c.status
    FROM Courts AS c INNER JOIN Venues AS v ON v.venueID=c.venueID
    WHERE v.venueName LIKE ? AND ISNULL(v.address, '') LIKE ? AND c.courtType LIKE ?
        AND (c.courtName LIKE ? OR v.venueName LIKE ? OR ISNULL(v.address, '') LIKE ? OR c.courtType LIKE ?)
    ORDER BY v.venueName, c.courtName, c.courtID";
$courtListQueryValues=['%'.$venue.'%', '%'.$address.'%', '%'.$type.'%', $searchPattern, $searchPattern, $searchPattern, $searchPattern];
$resultCourts=sqlsrv_query($conn, $sqlCourts, $courtListQueryValues);
?>
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><title>Browse Courts</title>    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="../style.css?v=final-polish">
</head>
<body class="ap">
<header class="ap-top">
    <div class="ap-shell ap-top-inner">
        <a class="ap-brand" href="brand.php">ALL PICKLE</a>
        <nav class="ap-nav" aria-label="Page navigation"><a href="courts.php">All Courts</a>
    <?php if(($_SESSION['role'] ?? '')==='PLAYER'): ?>
        <a href="../players/player_dashboard.php">Player Dashboard</a> <a href="../players/bookings.php">My Bookings</a>
    <?php elseif(($_SESSION['role'] ?? '')==='VENUE_MANAGER'): ?>
        <a href="../managers/manager_dashboard.php">Manager Dashboard</a>
    <?php else: ?>
        <a href="login.php">Login</a>
    <?php endif; ?>
    <a href="open-plays.php">Open Plays</a></nav>
        <?php require __DIR__.'/../all-pickle/logout-form.php'; ?>
        
    </div>
</header>
<main class="ap-shell ap-main">
<h1>Browse Courts</h1>
    <form class="ap-filter ap-search" role="search" method="get" aria-label="Find a court">
        <?php if($venue!==''): ?><input type="hidden" name="venue" value="<?= htmlspecialchars($venue) ?>"><?php endif; ?>
        <?php if($address!==''): ?><input type="hidden" name="address" value="<?= htmlspecialchars($address) ?>"><?php endif; ?>
        <?php if($type!==''): ?><input type="hidden" name="type" value="<?= htmlspecialchars($type) ?>"><?php endif; ?>
        <label>Find a court <input type="search" name="q" placeholder="Court name, venue, location or type" value="<?= htmlspecialchars($search) ?>"></label>
        <button type="submit" class="ap-secondary">Search</button>
        <?php if($search!=='' || $venue!=='' || $address!=='' || $type!==''): ?><a href="courts.php">Clear</a><?php endif; ?>
    </form>
    <?php if($resultCourts===false): ?>
        <p role="alert">Courts could not be loaded.</p>
    <?php else: ?>
        <?php $court=sqlsrv_fetch_array($resultCourts, SQLSRV_FETCH_ASSOC); ?>
        <?php if($court): ?>
            <div class="ap-grid">
                <?php do { ?>
                    <article class="ap-card">
                        <?php showCourtPhoto((int)$court['courtID']); ?>
                        <div><span class="ap-chip" data-status="<?= htmlspecialchars($court['status']) ?>"><?= htmlspecialchars($court['status']) ?></span></div>
                        <h2><?= htmlspecialchars($court['courtName']) ?></h2>
                        <p><?= htmlspecialchars($court['venueName']) ?><br><?= htmlspecialchars($court['address'] ?? '') ?></p>
                        <p><?= htmlspecialchars($court['courtType']) ?></p>
                        <p class="ap-price">₱<?= htmlspecialchars(number_format((float)$court['hourlyRate'], 2)) ?> <span class="ap-quiet">/ hour</span></p>
                        <?php if($court['status']==='AVAILABLE'): ?>
                            <a class="ap-button" href="venue.php?courtID=<?= htmlspecialchars((string)$court['courtID']) ?>">View / Book</a>
                        <?php endif; ?>
                    </article>
                <?php } while($court=sqlsrv_fetch_array($resultCourts, SQLSRV_FETCH_ASSOC)); ?>
            </div>
        <?php else: ?>
            <p class="ap-panel">No courts match your filters.</p>
        <?php endif; ?>
    <?php endif; ?>
</main>
<footer class="ap-footer"><div class="ap-shell">© 2026 ALL PICKLE</div></footer>
</body>
</html>
