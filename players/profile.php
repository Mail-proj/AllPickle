<?php
session_start();
if(!isset($_SESSION['userID'])) {
    header('Location: ../all-pickle/login.php');
    exit;
}
if(($_SESSION['role'] ?? '')!=='PLAYER') {
    header('Location: ../managers/manager_dashboard.php');
    exit;
}
$conn=sqlsrv_connect('LAPTOP-IRQ0IHOT\SQLEXPRESS',['Database'=>'DLSU','Uid'=>'','PWD'=>'','ReturnDatesAsStrings'=>true]);
if(!$conn) die('Database connection failed.');
$userID=$_SESSION['userID'];
$_SESSION['formToken'] ??= bin2hex(random_bytes(32));
$error='';
$folder=__DIR__.'/../images/avatars/';
if($_SERVER['REQUEST_METHOD']==='POST') {
    $token=filter_input(INPUT_POST,'formToken');
    $choice=filter_input(INPUT_POST,'avatarChoice');
    $newFile=null;
    $avatar=null;
    if(!is_string($token) || !hash_equals($_SESSION['formToken'],$token)) {
        $error='Reload your profile and try again.';
    }elseif($choice==='upload') {
        $upload=$_FILES['avatar'] ?? [];
        if(($upload['error'] ?? -1)!==UPLOAD_ERR_OK || $upload['size']>2*1024*1024 || !is_uploaded_file($upload['tmp_name'])) {
            $error='Choose a JPEG or PNG image up to 2 MB.';
        }else{
            $info=@getimagesize($upload['tmp_name']);
            $types=[IMAGETYPE_JPEG=>'jpg', IMAGETYPE_PNG=>'png'];
            if(!$info || !isset($types[$info[2]]) || $info[0]*$info[1]>24000000) {
                $error='Choose a valid JPEG or PNG image under 24 megapixels.';
            }else{
                $filename=bin2hex(random_bytes(16)).'.'.$types[$info[2]];
                $newFile=$folder.$filename;
                $avatar='avatars/'.$filename;
                if(!move_uploaded_file($upload['tmp_name'],$newFile)) {
                    $error='Your photo could not be stored.';
                }
            }
        }
    }elseif($choice==='stock1' || $choice==='stock2') {
        $avatar=$choice==='stock1' ? 'Male Avatar 1.jpg' : 'Female Avatar 1.jpg';
    }elseif($choice!=='default') {
        $error='Choose an avatar option.';
    }
    if($error==='') {
        //Save the profile picture reference
        $sqlSaveAvatar="UPDATE Players SET avatar=? OUTPUT DELETED.avatar AS oldAvatar WHERE userID=?";
        $avatarUpdateQueryValues=[$avatar,$userID];
        $save=sqlsrv_query($conn,$sqlSaveAvatar,$avatarUpdateQueryValues);
        $saved=$save===false ? false : sqlsrv_fetch_array($save,SQLSRV_FETCH_ASSOC);
        if($saved) {
            $old=(string)$saved['oldAvatar'];
            if(preg_match('~\Aavatars/[a-f0-9]{32}\.(?:jpg|png)\z~',$old)) {
                $oldFile=__DIR__.'/../images/'.$old;
                if(is_file($oldFile)) unlink($oldFile);
            }
            header('Location: profile.php?msg=saved');
            exit;
        }
        if($newFile && is_file($newFile)) unlink($newFile);
        $error='Your profile photo could not be saved.';
    }
}
//Load the signed-in player's profile
$sqlProfile="SELECT u.fullName,u.email,p.skillLevel,p.preferredLocation,p.preferredPlayTime,p.avatar
    FROM Players p JOIN Users u ON u.userID=p.userID WHERE p.userID=?";
$profileLookupQueryValues=[$userID];
$stmt=sqlsrv_query($conn,$sqlProfile,$profileLookupQueryValues);
$profile=$stmt===false ? false : sqlsrv_fetch_array($stmt,SQLSRV_FETCH_ASSOC);
if(!$profile) die('Your player profile could not be loaded.');
$legacy=['Avatar 1.jpg'=>'Male Avatar 1.jpg','Avatar 2.jpg'=>'Female Avatar 1.jpg'];
$stored=(string)$profile['avatar'];
$avatar=$legacy[$stored] ?? $stored;
$stock=in_array($avatar,['Male Avatar 1.jpg','Female Avatar 1.jpg'],true);
$upload=preg_match('~\Aavatars/[a-f0-9]{32}\.(?:jpg|png)\z~',$avatar);
$usingDefault=(!$stock && !$upload) || !is_file(__DIR__.'/../images/'.$avatar);
if($usingDefault) {
    $avatar=strtolower($profile['email'])==='player2@allpickle.test' ? 'Female Avatar 1.jpg' : 'Male Avatar 1.jpg';
}
?>
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Player Profile</title><link rel="stylesheet" href="../style.css?v=final-polish"></head>
<body class="ap">
<header class="ap-top"><div class="ap-shell ap-top-inner"><a class="ap-brand" href="../all-pickle/brand.php">ALL PICKLE</a><nav class="ap-nav"><a href="player_dashboard.php">Player Dashboard</a><a href="bookings.php">My Bookings</a></nav>
        <?php require __DIR__.'/../all-pickle/logout-form.php'; ?></div></header>
<main class="ap-main ap-shell ap-auth">
<h1>Player Profile</h1>
<section class="ap-profile-summary"><img class="ap-profile-avatar" alt="Profile avatar" src="../images/<?= htmlspecialchars($avatar) ?>">
<div><h2><?= htmlspecialchars($profile['fullName']) ?></h2>
<?php if($usingDefault): ?><p>Using default avatar.</p><?php endif; ?>
<p>Skill level · <?= htmlspecialchars($profile['skillLevel'] ?? '') ?></p>
<p>Preferred location · <?= htmlspecialchars($profile['preferredLocation'] ?? '') ?></p>
<?php if($profile['preferredPlayTime']): ?><p>Preferred play time <span class="ap-schedule"><?= htmlspecialchars(substr($profile['preferredPlayTime'],0,5)) ?></span></p><?php endif; ?>
</div></section>
<section class="ap-profile-picture"><h2>Profile picture</h2>
<?php if($error!==''): ?><p role="alert"><?= htmlspecialchars($error) ?></p><?php endif; ?>
<?php if(filter_input(INPUT_GET,'msg')==='saved'): ?><p role="status">Profile picture saved.</p><?php endif; ?>
<form class="ap-form" method="post" enctype="multipart/form-data">
<input type="hidden" name="formToken" value="<?= htmlspecialchars($_SESSION['formToken']) ?>">
<label>Picture source <select name="avatarChoice"><option value="upload">Upload a photo</option><option value="stock1">Male avatar</option><option value="stock2">Female avatar</option><option value="default">Restore default avatar</option></select></label>
<label>Upload JPEG or PNG (up to 2 MB) <input type="file" name="avatar" accept="image/jpeg,image/png"></label>
<button>Save picture</button>
</form></section></main></body></html>
