<?php
// Bridge Matter state, once a minute. Plain HTTP: trust comes from the HMAC, never the transport.
require __DIR__ . '/lib.php';
header('Content-Type: text/plain');
header('X-Content-Type-Options: nosniff');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit;
}
$body = (string) file_get_contents('php://input', false, null, 0, CASA_MAX_STATUS + 1);
$signature = isset($_SERVER['HTTP_X_CASA_SIG']) ? $_SERVER['HTTP_X_CASA_SIG'] : '';
try {
    try {
        list($code, $message) = casa_status_ingest($body, $signature, time());
    } catch (PDOException $e) {
        casa_upgrade(); // New files online before anyone opened the panel.
        list($code, $message) = casa_status_ingest($body, $signature, time());
    }
} catch (PDOException $e) {
    list($code, $message) = [503, 'database'];
}
http_response_code($code);
echo $message;
