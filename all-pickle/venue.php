<?php
session_start();
require_once __DIR__.'/court-photo.php';
date_default_timezone_set('Asia/Manila');
if(($_SERVER['REQUEST_METHOD'] ?? '')==='POST') {
    if(!isset($_SESSION['userID'])) {
        header("Location: login.php");
        exit();
    }
    if(($_SESSION['role'] ?? '')!=='PLAYER') {
        header("Location: ../managers/manager_dashboard.php");
        exit();
    }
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

$error='';
$court=null;
$today=date('Y-m-d');
$date=$today;
$start='';
$end='';
$courtID=filter_input(INPUT_GET, 'courtID', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1, 'max_range'=>2147483647]]);
$playerID=$_SESSION['userID'] ?? null;
$role=$_SESSION['role'] ?? '';

//Book the selected time range
if(($_SERVER['REQUEST_METHOD'] ?? '')==='POST') {
    $submittedToken=filter_input(INPUT_POST, 'formToken');
    $courtID=filter_input(INPUT_POST, 'courtID', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1, 'max_range'=>2147483647]]);
    $date=(string)filter_input(INPUT_POST, 'bookingDate');
    $start=(string)filter_input(INPUT_POST, 'startTime');

    $end=(string)filter_input(INPUT_POST, 'endTime');

    if(!is_string($submittedToken) || !hash_equals($_SESSION['formToken'], $submittedToken)) {
        $error='Please reload the booking page and try again.';
    }elseif(!$courtID) {
        $error='Choose a valid court.';
    }elseif(!sqlsrv_begin_transaction($conn)) {
        $error='Booking could not start. Please try again.';
    }else{
        //Lock the court while checking the slot and reading its price
        $sqlCourt="SELECT c.status, c.hourlyRate, v.openingTime, v.closingTime
            FROM Courts AS c WITH (UPDLOCK) INNER JOIN Venues AS v WITH (HOLDLOCK) ON v.venueID=c.venueID
            WHERE c.courtID=?";
        $courtLookupQueryValues=[$courtID];
        $resultCourt=sqlsrv_query($conn, $sqlCourt, $courtLookupQueryValues);
        $lockedCourt=$resultCourt===false ? false : sqlsrv_fetch_array($resultCourt, SQLSRV_FETCH_ASSOC);
        if($resultCourt!==false) {
            sqlsrv_free_stmt($resultCourt);
        }

        $validDate=preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $date) ? DateTime::createFromFormat('!Y-m-d', $date) : false;
        if($lockedCourt===false) {
            $error='The court could not be checked.';
        }elseif(!$lockedCourt) {
            $error='Court not found.';
        }elseif(!$validDate || $validDate->format('Y-m-d')!==$date || $date<$today) {
            $error='Choose a valid date today or later.';
        }elseif(!preg_match('/\A(?:[01][0-9]|2[0-3]):00\z/', $start) || !preg_match('/\A(?:[01][0-9]|2[0-3]):00\z/', $end) || $end<=$start) {
            $error='Choose a start time and a later end time on the same day.';
        }elseif($date===$today && $start.':00'<date('H:i:s')) {
            $error='That time has already passed.';
        }elseif($lockedCourt['status']!=='AVAILABLE') {
            $error='This court is currently unavailable.';
        }else{
            $opening=substr((string)$lockedCourt['openingTime'], 0, 8);
            $closing=substr((string)$lockedCourt['closingTime'], 0, 8);
            if($opening==='' || $closing==='' || $start.':00'<$opening || $end.':00'>$closing) {
                $error='Choose a slot within the venue operating hours.';
            }
        }

        //Hold the checked ranges until the booking is saved
        if($error==='') {
            foreach(['blocked', 'open play', 'booked'] as $conflictType) {
                if($conflictType==='blocked') {
                    $sqlConflict="SELECT TOP (1) blockID FROM BlockedHours WITH (UPDLOCK, HOLDLOCK)
                        WHERE courtID=? AND blockDate=? AND startTime<? AND endTime>?";
                }elseif($conflictType==='open play') {
                    $sqlConflict="SELECT TOP (1) openPlayID FROM OpenPlays WITH (UPDLOCK, HOLDLOCK)
                        WHERE courtID=? AND sessionDate=? AND status IN ('ACTIVE','FULL') AND startTime<? AND endTime>?";
                }else{
                    $sqlConflict="SELECT TOP (1) bookingID FROM CourtBookings WITH (UPDLOCK, HOLDLOCK)
                        WHERE courtID=? AND bookingDate=? AND startTime<? AND endTime>?";
                }
                $conflictQueryValues=[$courtID, $date, $end, $start];
                $resultConflict=sqlsrv_query($conn, $sqlConflict, $conflictQueryValues);
                $conflict=$resultConflict===false ? false : sqlsrv_fetch_array($resultConflict, SQLSRV_FETCH_ASSOC);
                if($resultConflict!==false) {
                    sqlsrv_free_stmt($resultConflict);
                }
                if($conflict===false) {
                    $error='Availability could not be checked. Please try again.';
                    break;
                }elseif($conflict) {
                    $error=['blocked'=>'The selected period includes blocked court time.', 'open play'=>'The selected period overlaps an Open Play.', 'booked'=>'The selected period overlaps another booking.'][$conflictType];
                    break;
                }
            }
        }

        if($error==='') {
            $sqlBook="INSERT INTO CourtBookings (playerUserID, courtID, bookingDate, startTime, endTime, totalPrice)
                OUTPUT INSERTED.bookingID VALUES (?, ?, ?, ?, ?, ?)";
            $hours=(int)$end-(int)$start;
            $totalPrice=number_format($hours*(float)$lockedCourt['hourlyRate'], 2, '.', '');
            $bookingInsertQueryValues=[$playerID, $courtID, $date, $start, $end, $totalPrice];
            $resultBook=sqlsrv_query($conn, $sqlBook, $bookingInsertQueryValues);
            $booking=$resultBook===false ? false : sqlsrv_fetch_array($resultBook, SQLSRV_FETCH_ASSOC);
            if(!$booking) {
                $error='Booking could not be saved. Please try again.';
                foreach(sqlsrv_errors(SQLSRV_ERR_ERRORS) ?? [] as $sqlError) {
                    if(in_array($sqlError['code'], [2601, 2627], true)) {
                        $error='That time slot has just been booked.';
                    }
                }
            }
            if($resultBook!==false) {
                sqlsrv_free_stmt($resultBook);
            }
            if($error==='' && sqlsrv_commit($conn)) {
                header("Location: ../players/bookings.php?msg=booked");
                exit();
            }
            if($error==='') {
                $error='Booking could not be saved. Please try again.';
            }
        }
        sqlsrv_rollback($conn);
    }
}

