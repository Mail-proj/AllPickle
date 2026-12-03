<?php session_start(); ?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>ALL PICKLE | Find Your Court</title>
    <link rel="stylesheet" href="../style.css?v=final-polish">
</head>
<body class="ap">
    <header class="ap-top">
        <div class="ap-shell ap-top-inner">
            <a class="ap-brand" href="brand.php">ALL PICKLE</a>
            <nav aria-label="Main navigation" class="ap-nav">
                <a href="courts.php">Courts</a>
                <a href="open-plays.php">Open Plays</a>
                <?php if(empty($_SESSION['userID'])): ?>
                <a href="../registration/registration.php?account=player">Register</a>
                <a class="ap-button ap-secondary" href="login.php">Log In</a>
                <?php endif; ?>
            </nav>
            <?php require __DIR__.'/logout-form.php'; ?>
        </div>
    </header>
    <main>
        <section class="ap-poster" aria-labelledby="home-title">
            <img class="ap-poster-image" src="../images/pickleball-hero.jpg" alt="" fetchpriority="high">
            <div class="ap-mark" aria-hidden="true"></div>
            <div class="ap-shell ap-poster-content">
                <h1 id="home-title">Find your <span>court.</span></h1>
                <p>Find a pickleball court, choose your booking times, or join an Open Play near you.</p>
                <div class="ap-actions">
                    <a class="ap-button" href="courts.php">Browse Courts</a>
                    <a class="ap-button ap-secondary" href="open-plays.php">Open Plays</a>
                </div>
            </div>
        </section>
        <section class="ap-shell ap-story" aria-labelledby="steps-title">
            <h2 id="steps-title">How it works</h2>
            <ol class="ap-grid ap-steps">
                <li class="ap-card"><h3>Find a court</h3><p>Compare venues, court types, and hourly rates.</p></li>
                <li class="ap-card"><h3>Choose a slot</h3><p>Pick a date, start time and end time within the venue’s operating hours.</p></li>
                <li class="ap-card"><h3>Confirm your booking</h3><p>Sign in as a player, confirm the slot, and find it in My Bookings.</p></li>
            </ol>
            <div class="ap-venue-bar">
                <div><h2>For venue managers</h2><p>Add courts and keep your venue’s schedule up to date.</p></div>
                <div class="ap-actions">
                    <a class="ap-button ap-secondary" href="../registration/registration.php?account=venue">Register Your Venue</a>
                </div>
            </div>
        </section>
    </main>
    <footer class="ap-footer"><div class="ap-shell">© 2026 ALL PICKLE</div></footer>
</body>
</html>
