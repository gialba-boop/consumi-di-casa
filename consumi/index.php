<?php
// Setup, login and the panel shell. The setup code proves the account creator owns the upload.
require __DIR__ . '/lib.php';
casa_security_headers();
casa_start_session();
const CASA_SETUP_FILE = __DIR__ . '/setup_code.php';

function esc($text) {
    return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
}

function setup_hash() {
    $raw = @file_get_contents(CASA_SETUP_FILE);
    return $raw === false ? '' : trim(substr($raw, strpos($raw, "\n") + 1));
}

$error = '';
$database_ok = true;
try {
    casa_db();
} catch (PDOException $e) {
    $database_ok = false;
    $error = is_file(__DIR__ . '/config.php') ? 'Database non disponibile: controlla MySQL nel pannello dell’hosting.'
        : 'Database non disponibile: attivalo dal pannello Altervista.';
}
$activated = $database_ok && casa_activated();
if ($activated) {
    casa_upgrade();
}
$account = $activated && !empty($_SESSION['uid']) ? casa_account($_SESSION['uid']) : null;
if ($database_ok && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $form = (string) ($_POST['form'] ?? '');
    if (!hash_equals($_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''))) {
        $error = 'Sessione scaduta: riprova.';
    } elseif ($form === 'setup' && !$activated) {
        $name = trim((string) ($_POST['user'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $expected = setup_hash();
        if ($expected === '' || !hash_equals($expected, hash('sha256', trim((string) ($_POST['code'] ?? ''))))) {
            $error = 'Codice di attivazione errato.';
        } else {
            try {
                casa_create_schema();
                $_SESSION['uid'] = casa_add_account($name, $password, CASA_ADMIN);
                @unlink(CASA_SETUP_FILE);
                session_regenerate_id(true);
                header('Location: index.php');
                exit;
            } catch (InvalidArgumentException $e) {
                $error = $e->getMessage();
            }
        }
    } elseif ($form === 'login' && $activated) {
        list($id, $error) = casa_login($_POST['user'] ?? '', $_POST['password'] ?? '', time());
        if ($id !== null) {
            session_regenerate_id(true);
            $_SESSION['uid'] = $id;
            header('Location: index.php');
            exit;
        }
    } elseif ($form === 'logout') {
        $_SESSION = [];
        session_destroy();
        header('Location: index.php');
        exit;
    }
}
// Pacchetto installabile: entrati vuol dire che tutto funziona, la cartella installa si toglie; se resta, niente pannello.
$installa_left = $account && !casa_remove_installa();
$logged = $account && !$installa_left;
?><!doctype html>
<html lang="it"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Consumi di casa</title><link rel="icon" href="data:image/svg+xml,%3Csvg xmlns=%27http://www.w3.org/2000/svg%27 viewBox=%270 0 32 32%27%3E%3Crect width=%2732%27 height=%2732%27 rx=%277%27 fill=%27%23245f48%27/%3E%3Cpath d=%27M6 15 16 6l10 9v11H6z%27 fill=%27%23e7f3eb%27/%3E%3Cpath d=%27M17.5 11 12 19h4l-1.5 6 5.5-8h-4z%27 fill=%27%23f5c04a%27/%3E%3C/svg%3E"><link rel="stylesheet" href="panel.css?v=<?= filemtime(__DIR__ . '/panel.css') ?>"><script src="panel.js?v=<?= filemtime(__DIR__ . '/panel.js') ?>" defer></script></head>
<body data-csrf="<?= esc($_SESSION['csrf'] ?? '') ?>" data-view="<?= $logged ? 'app' : 'form' ?>">
<?php if ($logged): ?>
<aside class="side" aria-label="Menu">
<div class="brand"><svg viewBox="0 0 32 32" width="30" height="30" aria-hidden="true"><rect width="32" height="32" rx="8" fill="#245f48"/><path d="M6 15 16 6l10 9v11H6z" fill="#e7f3eb"/><path d="M17.5 11 12 19h4l-1.5 6 5.5-8h-4z" fill="#f5c04a"/></svg><span>Consumi di casa</span></div>
<label class="side-house"><span>Casa</span><select id="house"></select></label>
<div class="side-main"><button type="button" id="home" class="quick">Casa</button><button type="button" id="bridge" class="quick" hidden>Bridge</button></div>
<nav aria-label="Sezioni"><button data-tab="live" class="on">Adesso</button><button data-tab="day">Giorno</button><button data-tab="month">Mese</button><button data-tab="year">Anno</button><button data-tab="clima">Clima</button><button data-tab="clim">Climatizzazione</button><button data-tab="energia">Energia</button><button data-tab="price">Tariffa</button><button data-tab="devices">Case e dispositivi</button><button data-tab="cloud">Shelly Cloud</button><button data-tab="account">Account</button></nav>
<div id="side-rooms" class="side-rooms" aria-label="Stanze"></div>
<div class="side-foot"><label class="side-bg">Sfondo <select id="bg-pick"><option value="tramonto">Tramonto</option><option value="notte">Notte</option><option value="bosco">Bosco</option></select></label>
<form method="post" class="side-out"><span class="who"><?= esc($account['username']) ?></span><input type="hidden" name="form" value="logout"><input type="hidden" name="csrf" value="<?= esc($_SESSION['csrf']) ?>"><button class="ghost">Esci</button></form></div>
</aside>
<?php else: ?>
<header><h1>Consumi di casa</h1><p>Tempo reale e storico</p></header>
<?php endif; ?>
<main>
<?php if (!$database_ok): ?>
<div class="box error" role="alert"><?= esc($error) ?></div>
<?php elseif (!$activated): ?>
<form class="box" method="post"><h2>Prima attivazione</h2><p>Crea l'account del pannello. Il codice di attivazione si trova nel file sul tuo computer.</p>
<input type="hidden" name="form" value="setup"><input type="hidden" name="csrf" value="<?= esc($_SESSION['csrf']) ?>">
<label>Codice di attivazione <input name="code" required autocomplete="off"></label>
<label>Nome utente <input name="user" required maxlength="64" autocomplete="username"></label>
<label>Password (minimo 10 caratteri) <input name="password" type="password" minlength="10" required autocomplete="new-password"></label>
<button>Crea account</button><?php if ($error): ?><p class="error" role="alert"><?= esc($error) ?></p><?php endif; ?></form>
<?php elseif ($installa_left): ?>
<div class="box error" role="alert">Non riesco a cancellare la cartella <b>installa</b>: cancellala a mano dallo spazio web, poi ricarica la pagina. Finché c'è, il pannello resta chiuso.</div>
<?php elseif (!$logged): ?>
<form class="box" method="post"><h2>Accedi</h2>
<input type="hidden" name="form" value="login"><input type="hidden" name="csrf" value="<?= esc($_SESSION['csrf']) ?>">
<label>Nome utente <input name="user" required autocomplete="username"></label>
<label>Password <input name="password" type="password" required autocomplete="current-password"></label>
<button>Entra</button><?php if ($error): ?><p class="error" role="alert"><?= esc($error) ?></p><?php endif; ?></form>
<?php else: ?>
<div class="pagehead"><h1 id="ptitle">Totale casa</h1><label class="devpick"><span>Dispositivo</span><select id="device"></select></label></div>
<div id="content"></div>
<?php endif; ?>
</main><footer>by Passione Domotica</footer></body></html>
