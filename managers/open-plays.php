<?php
session_start();
date_default_timezone_set('Asia/Manila');
if(!isset($_SESSION['userID'])) {
    header("Location: ../all-pickle/login.php");
    exit();
}
if(($_SESSION['role'] ?? '')!=='VENUE_MANAGER') {
    header("Location: ../players/player_dashboard.php");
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

if(!isset($_SESSION['formToken'])) {
    $_SESSION['formToken']=bin2hex(random_bytes(32));
}

$managerID=$_SESSION['userID'];
$idOptions=['options'=>['min_range'=>1, 'max_range'=>2147483647]];
$statuses=['DRAFT', 'ACTIVE', 'FULL', 'COMPLETED', 'CANCELLED'];
$messages=['created'=>'Open Play created.', 'updated'=>'Open Play updated.', 'cancelled'=>'Open Play cancelled.', 'deleted'=>'Open Play deleted.'];
$msg=(string)filter_input(INPUT_GET, 'msg');
$error='';
$today=date('Y-m-d');
$action=(string)filter_input(INPUT_POST, 'action');

//Validate fields shared by Create and Edit
if($action==='create' || $action==='edit') {
    $courtID=filter_input(INPUT_POST, 'courtID', FILTER_VALIDATE_INT, $idOptions);
    $title=trim((string)filter_input(INPUT_POST, 'title'));
    $description=trim((string)filter_input(INPUT_POST, 'description'));
    $date=(string)filter_input(INPUT_POST, 'sessionDate');
    $start=(string)filter_input(INPUT_POST, 'startTime');
    $end=(string)filter_input(INPUT_POST, 'endTime');
    $skill=trim((string)filter_input(INPUT_POST, 'skillLevel'));
    $max=filter_input(INPUT_POST, 'maxPlayers', FILTER_VALIDATE_INT, $idOptions);
    $price=(string)filter_input(INPUT_POST, 'pricePerPlayer');
    $status=(string)filter_input(INPUT_POST, 'status');
    $dateParts=[];
    $timePattern='/\A(?:[01][0-9]|2[0-3]):[0-5][0-9](?::[0-5][0-9])?\z/';

    if(!$courtID || $title==='' || $skill==='') {
        $error='Choose a court and enter a title and skill level.';
    }elseif(!preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $date, $dateParts)
        || !checkdate((int)$dateParts[2], (int)$dateParts[3], (int)$dateParts[1])) {
        $error='Enter a valid session date.';
    }elseif(!preg_match($timePattern, $start) || !preg_match($timePattern, $end)) {
        $error='Enter valid start and end times.';
    }else{
        if(strlen($start)===5) $start.=':00';
        if(strlen($end)===5) $end.=':00';
        if($end<=$start) {
            $error='End time must be after start time.';
        }elseif(!$max || !preg_match('/\A[0-9]{1,6}(?:\.[0-9]{1,2})?\z/', $price)) {
            $error='Enter a positive player limit and a valid nonnegative price.';
        }elseif(!in_array($status, $statuses, true)) {
            $error='Choose a valid status.';
        }
    }
}

if($_SERVER['REQUEST_METHOD']==='POST') {
    $submittedToken=filter_input(INPUT_POST, 'formToken');
    if(!is_string($submittedToken) || !hash_equals($_SESSION['formToken'], $submittedToken)) {
        $error='Please reload this page and try again.';
    }
}

