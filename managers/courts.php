<?php

//Start PHP session
session_start();

if(!isset($_SESSION['userID'])) {
    header("Location: ../all-pickle/login.php?continue=manage-courts");
    exit();
}
if(($_SESSION['role'] ?? '')!=='VENUE_MANAGER') {
    if(($_SESSION['role'] ?? '')==='PLAYER') {
        header("Location: ../players/player_dashboard.php?msg=manager-required");
        exit();
    }
    http_response_code(403);
    exit("A venue manager account is required.");
}

if(!isset($_SESSION['formToken'])) {
    $_SESSION['formToken']=bin2hex(random_bytes(32));
}
if(($_SERVER['REQUEST_METHOD'] ?? '')==='POST') {
    $token=filter_input(INPUT_POST, 'formToken');
    if(!is_string($token) || !hash_equals($_SESSION['formToken'], $token)) {
        http_response_code(403);
        exit("Reload Manage Courts and submit the form again.");
    }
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
    die("The database connection or venue lookup failed.");
}

//Get id of logged in manager
$managerUserID=$_SESSION['userID'];

//Query to get venue of manager
$sqlVenue="SELECT venueID, venueName FROM Venues WHERE managerUserID=?";
$venueLookupQueryValues=[$managerUserID];
$resultVenue=sqlsrv_query($conn, $sqlVenue, $venueLookupQueryValues);

if($resultVenue==false) {
    die("The database connection or venue lookup failed.");
}

$venueArray=sqlsrv_fetch_array($resultVenue,SQLSRV_FETCH_ASSOC);

//Gets the ID and name of the manager's venue
if($venueArray) {
    $venueID=$venueArray['venueID'];
    $venueName=$venueArray['venueName'];
}else{
    die("No venue found for this manager.");
}

$courtError='';
$editError='';
$deleteError='';
$blockError='';
$editCourt=null;
$statuses=['AVAILABLE', 'UNAVAILABLE', 'MAINTENANCE'];
$messages=[
    'added'=>'Court added.',
    'updated'=>'Court updated.',
    'deleted'=>'Court deleted.',
    'blocked'=>'Court hours blocked.',
    'blockDeleted'=>'Blocked hours deleted.'
];
$msg=$_GET['msg'] ?? '';
$message=is_string($msg) ? ($messages[$msg] ?? '') : '';

//Validate court fields for Add and Edit
if(isset($_POST['addCourt']) || isset($_POST['editCourt'])) {
    $courtName=trim(filter_input(INPUT_POST, 'courtName') ?? '');
    $courtType=trim(filter_input(INPUT_POST, 'courtType') ?? '');
    $hourlyRate=filter_input(INPUT_POST, 'hourlyRate', FILTER_VALIDATE_FLOAT);
    $status=filter_input(INPUT_POST, 'status');

    if($courtName==='') {
        $courtError='Court name is required.';
    }elseif($courtType==='') {
        $courtError='Court type is required.';
    }elseif(!$hourlyRate || $hourlyRate<=0) {
        $courtError='Hourly rate must be greater than 0.';
    }elseif(round($hourlyRate, 2)<0.01 || round($hourlyRate, 2)>999999.99) {
        $courtError='Hourly rate must fit between 0.01 and 999999.99.';
    }elseif(!in_array($status, $statuses, true)) {
        $courtError='Choose a valid court status.';
    }
}

//Add new court
if(isset($_POST['addCourt']) && $courtError==='') {
    $sqlAdd="INSERT INTO Courts (venueID, courtName, courtType, hourlyRate, status) VALUES (?, ?, ?, ?, ?)";
    $courtInsertQueryValues=[$venueID, $courtName, $courtType, number_format($hourlyRate, 2, '.', ''), $status];
    $resultAdd=sqlsrv_query($conn, $sqlAdd, $courtInsertQueryValues);

    if($resultAdd===false) {
        $courtError='The court could not be added.';
    }else{
        header("Location: courts.php?msg=added");
        exit();
    }
}

