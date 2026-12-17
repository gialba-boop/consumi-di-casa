<?php
// Test della caldaia a biomassa e della pompa di calore aria-acqua («cd» con ti, «bm», «pc», comandi cld 6-8).
// Uso: php test/biomassa_pdc_test.php   (PHP 7.4 e 8.3, database SQLite in memoria)
putenv('CASA_TEST_DSN=sqlite::memory:');
define('CASA_INSTALLA', true);
require __DIR__ . '/../consumi/lib.php';

$fails = 0;
function ok($cond, $what) {
    global $fails;
    echo ($cond ? 'ok   ' : 'NO   ') . $what . "\n";
    if (!$cond) {
        $fails++;
    }
}

casa_create_schema();
casa_upgrade();
$key = str_repeat('ab12', 16);
foreach (['biomassa-a1b2c3', 'pdc-a1b2c3', 'gas-a1b2c3'] as $i => $id) {
    casa_query('INSERT INTO casa_dispositivi (device_id, nome, chiave, aggiunto, casa) VALUES (?, ?, ?, ?, 1)', [$id, $id, $key, 0]);
}

function cd($ti = null) {
    $cd = ['ok' => 1, 'fi' => 1, 'aa' => 0, 'gu' => 0, 'po' => 60, 'ma' => 650, 'ri' => 520, 'ac' => 680, 'mv' => 70, 'co' => 1,
        'rp' => 0, 'to' => 1, 'ch' => 1, 'mn' => 0, 'fa' => 0, 'st' => 204, 'tg' => 210, 'ec' => 170, 'es' => 45,
        'an' => '', 'fn' => '', 'mo' => '', 'fz' => '31,06:30,08:30,210;96,08:00,23:00,200'];
    if ($ti !== null) {
        $cd['ti'] = $ti;
    }
    return $cd;
}
$bm = ['fs' => 3, 'fu' => 1420, 'pl' => 35, 'pa' => 680, 'pb' => 450, 'vf' => 70, 'pu' => 40, 'hl' => 1234];
$pc = ['md' => 1, 'sb' => 0, 'ae' => 45, 'cp' => 38, 'wt' => 5200, 'hz' => 48, 'rs' => 0];

$now = 1765890000;
$n = 1000;
// Invio firmato come lo manda il dispositivo; restituisce [codice, corpo della risposta].
function send($id, array $extra) {
    global $key, $now, $n;
    $now += 60;
    $m = ['id' => $id, 'boot' => 1765800000, 't' => $now, 'c' => [['n' => 'Caldaia', 'on' => true, 'ok' => true, 'w' => 85.0, 'i' => 1.5, 'e' => 0]],
        'cs' => 1, 'n' => ++$n] + $extra;
    $body = json_encode($m);
    if (strlen($body) > CASA_MAX_BODY) {
        return [0, 'corpo di ' . strlen($body) . ' byte'];
    }
    return casa_ingest($body, hash_hmac('sha256', $body, $key), $now);
}
function row($id) {
    return casa_query('SELECT cald, cald_x FROM casa_dispositivi WHERE device_id = ?', [$id])->fetch();
}

// 1. Biomassa con bm.
$r = send('biomassa-a1b2c3', ['cd' => cd(1), 'bm' => $bm]);
ok($r[0] === 200, 'biomassa: 200 ok');
$d = row('biomassa-a1b2c3');
ok(json_decode($d['cald'], true)['ti'] === 1, 'biomassa: ti 1 salvato');
$x = json_decode($d['cald_x'], true);
ok(isset($x['bm']) && $x['bm']['fu'] === 1420 && $x['bm']['pl'] === 35 && $x['bm']['hl'] === 1234 && $x['bm']['na'] === null, 'biomassa: bm salvato (na facoltativo = null)');