// Called inside the write transaction before publishing or moving a session.
function openPlayScheduleError($conn, $managerID, $courtID, $date, $start, $end, $excludeID) {
    $sql="SELECT c.status, CONVERT(char(8),v.openingTime,108) AS opens,
            CONVERT(char(8),v.closingTime,108) AS closes
        FROM Courts c WITH (UPDLOCK,HOLDLOCK)
        JOIN Venues v WITH (HOLDLOCK) ON v.venueID=c.venueID
        WHERE c.courtID=? AND v.managerUserID=?";
    $courtLookupQueryValues=[$courtID,$managerID];
    $stmt=sqlsrv_query($conn,$sql,$courtLookupQueryValues);
    if($stmt===false) return 'Court availability could not be checked.';
    $court=sqlsrv_fetch_array($stmt,SQLSRV_FETCH_ASSOC);
    sqlsrv_free_stmt($stmt);
    if(!$court) return 'Choose a court that belongs to your venue.';
    if($court['status']!=='AVAILABLE') return 'This court is unavailable for Open Play.';
    if(!$court['opens'] || !$court['closes'] || $start<$court['opens'] || $end>$court['closes']) {
        return 'Choose a time within the venue operating hours.';
    }

    $excludeCurrent=$excludeID===null ? "" : " AND openPlayID<>?";
    $sql="SELECT CASE
        WHEN EXISTS (SELECT 1 FROM CourtBookings WITH (HOLDLOCK) WHERE courtID=? AND bookingDate=? AND startTime<? AND endTime>?) THEN 'A court booking overlaps this time.'
        WHEN EXISTS (SELECT 1 FROM BlockedHours WITH (HOLDLOCK) WHERE courtID=? AND blockDate=? AND startTime<? AND endTime>?) THEN 'The court is blocked during this time.'
        WHEN EXISTS (SELECT 1 FROM OpenPlays WITH (HOLDLOCK) WHERE courtID=? AND sessionDate=? AND startTime<? AND endTime>?
            AND status IN ('ACTIVE','FULL')$excludeCurrent) THEN 'Another Open Play overlaps this time.'
        ELSE '' END AS conflict";
    $range=[$courtID,$date,$end,$start];
    $scheduleConflictQueryValues=array_merge($range,$range,$range);
    if($excludeID!==null) $scheduleConflictQueryValues[]=$excludeID;
    $stmt=sqlsrv_query($conn,$sql,$scheduleConflictQueryValues);
    if($stmt===false) return 'Court availability could not be checked.';
    $row=sqlsrv_fetch_array($stmt,SQLSRV_FETCH_ASSOC);
    sqlsrv_free_stmt($stmt);
    return $row ? $row['conflict'] : 'Court availability could not be checked.';
}

if($action==='create' && $error==='') {
    if(!sqlsrv_begin_transaction($conn)) {
        $error='The session could not be created. Please try again.';
    }else{
        if(in_array($status,['ACTIVE','FULL'],true)) {
            $error=openPlayScheduleError($conn,$managerID,$courtID,$date,$start,$end,null);
        }
        if($error==='') {
            $sqlCreate="INSERT INTO OpenPlays
                (courtID,title,description,sessionDate,startTime,endTime,skillLevel,maxPlayers,pricePerPlayer,status)
                SELECT c.courtID,?,?,?,?,?,?,?,?,? FROM Courts c
                JOIN Venues v ON v.venueID=c.venueID WHERE c.courtID=? AND v.managerUserID=?";
            $openPlayInsertQueryValues=[$title,$description,$date,$start,$end,$skill,$max,$price,$status,$courtID,$managerID];
            $resultCreate=sqlsrv_query($conn,$sqlCreate,$openPlayInsertQueryValues);
            if($resultCreate!==false && sqlsrv_rows_affected($resultCreate)===1 && sqlsrv_commit($conn)) {
                header("Location: open-plays.php?msg=created");
                exit;
            }
            $error='Open Play could not be created on this court.';
        }
        sqlsrv_rollback($conn);
    }
}

