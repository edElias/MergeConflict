<?php
session_start();

$_SESSION = [];
session_destroy();
setcookie(session_name(), '', time() - 3600, '/');

// AUTH-06: logout.php?reason=idle is a sign-out after 10 minutes of inactivity.
header('Location: login.php?' . (($_GET['reason'] ?? '') === 'idle' ? 'timed_out=1' : 'logged_out=1'));
exit;