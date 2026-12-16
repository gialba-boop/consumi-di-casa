<?php
// Seconda copia del backup del Casa Bridge.
// POST: il bridge carica il file già criptato (il sito non lo può leggere), firmato con la sua chiave del sito.
// GET: dopo l'accesso al pannello Consumi, elenco e download dei backup dei bridge dell'account.
// I file stanno in backup-dati/, chiusa al pubblico; per ogni bridge restano le ultime CASA_BACKUP_KEEP copie.
require __DIR__ . '/lib.php';
const CASA_BACKUP_MAX = 20971520;
const CASA_BACKUP_KEEP = 7;
const CASA_BACKUP_NAME = '/\Acasa-bridge-\d{8}-\d{4}\.tar\.gz\.gpg\z/';
const CASA_BACKUP_STORED = '/\Acasa-bridge-\d{8}-\d{4}\.tar\.gz\.gpg\.[0-9a-f]{16}\z/';

function casa_backup_root() {
    $root = __DIR__ . '/backup-dati';
    if (!is_dir($root)) {
        mkdir($root, 0700);
    }
    if (!is_file("$root/.htaccess")) {
        file_put_contents("$root/.htaccess", "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\nOptions -Indexes\n");
        file_put_contents("$root/index.html", '');
    }
    return $root;
}

function casa_backup_files($device) {
    $dir = casa_backup_root() . '/' . $device;
    $out = [];
    foreach (is_dir($dir) ? scandir($dir) : [] as $f) {
        if (preg_match(CASA_BACKUP_STORED, $f)) {
            $out[] = ['stored' => $f, 'name' => substr($f, 0, -17), 'size' => filesize("$dir/$f"), 't' => filemtime("$dir/$f")];
        }
    }
    usort($out, function ($a, $b) { return strcmp($b['name'], $a['name']); });
    return $out;
}

function casa_backup_receive($now) {
    $id = strtolower(isset($_SERVER['HTTP_X_CASA_ID']) ? $_SERVER['HTTP_X_CASA_ID'] : '');
    $name = isset($_SERVER['HTTP_X_CASA_NAME']) ? $_SERVER['HTTP_X_CASA_NAME'] : '';
    $stamp = isset($_SERVER['HTTP_X_CASA_TIME']) ? $_SERVER['HTTP_X_CASA_TIME'] : '';
    $signature = isset($_SERVER['HTTP_X_CASA_SIG']) ? $_SERVER['HTTP_X_CASA_SIG'] : '';
    if (!casa_is_bridge($id) || !casa_valid_id($id) || !preg_match(CASA_BACKUP_NAME, $name) || !ctype_digit($stamp)) {
        return [400, 'richiesta non valida'];
    }
    if (abs($now - (int) $stamp) > CASA_MAX_SKEW) {
        return [400, 'orologio del bridge sbagliato'];
    }
    $body = (string) file_get_contents('php://input', false, null, 0, CASA_BACKUP_MAX + 1);
    if ($body === '' || strlen($body) > CASA_BACKUP_MAX) {
        return [413, 'file vuoto o troppo grande'];
    }
    $device = casa_query('SELECT * FROM casa_dispositivi WHERE device_id = ?', [$id])->fetch();
    if (!$device || empty($device['attivo'])) {
        return [403, 'bridge non autorizzato'];
    }
    $message = "backup:$id:$name:$stamp:" . hash('sha256', $body);
    if (!hash_equals(hash_hmac('sha256', $message, $device['chiave']), (string) $signature)) {
        casa_note_rejected($id, 'firma del backup non valida', $now);
        return [403, 'firma non valida'];
    }
    $dir = casa_backup_root() . '/' . $id;
    if (!is_dir($dir)) {
        mkdir($dir, 0700);
    }
    foreach (casa_backup_files($id) as $old) {
        if ($old['name'] === $name) {
            unlink("$dir/{$old['stored']}"); // stesso minuto: si sostituisce
        }
    }
    $stored = $name . '.' . bin2hex(random_bytes(8));
    if (file_put_contents("$dir/$stored.tmp", $body) !== strlen($body) || !rename("$dir/$stored.tmp", "$dir/$stored")) {
        @unlink("$dir/$stored.tmp");
        return [507, 'spazio non disponibile'];
    }
    foreach (array_slice(casa_backup_files($id), CASA_BACKUP_KEEP) as $old) {
        unlink("$dir/{$old['stored']}");
    }
    casa_event($id, $now, 'Backup ricevuto: ' . $name);
    return [200, 'ok'];
}