if(in_array($action, ['edit', 'cancel', 'delete'], true) && $error==='') {
    $openPlayID=filter_input(INPUT_POST, 'openPlayID', FILTER_VALIDATE_INT, $idOptions);
    if(!$openPlayID) {
        $error='Choose a valid Open Play.';
    }elseif(!sqlsrv_begin_transaction($conn)) {
        $error='The change could not start. Please try again.';
    }else{
        if($action==='edit' && in_array($status,['ACTIVE','FULL'],true)) {
            $error=openPlayScheduleError($conn,$managerID,$courtID,$date,$start,$end,$openPlayID);
        }
        //Use the same row lock as player joining
        $sqlOwned="SELECT o.courtID, o.sessionDate, o.startTime, o.endTime, o.pricePerPlayer
            FROM OpenPlays AS o WITH (UPDLOCK)
            INNER JOIN Courts AS c WITH (HOLDLOCK) ON c.courtID=o.courtID
            INNER JOIN Venues AS v WITH (HOLDLOCK) ON v.venueID=c.venueID
            WHERE o.openPlayID=? AND v.managerUserID=?";
        $ownershipQueryValues=[$openPlayID, $managerID];
        $resultOwned=sqlsrv_query($conn, $sqlOwned, $ownershipQueryValues);
        $owned=$resultOwned===false ? false : sqlsrv_fetch_array($resultOwned, SQLSRV_FETCH_ASSOC);
        if($resultOwned!==false) {
            sqlsrv_free_stmt($resultOwned);
        }
        if(!$owned) {
            $error=$owned===false ? 'Ownership could not be checked.' : 'Open Play not found in your venue.';
        }

        //Find the seats and number of participants before editing or deleting
        if($error==='' && $action!=='cancel') {
            $sqlSeats="SELECT COUNT(*) AS participants, ISNULL(SUM(CAST(slotsReserved AS bigint)), 0) AS seats
                FROM OpenPlayParticipants WHERE openPlayID=?";
            $seatLookupQueryValues=[$openPlayID];
            $resultSeats=sqlsrv_query($conn, $sqlSeats, $seatLookupQueryValues);
            $reserved=$resultSeats===false ? false : sqlsrv_fetch_array($resultSeats, SQLSRV_FETCH_ASSOC);
            if($resultSeats!==false) {
                sqlsrv_free_stmt($resultSeats);
            }
            if(!$reserved) {
                $error='Participant reservations could not be checked.';
            }elseif($action==='delete' && $reserved['participants']>0) {
                $error='This Open Play has participants. Cancel it instead.';
            }elseif($action==='edit' && $max<$reserved['seats']) {
                $error='Max players cannot be less than the seats already reserved.';
            }elseif($action==='edit' && $reserved['participants']>0
                && ($courtID!==(int)$owned['courtID'] || $date!==$owned['sessionDate']
                    || $start!==substr($owned['startTime'], 0, 8) || $end!==substr($owned['endTime'], 0, 8)
                    || (float)$price!==(float)$owned['pricePerPlayer'])) {
                $error='Participants have joined. Court, date, times, and price cannot be changed.';
            }
        }

        if($error==='') {
            if($action==='edit' && $reserved['participants']>0) {
                $sqlChange="UPDATE OpenPlays SET title=?, description=?, skillLevel=?, maxPlayers=?, status=? WHERE openPlayID=?";
                $openPlayChangeQueryValues=[$title, $description, $skill, $max, $status, $openPlayID];
                $success='updated';
            }elseif($action==='edit') {
                $sqlChange="UPDATE o SET courtID=c.courtID, title=?, description=?, sessionDate=?, startTime=?,
                        endTime=?, skillLevel=?, maxPlayers=?, pricePerPlayer=?, status=?
                    FROM OpenPlays AS o CROSS JOIN Courts AS c
                    INNER JOIN Venues AS v ON v.venueID=c.venueID
                    WHERE o.openPlayID=? AND c.courtID=? AND v.managerUserID=?";
                $openPlayChangeQueryValues=[$title, $description, $date, $start, $end, $skill, $max, $price, $status, $openPlayID, $courtID, $managerID];
                $success='updated';
            }elseif($action==='cancel') {
                $sqlChange="UPDATE OpenPlays SET status='CANCELLED' WHERE openPlayID=?";
                $openPlayChangeQueryValues=[$openPlayID];
                $success='cancelled';
            }else{
                $sqlChange="DELETE FROM OpenPlays WHERE openPlayID=?
                    AND NOT EXISTS (SELECT 1 FROM OpenPlayParticipants WHERE openPlayID=?)";
                $openPlayChangeQueryValues=[$openPlayID, $openPlayID];
                $success='deleted';
            }
            $resultChange=sqlsrv_query($conn, $sqlChange, $openPlayChangeQueryValues);
            $rowsChange=$resultChange===false ? false : sqlsrv_rows_affected($resultChange);
            if($rowsChange===1 && sqlsrv_commit($conn)) {
                header("Location: open-plays.php?msg=".$success);
                exit();
            }
            $error=$rowsChange===0 ? 'Open Play or court is unavailable for this change.' : 'The change could not be saved.';
        }
        sqlsrv_rollback($conn);
    }
}