// 2. bm con un campo fuori limite: bm ignorato, cd resta.
$bad = $bm;
$bad['fs'] = 9;
ok(send('biomassa-a1b2c3', ['cd' => cd(1), 'bm' => $bad])[0] === 200, 'biomassa: bm sbagliato, invio accettato');
$d = row('biomassa-a1b2c3');
ok($d['cald'] !== null && $d['cald_x'] === null, 'biomassa: bm fuori limite ignorato, cd resta');
$miss = $bm;
unset($miss['pu']);
send('biomassa-a1b2c3', ['cd' => cd(1), 'bm' => $miss]);
ok(row('biomassa-a1b2c3')['cald_x'] === null, 'biomassa: bm senza un campo obbligatorio ignorato');
$bad = $bm;
$bad['fu'] = 14.2;
send('biomassa-a1b2c3', ['cd' => cd(1), 'bm' => $bad]);
ok(row('biomassa-a1b2c3')['cald_x'] === null, 'biomassa: numero non intero ignorato');
$neg = $bm;
$neg['fu'] = -999;
send('biomassa-a1b2c3', ['cd' => cd(1), 'bm' => $neg]);
ok(json_decode(row('biomassa-a1b2c3')['cald_x'], true)['bm']['fu'] === null, 'biomassa: -999 = non letta (null)');
$lb = $bm;
$lb['pl'] = -1;
$lb['lb'] = 1;
send('biomassa-a1b2c3', ['cd' => cd(1), 'bm' => $lb]);
ok(json_decode(row('biomassa-a1b2c3')['cald_x'], true)['bm']['lb'] === 1, 'biomassa: livello basso (lb) salvato');
$lb['lb'] = 2;
send('biomassa-a1b2c3', ['cd' => cd(1), 'bm' => $lb]);
$x = json_decode(row('biomassa-a1b2c3')['cald_x'], true);
ok($x['bm']['lb'] === null && $x['bm']['fs'] === 3, 'biomassa: lb fuori limite = null, bm resta');

// 3. bm mandato col tipo sbagliato: ignorato.
send('biomassa-a1b2c3', ['cd' => cd(2), 'bm' => $bm]);
ok(row('biomassa-a1b2c3')['cald_x'] === null, 'bm con ti 2 ignorato');

// 4. Pompa di calore con pc.
ok(send('pdc-a1b2c3', ['cd' => cd(2), 'pc' => $pc])[0] === 200, 'pompa di calore: 200 ok');
$x = json_decode(row('pdc-a1b2c3')['cald_x'], true);
ok(isset($x['pc']) && $x['pc']['cp'] === 38 && $x['pc']['md'] === 1, 'pompa di calore: pc salvato');
$bad = $pc;
$bad['md'] = 5;
send('pdc-a1b2c3', ['cd' => cd(2), 'pc' => $bad]);
ok(row('pdc-a1b2c3')['cald_x'] === null, 'pompa di calore: modo fuori limite ignorato');

// 5. Caldaia a gas di oggi (senza ti): uguale a prima, ti 0, niente dati in più.
ok(send('gas-a1b2c3', ['cd' => cd()])[0] === 200, 'gas: 200 ok');
$d = row('gas-a1b2c3');
ok(json_decode($d['cald'], true)['ti'] === 0 && $d['cald_x'] === null, 'gas: ti 0, nessun dato in più');
$bad = cd();
$bad['ti'] = 7;
send('gas-a1b2c3', ['cd' => $bad]);
ok(json_decode(row('gas-a1b2c3')['cald'], true)['ti'] === 0, 'ti fuori limite = 0 (scheda gas)');

// 6. Corpo pieno (16 fasce + bm + 8 linee) sotto i 2048 byte.
$fz = implode(';', array_fill(0, 16, '127,06:30,08:30,210'));
$full = cd(1);
$full['fz'] = $fz;
$r = send('biomassa-a1b2c3', ['cd' => $full, 'bm' => $bm, 'env' => ['t' => 21.4, 'h' => 48.0], 'fw' => '1.0.0', 'md' => 'Biomassa', 'rs' => -61,
    'up' => 90000, 'ip' => '192.168.1.50', 'ch' => 6, 'mac' => 'aabbccddeeff']);
ok($r[0] === 200, 'corpo con 16 fasce e bm sotto i 2048 byte: ' . $r[1]);