function esc($text) {
    return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    try {
        list($code, $message) = casa_backup_receive(time());
    } catch (PDOException $e) {
        list($code, $message) = [503, 'database'];
    }
    http_response_code($code);
    echo $message;
    exit;
}

casa_security_headers();
casa_start_session();
$user = casa_activated() && !empty($_SESSION['uid']) ? casa_account($_SESSION['uid']) : null;
if (!$user) {
    header('Location: ./');
    exit;
}
$account = (int) $user['id'];
$bridges = [];
foreach (casa_houses($account) as $house) {
    foreach (casa_query('SELECT device_id, nome FROM casa_dispositivi WHERE casa = ? ORDER BY nome', [$house['id']])->fetchAll() as $d) {
        if (casa_is_bridge($d['device_id'])) {
            $bridges[] = $d;
        }
    }
}
if (isset($_GET['id'], $_GET['f'])) {
    $id = (string) $_GET['id'];
    $file = (string) $_GET['f'];
    $path = casa_backup_root() . "/$id/$file";
    if (!casa_device($account, $id) || !casa_valid_id($id) || !preg_match(CASA_BACKUP_STORED, $file) || !is_file($path)) {
        http_response_code(404);
        exit('Backup non trovato');
    }
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . substr($file, 0, -17) . '"');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}
?><!doctype html><html lang="it"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Backup del bridge</title>
<style>body{font:16px/1.5 -apple-system,system-ui,sans-serif;max-width:720px;margin:24px auto;padding:0 16px;color:#1c1c1e;background:#f2f2f7}
.card{background:#fff;border-radius:14px;padding:14px 16px;margin:12px 0}table{width:100%;border-collapse:collapse}td{padding:6px 4px;border-top:1px solid rgba(127,127,127,.2)}
td.n{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}.sub{opacity:.7;font-size:14px}
@media (prefers-color-scheme:dark){body{color:#f2f2f7;background:#1c1c1e}.card{background:#2c2c2e}a{color:#64d2ff}}</style>
<p><a href="./">‹ Pannello Consumi</a></p><h1>Backup del bridge</h1>
<p class="sub">Copie criptate inviate dal Casa Bridge (le ultime <?= CASA_BACKUP_KEEP ?>). Per ripristinarne una: pagina del bridge › Impostazioni › Backup › Ripristina, con la chiave del backup.</p>
<?php if (!$bridges): ?><div class="card">Nessun bridge in questo account.</div><?php endif; ?>
<?php foreach ($bridges as $b): $files = casa_backup_files($b['device_id']); ?>
<div class="card"><b><?= esc($b['nome']) ?></b> <span class="sub"><?= esc($b['device_id']) ?></span>
<?php if (!$files): ?><p class="sub">Ancora nessun backup: attivalo nella pagina del bridge (Impostazioni › Backup › Altervista).</p><?php else: ?>
<table><?php foreach ($files as $f): ?><tr><td><a href="?id=<?= esc(urlencode($b['device_id'])) ?>&amp;f=<?= esc(urlencode($f['stored'])) ?>"><?= esc($f['name']) ?></a></td>
<td class="n"><?= esc(date('d/m/Y H:i', $f['t'])) ?></td><td class="n"><?= esc(number_format($f['size'] / 1048576, 1, ',', '')) ?> MB</td></tr><?php endforeach; ?></table>
<?php endif; ?></div>
<?php endforeach; ?>
