<?php
// Installazione del sito Consumi su un hosting nuovo: database, primo account, config.php. La cartella la cancella
// il sito al primo accesso riuscito (casa_remove_installa), quando è certo che tutto funziona.
// Sta in <sito>/installa/ solo nel pacchetto installabile, mai nel pacchetto per Altervista.
define('CASA_INSTALLA', 1);
$site = dirname(__DIR__);
require $site . '/lib.php';
casa_security_headers();
const CASA_BACKUP_HTACCESS = "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\nOptions -Indexes\n";

function esc($text) {
    return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
}

$config_file = $site . '/config.php';
$checks = [
    ['PHP 7.4 o più recente (qui ' . PHP_VERSION . ')', PHP_VERSION_ID >= 70400],
    ['Estensione PDO MySQL', extension_loaded('pdo_mysql')],
    ['Cartella del sito scrivibile', is_writable($site)],
];
$ready = !in_array(false, array_column($checks, 1), true);
$error = '';
$done = is_file($config_file); // installazione già fatta: da qui non si rifà più
$kept = false; // database con un sito già attivato: dati e account restano
$renamed = []; // index.html messi da parte

if (!$done && $ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $host = trim((string) ($_POST['db_host'] ?? ''));
    $name = trim((string) ($_POST['db_name'] ?? ''));
    $user = trim((string) ($_POST['db_user'] ?? ''));
    $pass = (string) ($_POST['db_pass'] ?? '');
    $admin = trim((string) ($_POST['user'] ?? ''));
    $admin_pass = (string) ($_POST['password'] ?? '');
    // «server:porta» come lo danno alcuni hosting.
    if (!preg_match('/\A([A-Za-z0-9.\-]+)(?::(\d{1,5}))?\z/', $host, $h) || !preg_match('/\A[A-Za-z0-9_\-$]{1,64}\z/', $name) || $user === '') {
        $error = 'Controlla server, nome e utente del database.';
    } else {
        $dsn = 'mysql:host=' . $h[1] . (isset($h[2]) ? ';port=' . $h[2] : '') . ';dbname=' . $name . ';charset=utf8mb4';
        try {
            $pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            try {
                $kept = (bool) $pdo->query('SELECT 1 FROM casa_utenti')->fetch();
            } catch (PDOException $e) {
                $kept = false; // database vuoto
            }
            $pdo = null;
        } catch (PDOException $e) {
            $error = 'Non riesco a collegarmi al database: ' . $e->getMessage();
        }
        if (!$error && !$kept && (!casa_valid_username($admin) || strlen($admin_pass) < 10)) {
            $error = 'Serve un nome utente (massimo 64 caratteri) e una password di almeno 10 caratteri.';
        }
    }
    if (!$error) {
        // Percorso del sito per il cookie di accesso (es. /consumi) e mittente delle mail di avviso.
        $path = rtrim(str_replace('\\', '/', dirname(dirname($_SERVER['SCRIPT_NAME']))), '/');
        $domain = preg_replace('/^www\./', '', strtolower(preg_replace('/:\d+\z/', '', (string) ($_SERVER['HTTP_HOST'] ?? ''))));
        $config = ['dsn' => $dsn, 'utente' => $user, 'password' => $pass, 'percorso' => $path === '' ? '/' : $path,
            'mittente' => 'noreply@' . (preg_match('/\A[a-z0-9.\-]+\z/', $domain) ? $domain : 'localhost')];
        $text = "<?php\n// Scritto dall'installazione del " . date('d/m/Y H:i') . ": database e percorso di questo sito.\nreturn "
            . var_export($config, true) . ";\n";
        try {
            if (file_put_contents("$config_file.tmp", $text) !== strlen($text) || !rename("$config_file.tmp", $config_file)) {
                throw new RuntimeException('Non riesco a scrivere config.php nella cartella del sito.');
            }
            @chmod($config_file, 0640);
            casa_create_schema();
            casa_upgrade();
            if (!$kept) {
                casa_add_account($admin, $admin_pass, CASA_ADMIN);
            }
            // Cartella dei backup del bridge, chiusa al pubblico (la stessa che crea backup.php).
            if (!is_dir("$site/backup-dati") && !@mkdir("$site/backup-dati", 0700)) {
                throw new RuntimeException('Non riesco a creare la cartella backup-dati.');
            }
            file_put_contents("$site/backup-dati/.htaccess", CASA_BACKUP_HTACCESS);
            file_put_contents("$site/backup-dati/index.html", '');
            // Un index.html dell'hosting («Sito in costruzione») si aprirebbe al posto del sito: va da parte, recuperabile.
            foreach (['index.html', 'index.htm'] as $f) {
                if (is_file("$site/$f")) {
                    $to = "$f.vecchio" . (file_exists("$site/$f.vecchio") ? '-' . date('YmdHis') : '');
                    $renamed[] = @rename("$site/$f", "$site/$to") ? "Ho rinominato $f in $to: si apre il sito al suo posto."
                        : "Rinomina o cancella $f nella cartella del sito: finché c'è, si apre quello al posto del sito.";
                }
            }
            $done = true;
        } catch (Exception $e) {
            @unlink("$config_file.tmp");
            @unlink($config_file); // si può riprovare da capo
            $error = $e instanceof PDOException ? 'Errore del database: ' . $e->getMessage() : $e->getMessage();
        }
    }
}
?><!doctype html>
<html lang="it"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Consumi di casa — Installazione</title><link rel="stylesheet" href="../panel.css"></head>
<body data-view="form">
<header><h1>Consumi di casa</h1><p>Installazione</p></header>
<main>
<?php if ($done): ?>
<div class="box"><h2>Installazione completata</h2>
<?php if ($kept): ?><p>Il database aveva già i dati del sito: sono rimasti, entra con l'account di prima.</p><?php endif; ?>
<?php foreach ($renamed as $line): ?><p><?= esc($line) ?></p><?php endforeach; ?>
<p>Ultimo passo: entra nel sito con il tuo account. Al primo accesso riuscito la cartella installa si cancella da sola.</p>
<p><a href="../">Entra nel sito</a></p>
</div>
<?php else: ?>
<form class="box" method="post"><h2>Installazione</h2>
<ul><?php foreach ($checks as list($label, $ok)): ?><li><?= $ok ? '✓' : '✗' ?> <?= esc($label) ?></li><?php endforeach; ?></ul>
<?php if (!$ready): ?><p class="error" role="alert">Sistema prima quello che manca nel pannello dell'hosting, poi ricarica la pagina.</p>
<?php else: ?>
<h3>Database</h3>
<label>Server <input name="db_host" required value="<?= esc($_POST['db_host'] ?? 'localhost') ?>"></label>
<label>Nome <input name="db_name" required value="<?= esc($_POST['db_name'] ?? '') ?>"></label>
<label>Utente <input name="db_user" required autocomplete="off" value="<?= esc($_POST['db_user'] ?? '') ?>"></label>
<label>Password <input name="db_pass" type="password" autocomplete="off"></label>
<h3>Account amministratore</h3>
<label>Nome utente <input name="user" maxlength="64" autocomplete="username" value="<?= esc($_POST['user'] ?? '') ?>"></label>
<label>Password (minimo 10 caratteri) <input name="password" type="password" autocomplete="new-password"></label>
<p class="sub">Se il database ha già i dati del sito, l'account non serve: restano quelli di prima.</p>
<button>Installa</button><?php if ($error): ?><p class="error" role="alert"><?= esc($error) ?></p><?php endif; ?>
<?php endif; ?>
</form>
<?php endif; ?>
</main><footer>by Passione Domotica</footer></body></html>
