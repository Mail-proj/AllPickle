<?php
session_start();
require_once __DIR__.'/court-photo.php';
date_default_timezone_set('Asia/Manila');

$playerID=$_SESSION['userID'] ?? null;
$role=$_SESSION['role'] ?? '';
$isPost=($_SERVER['REQUEST_METHOD'] ?? '')==='POST';
if($isPost && !$playerID) {
    header("Location: login.php");
    exit();
}
if($isPost && $role!=='PLAYER') {
    header("Location: ../managers/manager_dashboard.php");
    exit();
}

$serverName='LAPTOP-IRQ0IHOT\SQLEXPRESS';
$connectionOptions=["Database"=>"DLSU", "Uid"=>"", "PWD"=>"", "ReturnDatesAsStrings"=>true];
$conn=sqlsrv_connect($serverName, $connectionOptions);
if($conn===false) {
    die("Database connection failed.");
}

if(!isset($_SESSION['formToken'])) {
    $_SESSION['formToken']=bin2hex(random_bytes(32));
}
$idOptions=['options'=>['min_range'=>1, 'max_range'=>2147483647]];
$today=date('Y-m-d');
$timeNow=date('H:i:s');
$error='';

//Join an Open Play and reserve seats together
if($isPost) {
    $openPlayID=filter_input(INPUT_POST, 'openPlayID', FILTER_VALIDATE_INT, $idOptions);
    $slots=filter_input(INPUT_POST, 'slotsReserved', FILTER_VALIDATE_INT, $idOptions);
    $token=filter_input(INPUT_POST, 'formToken');

    if(!is_string($token) || !hash_equals($_SESSION['formToken'], $token)) {
        $error='Please reload this page and try again.';
    }elseif(!$openPlayID) {
        $error='Choose a valid Open Play.';
    }elseif(!sqlsrv_begin_transaction($conn)) {
        $error='Joining could not start. Please try again.';
    }else{
        //Keep other join and manager requests from changing this session
        $sqlPlay="SELECT status, sessionDate, endTime, maxPlayers FROM OpenPlays WITH (UPDLOCK) WHERE openPlayID=?";
        $openPlayLookupQueryValues=[$openPlayID];
        $resultPlay=sqlsrv_query($conn, $sqlPlay, $openPlayLookupQueryValues);
        $play=$resultPlay===false ? false : sqlsrv_fetch_array($resultPlay, SQLSRV_FETCH_ASSOC);
        if($resultPlay!==false) {
            sqlsrv_free_stmt($resultPlay);
        }

        if($play===false) {
            $error='The Open Play could not be checked.';
        }elseif(!$play) {
            $error='Open Play not found.';
        }elseif($play['status']!=='ACTIVE') {
            $error='This Open Play is not accepting reservations.';
        }elseif($play['sessionDate'].' '.substr($play['endTime'], 0, 8)<=date('Y-m-d H:i:s')) {
            $error='This Open Play has already passed.';
        }elseif(!$slots) {
            $error='Reserve at least one slot.';
        }else{
            $sqlSeats="SELECT ISNULL(SUM(CAST(slotsReserved AS bigint)), 0) AS seats,
                    COUNT(CASE WHEN playerUserID=? THEN 1 END) AS alreadyJoined
                FROM OpenPlayParticipants WHERE openPlayID=?";
            $seatLookupQueryValues=[$playerID, $openPlayID];
            $resultSeats=sqlsrv_query($conn, $sqlSeats, $seatLookupQueryValues);
            $reserved=$resultSeats===false ? false : sqlsrv_fetch_array($resultSeats, SQLSRV_FETCH_ASSOC);
            if($resultSeats!==false) {
                sqlsrv_free_stmt($resultSeats);
            }
            if(!$reserved) {
                $error='Available seats could not be checked.';
            }elseif($reserved['alreadyJoined']>0) {
                $error='You have already joined this Open Play.';
            }elseif($play['maxPlayers']-$reserved['seats']<=0) {
                $error='This Open Play is full.';
            }elseif($slots>$play['maxPlayers']-$reserved['seats']) {
                $error='There are not enough seats left for that reservation.';
            }
        }

        if($error==='') {
            $sqlJoin="INSERT INTO OpenPlayParticipants (openPlayID, playerUserID, slotsReserved) VALUES (?, ?, ?)";
            $reservationInsertQueryValues=[$openPlayID, $playerID, $slots];
            $resultJoin=sqlsrv_query($conn, $sqlJoin, $reservationInsertQueryValues);
            if($resultJoin!==false && sqlsrv_rows_affected($resultJoin)===1 && sqlsrv_commit($conn)) {
                header("Location: ../players/bookings.php?msg=joined");
                exit();
            }
            $error='The reservation could not be saved. Please try again.';
            foreach(sqlsrv_errors(SQLSRV_ERR_ERRORS) ?? [] as $sqlError) {
                if(in_array($sqlError['code'], [2601, 2627], true)) {
                    $error='You have already joined this Open Play.';
                }
            }
        }

        sqlsrv_rollback($conn);
    }
}