//Get courts for the list and the block form
$sqlCourts="SELECT courtID, courtName, courtType, hourlyRate, status FROM Courts WHERE venueID=? ORDER BY courtID";
$courtListQueryValues=[$venueID];

//Select and update a court in this venue
$editCourtID=null;
if(isset($_POST['editCourt'])) {
    $editCourtID=filter_input(INPUT_POST, 'courtID', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1, 'max_range'=>2147483647]]);
    $editError=$courtError;
    $courtError='';

    if($editCourtID && $editError==='') {
        $sqlEdit="UPDATE Courts SET courtName=?, courtType=?, hourlyRate=?, status=? WHERE courtID=? AND venueID=?";
        $courtUpdateQueryValues=[$courtName, $courtType, number_format($hourlyRate, 2, '.', ''), $status, $editCourtID, $venueID];
        $resultEdit=sqlsrv_query($conn, $sqlEdit, $courtUpdateQueryValues);
        $rowsEdit=$resultEdit===false ? false : sqlsrv_rows_affected($resultEdit);

        if($rowsEdit===1) {
            header("Location: courts.php?msg=updated");
            exit();
        }elseif($rowsEdit!==0) {
            $editError='The court could not be updated.';
        }
    }
}elseif(isset($_GET['editCourtID'])) {
    $editCourtID=filter_input(INPUT_GET, 'editCourtID', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1, 'max_range'=>2147483647]]);
}

if($editCourtID!==null) {
    if(!$editCourtID) {
        $editError='Court not found in your venue.';
    }else{
        $sqlSelectEdit="SELECT courtID, courtName, courtType, hourlyRate, status FROM Courts WHERE courtID=? AND venueID=?";
        $courtEditLookupQueryValues=[$editCourtID, $venueID];
        $resultSelectEdit=sqlsrv_query($conn, $sqlSelectEdit, $courtEditLookupQueryValues);
        $editCourt=$resultSelectEdit===false ? false : sqlsrv_fetch_array($resultSelectEdit, SQLSRV_FETCH_ASSOC);

        if($editCourt===false) {
            $editError='The court could not be loaded.';
        }elseif($editCourt===null) {
            $editError='Court not found in your venue.';
        }elseif(isset($_POST['editCourt']) && $editError==='') {
            $editError='The court could not be updated.';
        }
    }
}

//Delete a court only when it belongs to this venue and has no related records
if(isset($_POST['deleteCourt'])) {
    $deleteCourtID=filter_input(INPUT_POST, 'courtID', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1, 'max_range'=>2147483647]]);
    $deleteError='Court not found in your venue.';

    if($deleteCourtID) {
        $sqlOwned="SELECT courtID FROM Courts WHERE courtID=? AND venueID=?";
        $ownershipQueryValues=[$deleteCourtID, $venueID];
        $resultOwned=sqlsrv_query($conn, $sqlOwned, $ownershipQueryValues);
        $ownedCourt=$resultOwned===false ? false : sqlsrv_fetch_array($resultOwned, SQLSRV_FETCH_ASSOC);

        if($ownedCourt===false) {
            $deleteError='The court could not be checked.';
        }elseif($ownedCourt) {
            //Check dependencies as part of the delete
            $sqlDelete="DELETE FROM Courts WHERE courtID=? AND venueID=?
                AND NOT EXISTS (SELECT 1 FROM CourtBookings WHERE CourtBookings.courtID=Courts.courtID)
                AND NOT EXISTS (SELECT 1 FROM OpenPlays WHERE OpenPlays.courtID=Courts.courtID)
                AND NOT EXISTS (SELECT 1 FROM BlockedHours WHERE BlockedHours.courtID=Courts.courtID)";
            $courtDeleteQueryValues=[$deleteCourtID, $venueID];
            $resultDelete=sqlsrv_query($conn, $sqlDelete, $courtDeleteQueryValues);
            $rowsDelete=$resultDelete===false ? false : sqlsrv_rows_affected($resultDelete);

            if($rowsDelete===1) {
                header("Location: courts.php?msg=deleted");
                exit();
            }elseif($rowsDelete===0 || ($resultDelete===false && (sqlsrv_errors()[0]['code'] ?? null)===547)) {
                $deleteError='This court cannot be deleted because it has bookings, open plays, or blocked hours, or is no longer in your venue.';
            }else{
                $deleteError='The court could not be deleted.';
            }
        }
    }
}