// 7. Storico: x1/x2 e sbrinamento.
$now += 300;
$sb = $pc;
$sb['sb'] = 1;
send('pdc-a1b2c3', ['cd' => cd(2), 'pc' => $sb]);
$h = casa_cald_storico('pdc-a1b2c3', '48h', $now);
$last = end($h['punti']);
ok($last[9] === 45 && $last[10] === 38 && $last[11] === 100, 'storico pompa di calore: aria, COP, sbrinamento');
$h = casa_cald_storico('biomassa-a1b2c3', '48h', $now);
ok($h['punti'][0][9] === 1420 && $h['punti'][0][10] === 680, 'storico biomassa: fumi e puffer');

// 8. Comandi nuovi: solo per il tipo giusto, firmati come gli altri.
casa_query('UPDATE casa_dispositivi SET cs = 1');
$err = function ($f) { try { $f(); return false; } catch (InvalidArgumentException $e) { return true; } };
ok($err(function () use ($now) { casa_caldaia_command('biomassa-a1b2c3', 6, 1, $now); }), 'modo della PdC rifiutato sulla biomassa');
ok($err(function () use ($now) { casa_caldaia_command('pdc-a1b2c3', 8, 1, $now); }), 'pulizia rifiutata sulla PdC');
ok($err(function () use ($now) { casa_caldaia_command('gas-a1b2c3', 7, 1, $now); }), 'acqua calda subito rifiutata sul gas');
ok($err(function () use ($now) { casa_caldaia_command('pdc-a1b2c3', 6, 5, $now); }), 'modo 5 rifiutato');
casa_caldaia_command('pdc-a1b2c3', 6, 2, $now);
$r = send('pdc-a1b2c3', ['cd' => cd(2), 'pc' => $pc]);
$mac = hash_hmac('sha256', 'cld|pdc-a1b2c3|6|2|' . $n, $key);
ok(strpos($r[1], "\ncld 6 2 $mac") !== false, 'riga «cld 6 2 <mac>» firmata col numero dell\'invio');
ok(strpos(send('pdc-a1b2c3', ['cd' => cd(2), 'pc' => $pc])[1], 'cld') === false, 'comando consegnato una volta sola');
casa_caldaia_command('biomassa-a1b2c3', 8, 1, $now);
$r = send('biomassa-a1b2c3', ['cd' => cd(1), 'bm' => $bm]);
ok(strpos($r[1], "\ncld 8 1 " . hash_hmac('sha256', 'cld|biomassa-a1b2c3|8|1|' . $n, $key)) !== false, 'riga «cld 8 1» per la pulizia');
casa_caldaia_command('gas-a1b2c3', 2, 215, $now);
$r = send('gas-a1b2c3', ['cd' => cd()]);
ok(strpos($r[1], "\ncld 2 215 ") !== false, 'comandi di prima invariati sul gas');

// 9. Pannello: cx nell'elenco delle caldaie.
$list = casa_caldaia_devices(1);
$by = array_column($list, null, 'id');
ok(isset($by['pdc-a1b2c3']['cx']['pc']) && $by['gas-a1b2c3']['cx'] === null, 'pannello: cx per la PdC, null per il gas');

// 10. Sito già installato: casa_upgrade aggiunge le colonne nuove.
$db = casa_db();
$db->exec('DROP TABLE casa_cald_storico');
$db->exec('CREATE TABLE casa_cald_storico (device_id VARCHAR(32) NOT NULL, t INT NOT NULL, st INT NULL, tg INT NULL, es INT NULL, sn INT NULL,
    me INT NULL, ma INT NULL, ri INT NULL, po INT NULL, fl INT NOT NULL DEFAULT 0, PRIMARY KEY (device_id, t))');
casa_upgrade();
$cols = array_column($db->query('PRAGMA table_info(casa_cald_storico)')->fetchAll(), 'name');
ok(in_array('x1', $cols, true) && in_array('x2', $cols, true), 'casa_upgrade aggiunge x1 e x2 allo storico');

echo $fails ? "\n$fails test falliti\n" : "\nTutti i test passati\n";
exit($fails ? 1 : 0);