//Browse upcoming published sessions
$search=trim((string)filter_input(INPUT_GET, 'q'));
$searchPattern='%'.$search.'%';
$venue=trim((string)filter_input(INPUT_GET, 'venue'));
$skill=trim((string)filter_input(INPUT_GET, 'skill'));
$joinedCount=$role==='PLAYER' ? 'COUNT(CASE WHEN p.playerUserID=? THEN 1 END)' : '0';
$sqlPlays="SELECT o.openPlayID, o.title, o.description, o.sessionDate, o.startTime, o.endTime, o.skillLevel,
        o.pricePerPlayer, o.status, o.maxPlayers-ISNULL(r.seats, 0) AS seatsLeft, ISNULL(r.alreadyJoined, 0) AS alreadyJoined,
        v.venueName, c.courtName, c.courtID,
        CASE WHEN v.venueName LIKE ? AND o.skillLevel LIKE ?
            AND (o.title LIKE ? OR c.courtName LIKE ? OR v.venueName LIKE ? OR o.skillLevel LIKE ?) THEN 1 ELSE 0 END AS matchesFilters
    FROM OpenPlays AS o INNER JOIN Courts AS c ON c.courtID=o.courtID
    INNER JOIN Venues AS v ON v.venueID=c.venueID
    OUTER APPLY (
        SELECT SUM(CAST(p.slotsReserved AS bigint)) AS seats, $joinedCount AS alreadyJoined
        FROM OpenPlayParticipants AS p WHERE p.openPlayID=o.openPlayID
    ) AS r
    WHERE o.status IN ('ACTIVE', 'FULL') AND (o.sessionDate>? OR (o.sessionDate=? AND o.endTime>?))
    ORDER BY o.sessionDate, o.startTime, o.openPlayID";
$openPlaysQueryValues=['%'.$venue.'%', '%'.$skill.'%', $searchPattern, $searchPattern, $searchPattern, $searchPattern];
if($role==='PLAYER') $openPlaysQueryValues[]=$playerID;
array_push($openPlaysQueryValues,$today,$today,$timeNow);
$resultPlays=sqlsrv_query($conn, $sqlPlays, $openPlaysQueryValues);
$plays=[];
$featuredCourts=[];
if($resultPlays!==false) {
    while($play=sqlsrv_fetch_array($resultPlays, SQLSRV_FETCH_ASSOC)) {
        if($play['matchesFilters']) {
            $plays[]=$play;
        }else{
            continue;
        }
        // Sessions arrive in schedule order, so the first eligible row wins.
        $courtID=(int)$play['courtID'];
        if($play['status']==='ACTIVE' && $play['seatsLeft']>0 && !$play['alreadyJoined']
            && !isset($featuredCourts[$courtID])) {
            $featuredCourts[$courtID]=$play;
        }
    }
    sqlsrv_free_stmt($resultPlays);
}