//Load only this manager's courts and Open Plays
$sqlCourts="SELECT c.courtID, c.courtName FROM Courts AS c
    INNER JOIN Venues AS v ON v.venueID=c.venueID WHERE v.managerUserID=? ORDER BY c.courtName, c.courtID";
$courtListQueryValues=[$managerID];
$resultCourts=sqlsrv_query($conn, $sqlCourts, $courtListQueryValues);
$courts=[];
if($resultCourts!==false) {
    while($court=sqlsrv_fetch_array($resultCourts, SQLSRV_FETCH_ASSOC)) {
        $courts[]=$court;
    }
}

$sqlPlays="SELECT o.openPlayID, o.courtID, c.courtName, o.title, o.description, o.sessionDate, o.startTime, o.endTime,
        o.skillLevel, o.maxPlayers, o.pricePerPlayer, o.status, ISNULL(r.seats, 0) AS seats
    FROM OpenPlays AS o INNER JOIN Courts AS c ON c.courtID=o.courtID
    INNER JOIN Venues AS v ON v.venueID=c.venueID
    OUTER APPLY (SELECT SUM(CAST(p.slotsReserved AS bigint)) AS seats FROM OpenPlayParticipants AS p WHERE p.openPlayID=o.openPlayID) AS r
    WHERE v.managerUserID=? ORDER BY o.sessionDate, o.startTime, o.openPlayID";
$openPlaysQueryValues=[$managerID];
$resultPlays=sqlsrv_query($conn, $sqlPlays, $openPlaysQueryValues);
$plays=[];
if($resultPlays!==false) {
    while($play=sqlsrv_fetch_array($resultPlays, SQLSRV_FETCH_ASSOC)) {
        $plays[(int)$play['openPlayID']]=$play;
    }
}

$editID=filter_input(INPUT_GET, 'edit', FILTER_VALIDATE_INT, $idOptions);
if($action==='edit' && $error!=='') {
    $editID=filter_input(INPUT_POST, 'openPlayID', FILTER_VALIDATE_INT, $idOptions);
}
$edit=$plays[$editID] ?? null;
$rosterID=filter_input(INPUT_GET, 'participants', FILTER_VALIDATE_INT, $idOptions);
$rosterPlay=$plays[$rosterID] ?? null;
$resultRoster=null;
if($rosterPlay) {
    $sqlRoster="SELECT u.fullName, p.slotsReserved, p.joinedAt
        FROM OpenPlayParticipants AS p INNER JOIN Users AS u ON u.userID=p.playerUserID
        INNER JOIN OpenPlays AS o ON o.openPlayID=p.openPlayID INNER JOIN Courts AS c ON c.courtID=o.courtID
        INNER JOIN Venues AS v ON v.venueID=c.venueID
        WHERE p.openPlayID=? AND v.managerUserID=? ORDER BY p.joinedAt, p.participantID";
    $rosterQueryValues=[$rosterID, $managerID];
    $resultRoster=sqlsrv_query($conn, $sqlRoster, $rosterQueryValues);
}
if($error==='' && ((isset($_GET['edit']) && !$edit) || (isset($_GET['participants']) && !$rosterPlay))) {
    $error='Open Play not found in your venue.';
}
?>
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><title>Manage Open Plays</title>    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="../style.css?v=final-polish">
</head>
<body class="ap">
<header class="ap-top">
    <div class="ap-shell ap-top-inner">
        <a class="ap-brand" href="../all-pickle/brand.php">ALL PICKLE</a>
        <nav class="ap-nav" aria-label="Page navigation"><a href="manager_dashboard.php">Manager Dashboard</a> <a href="courts.php">Manage Courts</a></nav>
        <?php require __DIR__.'/../all-pickle/logout-form.php'; ?>
        
    </div>