//Validate and add blocked hours
if(isset($_POST['addBlock'])) {
    $blockCourtID=filter_input(INPUT_POST, 'courtID', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1, 'max_range'=>2147483647]]);
    $blockDate=filter_input(INPUT_POST, 'blockDate') ?: '';
    $startTime=filter_input(INPUT_POST, 'startTime') ?: '';
    $endTime=filter_input(INPUT_POST, 'endTime') ?: '';
    $reason=trim(filter_input(INPUT_POST, 'reason') ?? '');
    $dateParts=[];
    $timePattern='/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/';

    if(!$blockCourtID) {
        $blockError='Choose a court from your venue.';
    }elseif(!preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $blockDate, $dateParts)
        || !checkdate((int)$dateParts[2], (int)$dateParts[3], (int)$dateParts[1])) {
        $blockError='Enter a valid date.';
    }elseif(!preg_match($timePattern, $startTime) || !preg_match($timePattern, $endTime)) {
        $blockError='Enter a valid start time and end time.';
    }elseif($endTime<=$startTime) {
        $blockError='End time must be after start time.';
    }elseif($reason==='') {
        $blockError='Enter a reason for blocking these hours.';
    }else{
        //Check venue ownership and booking overlap in the same insert
        $sqlBlock="INSERT INTO BlockedHours (courtID, blockDate, startTime, endTime, reason)
            SELECT Courts.courtID, CAST(? AS date), CAST(? AS time), CAST(? AS time), ?
            FROM Courts WITH (UPDLOCK,HOLDLOCK)
            WHERE courtID=? AND venueID=?
            AND NOT EXISTS (
                SELECT 1 FROM CourtBookings WITH (HOLDLOCK)
                WHERE CourtBookings.courtID=Courts.courtID AND bookingDate=?
                AND startTime < ? AND endTime > ?
            )
            AND NOT EXISTS (
                SELECT 1 FROM OpenPlays WITH (HOLDLOCK) WHERE OpenPlays.courtID=Courts.courtID
                AND sessionDate=? AND startTime<? AND endTime>? AND status IN ('ACTIVE','FULL')
            )
            AND NOT EXISTS (
                SELECT 1 FROM BlockedHours WITH (HOLDLOCK) WHERE BlockedHours.courtID=Courts.courtID
                AND blockDate=? AND startTime<? AND endTime>?
            )";
        $blockInsertQueryValues=[$blockDate, $startTime, $endTime, $reason, $blockCourtID, $venueID, $blockDate, $endTime, $startTime, $blockDate, $endTime, $startTime, $blockDate, $endTime, $startTime];
        $resultBlock=sqlsrv_query($conn, $sqlBlock, $blockInsertQueryValues);
        $rowsBlock=$resultBlock===false ? false : sqlsrv_rows_affected($resultBlock);

        if($rowsBlock===1) {
            header("Location: courts.php?msg=blocked");
            exit();
        }elseif($rowsBlock===0) {
            $sqlBlockCourt="SELECT courtID FROM Courts WHERE courtID=? AND venueID=?";
            $blockCourtLookupQueryValues=[$blockCourtID, $venueID];
            $resultBlockCourt=sqlsrv_query($conn, $sqlBlockCourt, $blockCourtLookupQueryValues);
            $blockCourt=$resultBlockCourt===false ? false : sqlsrv_fetch_array($resultBlockCourt, SQLSRV_FETCH_ASSOC);

            if($blockCourt) {
                $blockError='This time overlaps a court booking, Open Play, or existing block.';
            }elseif($blockCourt===null) {
                $blockError='Choose a court from your venue.';
            }else{
                $blockError='The court could not be checked.';
            }
        }else{
            $blockError='The court hours could not be blocked.';
        }
    }
}