//Load the selected court for viewing
if($courtID) {
    $sqlDetails="SELECT v.venueName, v.address, v.openingTime, v.closingTime, c.courtName, c.courtType, c.status, c.hourlyRate
        FROM Courts AS c INNER JOIN Venues AS v ON v.venueID=c.venueID WHERE c.courtID=?";
    $detailsQueryValues=[$courtID];
    $resultDetails=sqlsrv_query($conn, $sqlDetails, $detailsQueryValues);
    $court=$resultDetails===false ? false : sqlsrv_fetch_array($resultDetails, SQLSRV_FETCH_ASSOC);
    if(!$court && $error==='') {
        $error=$court===false ? 'Court details could not be loaded.' : 'Court not found.';
    }
}elseif($error==='') {
    $error='Choose a court from Browse Courts.';
}
$requestedDate=filter_input(INPUT_GET,'bookingDate');
if($_SERVER['REQUEST_METHOD']==='GET') {
    $date=$requestedDate ?? $today;
    $start=(string)filter_input(INPUT_GET,'startTime');
}
$day=DateTime::createFromFormat('!Y-m-d',$date);
if(!$day || $day->format('Y-m-d')!==$date || $date<$today) {
    $date=$today;
    $start=$end='';
}

$slots=[];
$availabilityError=false;
if($court && $role==='PLAYER' && $court['status']==='AVAILABLE') {
    $sqlBusy="SELECT startTime,endTime FROM CourtBookings WHERE courtID=? AND bookingDate=?
        UNION ALL SELECT startTime,endTime FROM BlockedHours WHERE courtID=? AND blockDate=?
        UNION ALL SELECT startTime,endTime FROM OpenPlays WHERE courtID=? AND sessionDate=? AND status IN ('ACTIVE','FULL')";
    $busySlotsQueryValues=[$courtID,$date,$courtID,$date,$courtID,$date];
    $busy=sqlsrv_query($conn,$sqlBusy,$busySlotsQueryValues);
    $periods=[];
    $availabilityError=$busy===false;
    if($busy!==false) {
        while(($period=sqlsrv_fetch_array($busy,SQLSRV_FETCH_ASSOC))!==null && $period!==false) {
            $periods[]=$period;
        }
        $availabilityError=$period===false;
        sqlsrv_free_stmt($busy);
    }
    if(!$availabilityError) {
        $now=date('H:i:s');
        for($hour=0; $hour<23; $hour++) {
            $slot=sprintf('%02d:00',$hour);
            $slotEnd=sprintf('%02d:00',$hour+1);
            if($slot.':00'<substr($court['openingTime'],0,8) || $slotEnd.':00'>substr($court['closingTime'],0,8)
                || ($date===$today && $slot.':00'<$now)) continue;
            foreach($periods as $period) {
                if($slot.':00'<substr($period['endTime'],0,8) && $slotEnd.':00'>substr($period['startTime'],0,8)) continue 2;
            }
            $slots[$slot]=$slotEnd;
        }
    }
}
if(!isset($slots[$start])) $start='';
$ends=[];
for($time=$start; isset($slots[$time]); $time=$slots[$time]) {
    $ends[]=$slots[$time];
}
?>
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><title>Court Booking</title>    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="../style.css?v=booking-photo">
    <script defer src="assets/booking.js?v=availability"></script>