</header>
<main class="ap-shell ap-main">
<h1>Manage Open Plays</h1>
    <?php if(isset($messages[$msg])): ?><p role="status"><?= htmlspecialchars($messages[$msg]) ?></p><?php endif; ?>
    <?php $formError=$error!=='' && in_array($action,['create','edit'],true); ?>
    <?php if($error!=='' && !$formError): ?><p role="alert"><?= htmlspecialchars($error) ?></p><?php endif; ?>

    <h2>Open Plays at Your Venue</h2>
    <?php if($resultPlays===false): ?><p role="alert">Open Plays could not be loaded.</p>
    <?php elseif(!$plays): ?><p>No Open Plays yet.</p>
    <?php else: ?>
        <div class="ap-table-wrap" role="region" aria-label="Scrollable table" tabindex="0"><table>
        <thead><tr><th>Title</th><th>Court</th><th>Date</th><th>Time</th><th>Status</th><th>Seats Reserved</th><th>Actions</th></tr></thead>
        <tbody>
        <?php foreach($plays as $play): ?>
            <?php $playID=htmlspecialchars((string)$play['openPlayID']); ?>
            <tr>
                <td><?= htmlspecialchars($play['title']) ?></td><td><?= htmlspecialchars($play['courtName']) ?></td>
                <td><span class="ap-schedule"><?= htmlspecialchars($play['sessionDate']) ?></span></td>
                <td><span class="ap-schedule"><?= htmlspecialchars(substr($play['startTime'], 0, 5).'–'.substr($play['endTime'], 0, 5)) ?></span></td>
                <td><span class="ap-chip" data-status="<?= htmlspecialchars($play['status']) ?>"><?= htmlspecialchars($play['status']) ?></span></td>
                <td><?= htmlspecialchars($play['seats'].' / '.$play['maxPlayers']) ?></td>
                <td>
                    <a href="open-plays.php?edit=<?= $playID ?>#open-play-form">Edit</a>
                    <a href="open-plays.php?participants=<?= $playID ?>#participants">View Participants</a>
                    <form method="post" action="open-plays.php">
                        <input type="hidden" name="formToken" value="<?= htmlspecialchars($_SESSION['formToken']) ?>">
                        <input type="hidden" name="openPlayID" value="<?= $playID ?>">
                        <?php if($play['status']!=='CANCELLED'): ?><button class="ap-secondary" name="action" value="cancel" onclick="return confirm('Cancel this Open Play?');">Cancel</button><?php endif; ?>
                        <button class="ap-danger" name="action" value="delete" onclick="return confirm('Delete this Open Play?');">Delete</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody></table></div>
    <?php endif; ?>

    <?php if($rosterPlay): ?>
        <h2 id="participants">Participants for <?= htmlspecialchars($rosterPlay['title']) ?></h2>
        <?php if($resultRoster===false): ?><p role="alert">Participants could not be loaded.</p>
        <?php else: ?>
        <div class="ap-table-wrap" role="region" aria-label="Scrollable table" tabindex="0"><table>
        <thead><tr><th>Player Name</th><th>Slots Reserved</th><th>Joined At</th></tr></thead>
        <tbody>
        <?php while($player=sqlsrv_fetch_array($resultRoster, SQLSRV_FETCH_ASSOC)): ?>
            <tr><td><?= htmlspecialchars($player['fullName']) ?></td><td><?= htmlspecialchars((string)$player['slotsReserved']) ?></td><td><?= htmlspecialchars((string)$player['joinedAt']) ?></td></tr>
        <?php endwhile; ?>
        </tbody></table></div>
        <?php endif; ?>
    <?php endif; ?>
    <section id="open-play-form" aria-labelledby="open-play-form-title" tabindex="-1">
    <h2 id="open-play-form-title"><?= $edit ? 'Edit Open Play' : 'Create Open Play' ?></h2>
    <?php if($formError): ?><p role="alert"><?= htmlspecialchars($error) ?></p><?php endif; ?>
    <?php if($resultCourts===false): ?>
        <p role="alert">Courts could not be loaded.</p>
    <?php elseif(!$courts): ?>
        <p>Add a court before creating an Open Play.</p>
    <?php else: ?>
        <form class="ap-panel ap-form" method="post" action="open-plays.php#open-play-form">
            <input type="hidden" name="formToken" value="<?= htmlspecialchars($_SESSION['formToken']) ?>">
            <?php if($edit): ?>
                <input type="hidden" name="openPlayID" value="<?= htmlspecialchars((string)$edit['openPlayID']) ?>">
            <?php endif; ?>
            <p><label>Court <select name="courtID" required>
                <?php foreach($courts as $court): ?>
                    <option value="<?= htmlspecialchars((string)$court['courtID']) ?>" <?= $edit && (int)$edit['courtID']===(int)$court['courtID'] ? 'selected' : '' ?>><?= htmlspecialchars($court['courtName']) ?></option>
                <?php endforeach; ?>
            </select></label></p>
            <p><label>Title <input name="title" required value="<?= htmlspecialchars($edit['title'] ?? '') ?>"></label></p>
            <p><label>Description <textarea name="description"><?= htmlspecialchars($edit['description'] ?? '') ?></textarea></label></p>
            <p><label>Session Date <input type="date" name="sessionDate" required value="<?= htmlspecialchars($edit['sessionDate'] ?? $today) ?>"></label></p>
            <p><label>Start Time <input type="time" step="1" name="startTime" required value="<?= htmlspecialchars(substr($edit['startTime'] ?? '', 0, 8)) ?>"></label>
            <label>End Time <input type="time" step="1" name="endTime" required value="<?= htmlspecialchars(substr($edit['endTime'] ?? '', 0, 8)) ?>"></label></p>
            <p><label>Skill Level <input name="skillLevel" list="skills" required value="<?= htmlspecialchars($edit['skillLevel'] ?? 'All Levels') ?>"></label>
            <datalist id="skills"><option value="All Levels"><option value="Beginner"><option value="Intermediate"><option value="Advanced"></datalist></p>
            <p><label>Max Players <input type="number" name="maxPlayers" min="1" required value="<?= htmlspecialchars((string)($edit['maxPlayers'] ?? '')) ?>"></label>
            <label>Price per Player <input type="number" name="pricePerPlayer" min="0" step="0.01" required value="<?= htmlspecialchars((string)($edit['pricePerPlayer'] ?? '')) ?>"></label></p>
            <p><label>Status <select name="status">
                <?php foreach($statuses as $statusOption): ?>
                    <option value="<?= htmlspecialchars($statusOption) ?>" <?= ($edit['status'] ?? 'DRAFT')===$statusOption ? 'selected' : '' ?>><?= htmlspecialchars($statusOption) ?></option>
                <?php endforeach; ?>
            </select></label></p>
            <button name="action" value="<?= $edit ? 'edit' : 'create' ?>"><?= $edit ? 'Save Changes' : 'Create Open Play' ?></button>
            <?php if($edit): ?><a href="open-plays.php">Close Edit Form</a><?php endif; ?>
        </form>
    <?php endif; ?>
    </section>
</main>
<footer class="ap-footer"><div class="ap-shell">© 2026 ALL PICKLE</div></footer>
</body>
</html>