//Delete a block only if its court belongs to this venue
if(isset($_POST['deleteBlock'])) {
    $blockID=filter_input(INPUT_POST, 'blockID', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1, 'max_range'=>2147483647]]);
    $blockError='Blocked hours not found in your venue.';

    if($blockID) {
        $sqlDeleteBlock="DELETE b FROM BlockedHours AS b
            INNER JOIN Courts AS c ON c.courtID=b.courtID
            WHERE b.blockID=? AND c.venueID=?";
        $blockDeleteQueryValues=[$blockID, $venueID];
        $resultDeleteBlock=sqlsrv_query($conn, $sqlDeleteBlock, $blockDeleteQueryValues);
        $rowsDeleteBlock=$resultDeleteBlock===false ? false : sqlsrv_rows_affected($resultDeleteBlock);

        if($rowsDeleteBlock===1) {
            header("Location: courts.php?msg=blockDeleted");
            exit();
        }elseif($rowsDeleteBlock!==0) {
            $blockError='The blocked hours could not be deleted.';
        }
    }
}

$resultCourts=sqlsrv_query($conn, $sqlCourts, $courtListQueryValues);
if($resultCourts===false) {
    die("The courts could not be loaded.");
}

$courts=[];
while($courtArray=sqlsrv_fetch_array($resultCourts, SQLSRV_FETCH_ASSOC)) {
    $courts[]=$courtArray;
}

//Get blocked hours for this venue
$sqlBlocks="SELECT b.blockID, c.courtName, b.blockDate, b.startTime, b.endTime, b.reason
    FROM BlockedHours AS b INNER JOIN Courts AS c ON c.courtID=b.courtID
    WHERE c.venueID=? ORDER BY b.blockDate, b.startTime, b.blockID";
$blockListQueryValues=[$venueID];
$resultBlocks=sqlsrv_query($conn, $sqlBlocks, $blockListQueryValues);
$blocks=[];
if($resultBlocks!==false) {
    while($block=sqlsrv_fetch_array($resultBlocks, SQLSRV_FETCH_ASSOC)) {
        $blocks[]=$block;
    }
}


?>

<!DOCTYPE html>
<html lang="en">
    <head>
        <meta charset="UTF-8">    
        <title>Courts</title>
        <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="../style.css?v=final-polish">
</head>
    <body class="ap">
<header class="ap-top">
    <div class="ap-shell ap-top-inner">
        <a class="ap-brand" href="../all-pickle/brand.php">ALL PICKLE</a>
        <nav class="ap-nav" aria-label="Page navigation"><a href="manager_dashboard.php">Manager Dashboard</a> <a href="open-plays.php">Manage Open Plays</a></nav>
        <?php require __DIR__.'/../all-pickle/logout-form.php'; ?>
    </div>
