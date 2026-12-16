<?php
// Public endpoint for the devices. Plain HTTP: trust comes from the HMAC, never the transport.
require __DIR__ . '/lib.php';
header('Content-Type: text/plain');
header('X-Content-Type-Options: nosniff');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit;
}
$body = (string) file_get_contents('php://input', false, null, 0, CASA_MAX_BODY + 1);
$signature = isset($_SERVER['HTTP_X_CASA_SIG']) ? $_SERVER['HTTP_X_CASA_SIG'] : '';
try {
    list($code, $message) = casa_ingest($body, $signature, time());
} catch (PDOException $e) {
    list($code, $message) = [503, 'database'];
}
http_response_code($code);
echo $message;