</head>
<body class="ap">
<header class="ap-top">
    <div class="ap-shell ap-top-inner">
        <a class="ap-brand" href="brand.php">ALL PICKLE</a>
        <nav class="ap-nav" aria-label="Page navigation"><a href="courts.php">Browse Courts</a></nav>
        <?php require __DIR__.'/../all-pickle/logout-form.php'; ?>
        
    </div>
</header>
<main class="ap-shell ap-main">
<h1>Court Booking</h1>
    <?php if($error!==''): ?><p role="alert"><?= htmlspecialchars($error) ?></p><?php endif; ?>
    <?php if($court): ?>
    <section aria-label="Court details">
        <h2><?= htmlspecialchars($court['venueName']) ?> — <?= htmlspecialchars($court['courtName']) ?></h2>
        <div class="ap-booking-layout">
            <div class="ap-booking-photo"><?php showCourtPhoto((int)$courtID); ?></div>
            <div class="ap-booking-details">
                <p><?= htmlspecialchars($court['address'] ?? '') ?> · <?= htmlspecialchars($court['courtType']) ?></p>
                <p class="ap-price"><span class="ap-chip" data-status="<?= htmlspecialchars($court['status']) ?>"><?= htmlspecialchars($court['status']) ?></span> · ₱<?= htmlspecialchars(number_format((float)$court['hourlyRate'], 2)) ?> per hour</p>
                <p>Operating hours <span class="ap-schedule"><?= htmlspecialchars(substr((string)$court['openingTime'], 0, 5)) ?>–<?= htmlspecialchars(substr((string)$court['closingTime'], 0, 5)) ?></span></p>
                <?php if(!$playerID && $court['status']==='AVAILABLE'): ?>
                    <p><a href="login.php">Log in as a player to book</a></p>
                <?php elseif($role==='PLAYER' && $court['status']==='AVAILABLE'): ?>
                    <form class="ap-form" method="get" action="venue.php" id="booking-options">
                        <input type="hidden" name="courtID" value="<?= (int)$courtID ?>">
                        <label>Date <input type="date" name="bookingDate" required min="<?= htmlspecialchars($today) ?>" value="<?= htmlspecialchars($date) ?>"></label>
                        <?php if($slots): ?>
                            <label>Start time <select name="startTime">
                                <option value="">Choose a start time</option>
                                <?php foreach(array_keys($slots) as $time): ?>
                                    <option <?= $start===$time ? 'selected' : '' ?>><?= $time ?></option>
                                <?php endforeach; ?>
                            </select></label>
                        <?php endif; ?>
                        <noscript><button>Show available times</button></noscript>
                    </form>
                    <?php if(!$slots): ?>
                        <p role="status"><?= $availabilityError ? 'Availability could not be loaded. Please reload this page.' : 'No hours available on this date. Choose another date.' ?></p>
                    <?php else: ?>
                        <form class="ap-form" method="post" action="venue.php" id="booking-confirm" data-slots="<?= htmlspecialchars(json_encode($slots),ENT_QUOTES) ?>">
                            <input type="hidden" name="courtID" value="<?= (int)$courtID ?>">
                            <input type="hidden" name="formToken" value="<?= htmlspecialchars($_SESSION['formToken']) ?>">
                            <input type="hidden" name="bookingDate" value="<?= htmlspecialchars($date) ?>">
                            <input type="hidden" name="startTime" value="<?= htmlspecialchars($start) ?>">
                            <label>End time <select name="endTime" required <?= !$start ? 'disabled' : '' ?>>
                                <option value="">Choose an end time</option>
                                <?php foreach($ends as $time): ?>
                                    <option <?= $end===$time ? 'selected' : '' ?>><?= $time ?></option>
                                <?php endforeach; ?>
                            </select></label>
                            <output id="booking-total" aria-live="polite" data-rate="<?= htmlspecialchars((string)$court['hourlyRate']) ?>"></output>
                            <p class="ap-notice">Bookings are final.</p>
                            <button <?= !$start ? 'disabled' : '' ?>>Confirm booking</button>
                        </form>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </section>
    <?php endif; ?>
</main>
<footer class="ap-footer"><div class="ap-shell">© 2026 ALL PICKLE</div></footer>
</body>
</html>
