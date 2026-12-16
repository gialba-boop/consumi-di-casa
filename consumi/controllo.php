<?php
// Periodic check from an external scheduler (cron-job.org): controllo.php?t=<token from the panel>.
require __DIR__ . '/lib.php';
header('Content-Type: text/plain');
header('X-Content-Type-Options: nosniff');
try {
    list($code, $message) = casa_status_check(isset($_GET['t']) ? $_GET['t'] : '', time());
} catch (PDOException $e) {
    list($code, $message) = [503, 'database'];
}
http_response_code($code);
echo $message;
