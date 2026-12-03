<?php
if(empty($_SESSION['userID'])) return;
$_SESSION['formToken'] ??= bin2hex(random_bytes(32));
?>
<form class="ap-logout" method="post" action="../all-pickle/logout.php" onsubmit="return confirm('Are you sure you want to log out?');">
    <input type="hidden" name="formToken" value="<?= htmlspecialchars($_SESSION['formToken']) ?>">
    <button class="ap-secondary" type="submit">Logout</button>
</form>