</header>
<main class="ap-shell ap-main">
<h1>Manage Courts</h1>
<p><?php echo htmlspecialchars($venueName); ?></p>
            <?php if($message!==''): ?>
                <p><?php echo htmlspecialchars($message); ?></p>
            <?php endif; ?>

            <section>
                <h2>Courts</h2>
                <?php if($deleteError!==''): ?>
                    <p role="alert"><?php echo htmlspecialchars($deleteError); ?></p>
                <?php endif; ?>
                <?php if($courts): ?>
                    <div class="ap-table-wrap" role="region" aria-label="Scrollable table" tabindex="0"><table>
                        <thead>
                            <tr><th>Court Name</th><th>Court Type</th><th>Hourly Rate</th><th>Status</th><th>Actions</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach($courts as $court): ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($court['courtName']); ?></td>
                                    <td><?php echo htmlspecialchars($court['courtType']); ?></td>
                                    <td>₱<?php echo htmlspecialchars(number_format((float)$court['hourlyRate'], 2)); ?></td>
                                    <td><span class="ap-chip" data-status="<?php echo htmlspecialchars($court['status']); ?>"><?php echo htmlspecialchars($court['status']); ?></span></td>
                                    <td>
                                        <a href="courts.php?editCourtID=<?php echo htmlspecialchars((string)$court['courtID']); ?>">Edit</a>
                                        <form method="POST" action="courts.php" onsubmit="return confirm('Are you sure you want to delete this court?');">
                                            <input type="hidden" name="formToken" value="<?= htmlspecialchars($_SESSION['formToken']) ?>">
                                            <input type="hidden" name="courtID" value="<?php echo htmlspecialchars((string)$court['courtID']); ?>">
                                            <input class="ap-danger" type="submit" name="deleteCourt" value="Delete">
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table></div>
                <?php else: ?>
                    <p>No courts found for this venue.</p>
                <?php endif; ?>
            </section>

            <?php if($editCourt || $editError!==''): ?>
                <section>
                    <h2>Edit Court</h2>
                    <?php if($editError!==''): ?>
                        <p role="alert"><?php echo htmlspecialchars($editError); ?></p>
                    <?php endif; ?>
                    <?php if($editCourt): ?>
                        <form class="ap-form" method="POST" action="courts.php">
                            <input type="hidden" name="formToken" value="<?= htmlspecialchars($_SESSION['formToken']) ?>">
                            <input type="hidden" name="courtID" value="<?php echo htmlspecialchars((string)$editCourt['courtID']); ?>">
                            <label for="editCourtName">Court Name:</label>
                            <input type="text" name="courtName" id="editCourtName" value="<?php echo htmlspecialchars($editCourt['courtName']); ?>" required><br>
                            <label for="editCourtType">Court Type:</label>
                            <input type="text" name="courtType" id="editCourtType" value="<?php echo htmlspecialchars($editCourt['courtType']); ?>" required><br>
                            <label for="editHourlyRate">Hourly Rate:</label>
                            <input type="number" name="hourlyRate" id="editHourlyRate" step="0.01" value="<?php echo htmlspecialchars((string)$editCourt['hourlyRate']); ?>" required><br>
                            <label for="editStatus">Status:</label>
                            <select name="status" id="editStatus">
                                <?php foreach($statuses as $courtStatus): ?>
                                    <option value="<?php echo htmlspecialchars($courtStatus); ?>" <?php if($courtStatus===$editCourt['status']) echo 'selected'; ?>><?php echo htmlspecialchars($courtStatus); ?></option>
                                <?php endforeach; ?>
                            </select><br>
                            <input type="submit" name="editCourt" value="Save Changes">
                            <a href="courts.php">Cancel</a>
                        </form>
                    <?php endif; ?>
                </section>
            <?php endif; ?>

            <section>
                <h2>Add New Court</h2>
                <?php if($courtError!==''): ?>
                    <p role="alert"><?php echo htmlspecialchars($courtError); ?></p>
                <?php endif; ?>
                <form class="ap-form" method="POST" action="courts.php">
                    <input type="hidden" name="formToken" value="<?= htmlspecialchars($_SESSION['formToken']) ?>">
                    <label for="courtName">Court Name:</label>
                    <input type="text" name="courtName" id="courtName" required><br>

                    <label for="courtType">Court Type:</label>
                    <input type="text" name="courtType" id="courtType" required><br>

                    <label for="hourlyRate">Hourly Rate:</label>
                    <input type="number" name="hourlyRate" id="hourlyRate" step="0.01" required><br>

                    <label for="status">Status:</label>
                    <select name="status" id="status">
                        <option value="AVAILABLE">AVAILABLE</option>
                        <option value="UNAVAILABLE">UNAVAILABLE</option>
                        <option value="MAINTENANCE">MAINTENANCE</option>
                    </select><br>

                    <input type="submit" name="addCourt" value="Add Court">
                </form>
            </section>

            <section>
                <h2>Block Court Hours</h2>
                <?php if($blockError!==''): ?>
                    <p role="alert"><?php echo htmlspecialchars($blockError); ?></p>
                <?php endif; ?>
                <?php if($courts): ?>
                    <form class="ap-form" method="POST" action="courts.php">
                        <input type="hidden" name="formToken" value="<?= htmlspecialchars($_SESSION['formToken']) ?>">
                        <label for="blockCourtID">Court:</label>
                        <select name="courtID" id="blockCourtID" required>
                            <option value="">Choose a court</option>
                            <?php foreach($courts as $court): ?>
                                <option value="<?php echo htmlspecialchars((string)$court['courtID']); ?>"><?php echo htmlspecialchars($court['courtName']); ?></option>
                            <?php endforeach; ?>
                        </select><br>
                        <label for="blockDate">Date:</label>
                        <input type="date" name="blockDate" id="blockDate" required><br>
                        <label for="startTime">Start Time:</label>
                        <input type="time" name="startTime" id="startTime" required><br>
                        <label for="endTime">End Time:</label>
                        <input type="time" name="endTime" id="endTime" required><br>
                        <label for="reason">Reason:</label>
                        <input type="text" name="reason" id="reason" required><br>
                        <input type="submit" name="addBlock" value="Block Hours">
                    </form>
                <?php else: ?>
                    <p>Add a court before blocking hours.</p>
                <?php endif; ?>

                <h2>Existing Blocked Hours</h2>
                <?php if($resultBlocks===false): ?>
                    <p role="alert">The blocked hours could not be loaded.</p>
                <?php elseif($blocks): ?>
                    <div class="ap-table-wrap" role="region" aria-label="Scrollable table" tabindex="0"><table>
                        <thead>
                            <tr><th>Court Name</th><th>Date</th><th>Start</th><th>End</th><th>Reason</th><th>Actions</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach($blocks as $block): ?>
                                <?php
                                    $blockDateText=$block['blockDate'] instanceof DateTimeInterface ? $block['blockDate']->format('Y-m-d') : substr($block['blockDate'], 0, 10);
                                    $startText=$block['startTime'] instanceof DateTimeInterface ? $block['startTime']->format('H:i') : substr($block['startTime'], 0, 5);
                                    $endText=$block['endTime'] instanceof DateTimeInterface ? $block['endTime']->format('H:i') : substr($block['endTime'], 0, 5);
                                ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($block['courtName']); ?></td>
                                    <td><span class="ap-schedule"><?php echo htmlspecialchars($blockDateText); ?></span></td>
                                    <td><span class="ap-schedule"><?php echo htmlspecialchars($startText); ?></span></td>
                                    <td><span class="ap-schedule"><?php echo htmlspecialchars($endText); ?></span></td>
                                    <td><?php echo htmlspecialchars($block['reason'] ?? ''); ?></td>
                                    <td>
                                        <form method="POST" action="courts.php">
                                            <input type="hidden" name="formToken" value="<?= htmlspecialchars($_SESSION['formToken']) ?>">
                                            <input type="hidden" name="blockID" value="<?php echo htmlspecialchars((string)$block['blockID']); ?>">
                                            <input class="ap-danger" type="submit" name="deleteBlock" value="Delete Block">
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table></div>
                <?php else: ?>
                    <p>No blocked hours found for this venue.</p>
                <?php endif; ?>
            </section>
</main>
<footer class="ap-footer"><div class="ap-shell">© 2026 ALL PICKLE</div></footer>
</body>
</html>