$rosterID=filter_input(INPUT_GET, 'participants', FILTER_VALIDATE_INT, $idOptions);
$resultRoster=null;
if($role==='PLAYER' && $rosterID) {
    $sqlRoster="SELECT u.fullName, p.slotsReserved FROM OpenPlayParticipants AS p
        INNER JOIN Users AS u ON u.userID=p.playerUserID
        INNER JOIN OpenPlays AS o ON o.openPlayID=p.openPlayID
        WHERE p.openPlayID=? AND o.status IN ('ACTIVE', 'FULL') AND (o.sessionDate>? OR (o.sessionDate=? AND o.endTime>?)) ORDER BY p.joinedAt, p.participantID";
    $rosterQueryValues=[$rosterID, $today, $today, $timeNow];
    $resultRoster=sqlsrv_query($conn, $sqlRoster, $rosterQueryValues);
}
?>
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><title>Open Plays</title>    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="../style.css?v=final-polish">
</head>
<body class="ap">
<header class="ap-top">
    <div class="ap-shell ap-top-inner">
        <a class="ap-brand" href="brand.php">ALL PICKLE</a>
        <nav class="ap-nav" aria-label="Page navigation"><a href="courts.php">Browse Courts</a>
    <?php if($role==='PLAYER'): ?>
        <a href="../players/player_dashboard.php">Player Dashboard</a> <a href="../players/bookings.php">My Bookings</a>
    <?php elseif($role==='VENUE_MANAGER'): ?>
        <a href="../managers/manager_dashboard.php">Manager Dashboard</a>
    <?php else: ?>
        <a href="login.php">Login</a>
    <?php endif; ?></nav>
        <?php require __DIR__.'/../all-pickle/logout-form.php'; ?>
        
    </div>
</header>
<main class="ap-shell ap-main">
<h1>Open Plays</h1>
    <form class="ap-filter ap-search" role="search" method="get" aria-label="Find an Open Play">
        <?php if($venue!==''): ?><input type="hidden" name="venue" value="<?= htmlspecialchars($venue) ?>"><?php endif; ?>
        <?php if($skill!==''): ?><input type="hidden" name="skill" value="<?= htmlspecialchars($skill) ?>"><?php endif; ?>
        <label>Find an Open Play <input type="search" name="q" placeholder="Session, court, venue or skill level" value="<?= htmlspecialchars($search) ?>"></label>
        <button type="submit" class="ap-secondary">Search</button>
        <?php if($search!=='' || $venue!=='' || $skill!==''): ?><a href="open-plays.php">Clear</a><?php endif; ?>
    </form>
    <?php if($error!==''): ?><p role="alert"><?= htmlspecialchars($error) ?></p><?php endif; ?>
    <section class="ap-discover" aria-labelledby="discover-title">
        <h2 id="discover-title">Courts with Available Open Plays</h2>
        <?php if($resultPlays===false): ?>
            <p role="alert">Available Open Play courts could not be loaded.</p>
        <?php elseif(!$featuredCourts): ?>
            <p>No courts have an Open Play you can join right now.</p>
        <?php else: ?>
            <div class="ap-grid">
                <?php foreach($featuredCourts as $session): ?>
                    <article class="ap-card">
                        <?php showCourtPhoto((int)$session['courtID']); ?>
                        <h3><?= htmlspecialchars($session['courtName']) ?></h3>
                        <p><?= htmlspecialchars($session['venueName']) ?></p>
                        <p><strong><?= htmlspecialchars($session['title']) ?></strong><br>
                            <span class="ap-schedule"><?= htmlspecialchars($session['sessionDate'].' · '.substr($session['startTime'], 0, 5).'–'.substr($session['endTime'], 0, 5)) ?></span>
                        </p>
                        <div class="ap-actions">
                            <span class="ap-chip" data-status="ACTIVE"><?= htmlspecialchars($session['seatsLeft'].' seats left') ?></span>
                            <a class="ap-button ap-secondary" href="open-plays.php#session-<?= (int)$session['openPlayID'] ?>">View Session</a>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <?php if($resultPlays===false): ?>
        <p role="alert">Open Plays could not be loaded.</p>
    <?php elseif(!$plays): ?>
        <p class="ap-panel">No upcoming Open Plays match your filters.</p>
    <?php else: ?>
        <div class="ap-grid">
        <?php foreach($plays as $play): ?>
            <?php
            $playID=htmlspecialchars((string)$play['openPlayID']);
            $seats=max(0, (int)$play['seatsLeft']);
            ?>
            <article class="ap-card" id="session-<?= $playID ?>">
                <h2><?= htmlspecialchars($play['title']) ?></h2>
                <p><?= htmlspecialchars($play['description'] ?? '') ?></p>
                <p><?= htmlspecialchars($play['venueName'].' · '.$play['courtName'].' · '.$play['skillLevel']) ?></p>
                <p><span class="ap-schedule"><?= htmlspecialchars($play['sessionDate'].' · '.substr($play['startTime'], 0, 5).'–'.substr($play['endTime'], 0, 5)) ?></span></p>
                <p class="ap-price">₱<?= htmlspecialchars(number_format((float)$play['pricePerPlayer'], 2)) ?> per seat ·
                    <span class="ap-chip" data-status="<?= $seats===0 ? 'FULL' : 'ACTIVE' ?>"><?= $seats===0 ? 'FULL' : htmlspecialchars($seats.' seats left') ?></span></p>
                <?php if($role==='PLAYER'): ?>
                    <p><a href="?participants=<?= $playID ?>&amp;q=<?= rawurlencode($search) ?>&amp;venue=<?= htmlspecialchars(rawurlencode($venue)) ?>&amp;skill=<?= htmlspecialchars(rawurlencode($skill)) ?>#participants">View Participants</a></p>
                    <?php if($play['alreadyJoined']>0): ?>
                        <p>You have already joined.</p>
                    <?php elseif($play['status']==='ACTIVE' && $seats>0): ?>
                        <form class="ap-form" method="post" action="open-plays.php">
                            <input type="hidden" name="formToken" value="<?= htmlspecialchars($_SESSION['formToken']) ?>">
                            <input type="hidden" name="openPlayID" value="<?= $playID ?>">
                            <label>Slots <input type="number" min="1" max="<?= htmlspecialchars((string)$seats) ?>" name="slotsReserved" value="1" required></label>
                            <button>Join Open Play</button>
                        </form>
                    <?php elseif($seats>0): ?>
                        <p>Reservations are closed.</p>
                    <?php endif; ?>
                <?php elseif(!$playerID && $play['status']==='ACTIVE' && $seats>0): ?>
                    <p><a href="login.php">Log in as a player to join</a></p>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php if($resultRoster!==null): ?>
        <h2 id="participants">Participants</h2>
        <?php if($resultRoster===false): ?>
            <p role="alert">Participants could not be loaded.</p>
        <?php else: ?>
            <?php $participant=sqlsrv_fetch_array($resultRoster, SQLSRV_FETCH_ASSOC); ?>
            <?php if(!$participant): ?><p>No participants to show.</p><?php else: ?>
                <ul class="ap-list">
                    <?php do { ?>
                        <li><?= htmlspecialchars($participant['fullName']) ?> · <?= htmlspecialchars((string)$participant['slotsReserved']) ?> slot(s)</li>
                    <?php } while($participant=sqlsrv_fetch_array($resultRoster, SQLSRV_FETCH_ASSOC)); ?>
                </ul>
            <?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>
</main>
<footer class="ap-footer"><div class="ap-shell">© 2026 ALL PICKLE</div></footer>
</body>
</html>
