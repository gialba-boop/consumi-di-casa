<?php
// Clima ed Energia del sito, come le sezioni del bridge ma dall'archivio orario del sito: funzionano anche
// in una casa senza bridge. Clima: casa_clima (sonde dei dispositivi). Energia: casa_ore (linee misurate).
// Query semplici e portabili (MySQL di Altervista e SQLite dei test): i calcoli si fanno qui.

const CASA_HUMID_HIGH = 65;          // % sopra cui condensa e muffa
const CASA_FRESH = 900;              // una sonda zitta da più di 15 minuti non conta come letta
const CASA_ALERT_HOUR = 8;           // il controllo giornaliero dei consumi parte da quest'ora
const CASA_SPANS = ['24h' => 24, '7d' => 168, '30d' => 720, '1y' => 8760];

function casa_hour_start($t) {
    return $t - $t % 3600;
}

function casa_room_names($house) {
    $names = [];
    foreach (casa_rooms($house) as $room) {
        $names[(int) $room['id']] = $room['name'];
    }
    return $names;
}

// Giorni di festa: sabato, domenica e feste nazionali (con Pasquetta).
function casa_holiday($t) {
    if ((int) date('N', $t) >= 6) {
        return true;
    }
    $md = date('m-d', $t);
    if (in_array($md, ['01-01', '01-06', '04-25', '05-01', '06-02', '08-15', '11-01', '12-08', '12-25', '12-26'], true)) {
        return true;
    }
    $y = (int) date('Y', $t);   // Pasqua (algoritmo di Gauss/Meeus), poi lunedì dell'Angelo
    $a = $y % 19; $b = intdiv($y, 100); $c = $y % 100; $d = intdiv($b, 4); $e = $b % 4; $f = intdiv($b + 8, 25);
    $g = intdiv($b - $f + 1, 3); $h = (19 * $a + $b - $d - $g + 15) % 30; $i = intdiv($c, 4); $k = $c % 4;
    $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7; $m = intdiv($a + 11 * $h + 22 * $l, 451);
    $month = intdiv($h + $l - 7 * $m + 114, 31); $day = (($h + $l - 7 * $m + 114) % 31) + 1;
    return date('Y-m-d', $t) === date('Y-m-d', mktime(12, 0, 0, $month, $day + 1, $y));
}

function casa_median(array $values) {
    if (!$values) {
        return null;
    }
    sort($values);
    $n = count($values);
    return $n % 2 ? $values[intdiv($n, 2)] : ($values[$n / 2 - 1] + $values[$n / 2]) / 2;
}

// ---------------------------------------------------------------- Clima

// Sonde della casa: i dispositivi diretti (non il bridge) che hanno mandato temperatura o umidità.
// La stanza è quella della sonda se scelta (sonda messa altrove), altrimenti quella del dispositivo.
function casa_probes($house) {
    $rows = casa_query('SELECT device_id, nome, stanza, stanza_sonda, temp, umid, last_t FROM casa_dispositivi
        WHERE casa = ? AND attivo = 1 AND device_id NOT LIKE ? ORDER BY ordine, nome', [(int) $house, CASA_BRIDGE_PREFIX . '%'])->fetchAll();
    $archived = array_flip(casa_query('SELECT DISTINCT device_id FROM casa_clima WHERE casa = ? AND ora >= ?',
        [(int) $house, time() - 30 * 86400])->fetchAll(PDO::FETCH_COLUMN));
    $names = casa_room_names($house);
    $out = [];
    foreach ($rows as $row) {
        if ($row['temp'] === null && $row['umid'] === null && !isset($archived[$row['device_id']])) {
            continue;
        }
        $room = $row['stanza_sonda'] !== null ? (int) $row['stanza_sonda'] : ($row['stanza'] === null ? null : (int) $row['stanza']);
        $out[] = ['id' => $row['device_id'], 'name' => $row['nome'], 'room' => $room, 'roomName' => $room !== null && isset($names[$room]) ? $names[$room] : null,
            'deviceRoom' => $row['stanza'] === null ? null : (int) $row['stanza'], 'probeRoom' => $row['stanza_sonda'] === null ? null : (int) $row['stanza_sonda'],
            'ok' => $row['last_t'] !== null && time() - (int) $row['last_t'] < CASA_FRESH,
            't' => $row['temp'] === null ? null : (float) $row['temp'], 'h' => $row['umid'] === null ? null : (float) $row['umid']];
    }
    return $out;
}

function casa_clima_view($house, $span, $now) {
    $hours = min(CASA_SPANS[$span] ?? 24, 720);
    $bucket = $hours <= 168 ? 3600 : 4 * 3600;   // 30 giorni: un punto ogni 4 ore
    $since = casa_hour_start($now) - ($hours - 1) * 3600;
    $midnight = strtotime(date('Y-m-d', $now));
    $probes = casa_probes($house);
    $ids = array_column($probes, 'id');
    $series = [];
    $today = [];
    $profile = [];
    $first = null;
    if ($ids) {
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $acc = [];
        foreach (casa_query("SELECT device_id, ora, tn, ts, hn, hs, tmin, tmax, hmin, hmax FROM casa_clima
            WHERE casa = ? AND ora >= ? AND device_id IN ($marks)", array_merge([(int) $house, min($since, $now - 14 * 86400)], $ids))->fetchAll() as $row) {
            $id = $row['device_id'];
            $ora = (int) $row['ora'];
            $first = $first === null ? $ora : min($first, $ora);
            if ($ora >= $since) {
                $b = $ora - $ora % $bucket;
                $s = $acc[$id][$b] ?? [0, 0.0, 0, 0.0];
                $acc[$id][$b] = [$s[0] + (int) $row['tn'], $s[1] + (float) $row['ts'], $s[2] + (int) $row['hn'], $s[3] + (float) $row['hs']];
            }
            if ($ora >= $midnight) {
                $d = $today[$id] ?? ['tmin' => null, 'tmax' => null, 'hmin' => null, 'hmax' => null];
                foreach (['tmin' => 'min', 'tmax' => 'max', 'hmin' => 'min', 'hmax' => 'max'] as $k => $f) {
                    if ($row[$k] !== null) {
                        $d[$k] = $d[$k] === null ? (float) $row[$k] : $f($d[$k], (float) $row[$k]);
                    }
                }
                $today[$id] = $d;
            }
            if ($ora >= $now - 14 * 86400) {   // giorno tipo: media per ora delle ultime 2 settimane
                $hour = (int) date('G', $ora);
                $p = $profile[$id][$hour] ?? [0, 0.0, 0, 0.0];
                $profile[$id][$hour] = [$p[0] + (int) $row['tn'], $p[1] + (float) $row['ts'], $p[2] + (int) $row['hn'], $p[3] + (float) $row['hs']];
            }
        }
        foreach ($acc as $id => $buckets) {
            ksort($buckets);
            foreach ($buckets as $b => $s) {
                $series[$id][] = [$b, $s[0] ? round($s[1] / $s[0], 2) : null, $s[2] ? round($s[3] / $s[2], 1) : null];
            }
        }
        foreach ($profile as $id => $hoursOf) {
            $t = array_fill(0, 24, null);
            $h = array_fill(0, 24, null);
            foreach ($hoursOf as $hour => $p) {
                $t[$hour] = $p[0] ? round($p[1] / $p[0], 1) : null;
                $h[$hour] = $p[2] ? round($p[3] / $p[2]) : null;
            }
            $profile[$id] = ['t' => $t, 'h' => $h];
        }
    }
    foreach ($probes as $n => $probe) {
        $probes[$n] += $today[$probe['id']] ?? ['tmin' => null, 'tmax' => null, 'hmin' => null, 'hmax' => null];
    }
    $bridges = casa_query('SELECT COUNT(*) FROM casa_dispositivi WHERE casa = ? AND attivo = 1 AND device_id LIKE ?',
        [(int) $house, CASA_BRIDGE_PREFIX . '%'])->fetchColumn();
    return ['span' => $hours, 'now' => $now, 'since' => $since, 'bucket' => $bucket, 'sensors' => $probes, 'series' => (object) $series,
        'profile' => (object) $profile, 'rooms' => casa_rooms($house), 'days' => $first === null ? 0 : round(($now - $first) / 86400, 1),
        'bridge' => (int) $bridges > 0, 'humidHigh' => CASA_HUMID_HIGH, 'pi' => casa_pi_extra($house, $now)];
}

function casa_set_probe_room($house, $id, $room) {
    if ($room !== null && !casa_room($house, (int) $room)) {
        throw new InvalidArgumentException('Stanza non trovata');
    }
    casa_query('UPDATE casa_dispositivi SET stanza_sonda = ? WHERE device_id = ? AND casa = ?', [$room === null ? null : (int) $room, $id, (int) $house]);
}

// ---------------------------------------------------------------- Energia

// Linee della casa: quelle nel totale fanno il totale; i carichi sono le altre se ci sono (il totale viene da un
// contatore generale), altrimenti le stesse linee del totale.
function casa_energy_lines($house) {
    $rows = casa_query('SELECT c.device_id, c.canale, c.nome, c.nel_totale, d.nome AS dispositivo, d.stanza FROM casa_canali c
        JOIN casa_dispositivi d ON d.device_id = c.device_id WHERE d.casa = ? AND d.attivo = 1', [(int) $house])->fetchAll();
    $lines = [];
    foreach ($rows as $row) {
        $lines[$row['device_id'] . ':' . $row['canale']] = ['name' => $row['nome'], 'device' => $row['dispositivo'],
            'room' => $row['stanza'] === null ? null : (int) $row['stanza'], 'total' => (bool) $row['nel_totale']];
    }
    $meters = array_filter($lines, function ($l) { return $l['total']; });
    $loads = array_filter($lines, function ($l) { return !$l['total']; });
    return [$lines, $meters, $loads ?: $meters, (bool) $loads && (bool) $meters];
}

function casa_line_name(array $l) {
    return $l['name'] === '' || $l['name'] === $l['device'] ? $l['device'] : $l['device'] . ' · ' . $l['name'];
}

// Totale della casa ora per ora (Wh = W medi di quell'ora; picco = somma dei picchi) dalle linee nel totale.
function casa_total_hours($house, array $meters, $since, $until) {
    $hours = [];
    foreach (casa_query('SELECT device_id, canale, ora, i, pk FROM casa_ore WHERE casa = ? AND ora >= ? AND ora < ?',
        [(int) $house, $since, $until])->fetchAll() as $row) {
        if (!isset($meters[$row['device_id'] . ':' . $row['canale']])) {
            continue;
        }
        $ora = (int) $row['ora'];
        $v = $hours[$ora] ?? [0.0, 0.0];
        $hours[$ora] = [$v[0] + (float) $row['i'], $v[1] + (float) $row['pk']];
    }
    ksort($hours);
    return $hours;
}

// Fondo notturno di una notte: il minimo delle ore 2, 3 e 4 (W medi).
function casa_night_floor(array $hours, $day) {
    $values = [];
    foreach ([2, 3, 4] as $h) {
        $t = mktime($h, 0, 0, (int) date('n', $day), (int) date('j', $day), (int) date('Y', $day));
        if (isset($hours[$t])) {
            $values[] = $hours[$t][0];
        }
    }
    return $values ? min($values) : null;
}

function casa_last_floors(array $hours, $today, $nights) {
    $out = [];
    for ($n = $nights; $n >= 1; $n--) {
        $day = strtotime(date('Y-m-d', $today - $n * 86400 + 43200));
        $out[] = [date('Y-m-d', $day), casa_night_floor($hours, $day)];
    }
    return $out;
}

// Stand-by di ogni carico, come il bridge: mediana del minimo orario nelle ore col relè acceso tutta l'ora
// (o in tutte le ore misurate se il dispositivo non dice il relè), ultimi 14 giorni, almeno 3 ore. Un carico che
// non scende mai sotto il 60% del suo massimo non ha stand-by (0: conta sempre come in funzione).
// Il valore va in casa_canali.sb: chi manda i campioni lo usa per contarli sopra la soglia.
function casa_standby_of(array $rows) {
    $mins = [];
    $work = 0.0;
    foreach ($rows as $row) {
        $work = max($work, (float) $row['pk']);
        $nk = (int) $row['nk'];
        if ($nk === 0 || ((int) $row['nr'] === $nk && $nk === (int) $row['n'])) {
            $mins[] = (float) $row['wmin'];
        }
    }
    if (count($mins) < 3) {
        return null;
    }
    $s = casa_median($mins);
    return $s > 0.6 * $work ? 0.0 : round($s, 1);
}

function casa_standby_levels($house, array $loads, $now) {
    $rows = [];
    foreach (casa_query('SELECT device_id, canale, wmin, pk, n, nk, nr FROM casa_ore WHERE casa = ? AND ora >= ? AND ora < ? AND wmin IS NOT NULL',
        [(int) $house, casa_hour_start($now) - 14 * 86400, casa_hour_start($now)])->fetchAll() as $row) {
        $key = $row['device_id'] . ':' . $row['canale'];
        if (isset($loads[$key])) {
            $rows[$key][] = $row;
        }
    }
    $out = [];
    foreach ($rows as $key => $list) {
        $s = casa_standby_of($list);
        if ($s !== null) {
            $out[$key] = $s;
            list($id, $channel) = explode(':', $key, 2);
            casa_query('UPDATE casa_canali SET sb = ? WHERE device_id = ? AND canale = ?', [$s, $id, (int) $channel]);
        }
    }
    return $out;
}

// All'inizio di ogni ora, per la linea che manda il primo campione: lo stand-by resta aggiornato anche se
// nessuno apre Energia (sulle ore complete, quella in corso esclusa).
function casa_refresh_standby($id, $channel, $hour) {
    $s = casa_standby_of(casa_query('SELECT wmin, pk, n, nk, nr FROM casa_ore WHERE device_id = ? AND canale = ? AND ora >= ? AND ora < ? AND wmin IS NOT NULL',
        [$id, (int) $channel, $hour - 14 * 86400, $hour])->fetchAll());
    if ($s !== null) {
        casa_query('UPDATE casa_canali SET sb = ? WHERE device_id = ? AND canale = ?', [$s, $id, (int) $channel]);
    }
    return $s;
}

function casa_energia_view($house, $span, $now) {
    $hours = CASA_SPANS[$span] ?? 24;
    $end = casa_hour_start($now) + 3600;
    $since = $end - $hours * 3600;
    $prices = casa_prices($house);
    $price = casa_price_at($prices, $now);
    list($lines, $meters, $loads, $metered) = casa_energy_lines($house);
    $names = casa_room_names($house);
    $roomName = function ($room) use ($names) { return $room !== null && isset($names[$room]) ? $names[$room] : null; };

    // Carichi, stanze e grafico del periodo.
    $perLine = [];
    $total = ['wh' => 0.0, 'eur' => 0.0];
    $chart = [];
    $step = $hours <= 168 ? 3600 : ($hours <= 720 ? 86400 : 0);   // 1 anno: per mese
    $standby = casa_standby_levels($house, $loads, $now);
    // Tempo dei carichi, solo nelle ore misurate da quando il sito conta i campioni (wmin presente):
    // ore col relè acceso (se il dispositivo lo dice) e ore in funzione sopra lo stand-by.
    $time = [];
    foreach (casa_query('SELECT device_id, canale, ora, i, wmin, n, nk, nr, na FROM casa_ore WHERE casa = ? AND ora >= ? AND ora < ?',
        [(int) $house, $since, $end])->fetchAll() as $row) {
        $key = $row['device_id'] . ':' . $row['canale'];
        if (!isset($lines[$key])) {
            continue;
        }
        $wh = (float) $row['i'];
        $p = casa_price_at($prices, (int) $row['ora']);
        $eur = $p === null ? 0.0 : $wh / 1000 * $p;
        if (isset($loads[$key])) {
            $v = $perLine[$key] ?? ['wh' => 0.0, 'eur' => 0.0];
            $perLine[$key] = ['wh' => $v['wh'] + $wh, 'eur' => $v['eur'] + $eur];
            if ($row['wmin'] !== null && (int) $row['n'] > 0) {
                $t = $time[$key] ?? ['h' => 0, 'on' => 0.0, 'known' => 0, 'act' => 0.0];
                $nk = (int) $row['nk'];
                $time[$key] = ['h' => $t['h'] + 1, 'on' => $t['on'] + ($nk ? (int) $row['nr'] / $nk : 0), 'known' => $t['known'] + ($nk ? 1 : 0),
                    'act' => $t['act'] + (int) $row['na'] / (int) $row['n']];
            }
        }
        if (isset($meters[$key])) {
            $total['wh'] += $wh;
            $total['eur'] += $eur;
            $ora = (int) $row['ora'];
            $slot = $step === 3600 ? $ora : ($step === 86400 ? strtotime(date('Y-m-d', $ora)) : strtotime(date('Y-m-01', $ora)));
            $chart[$slot] = ($chart[$slot] ?? 0.0) + $wh;
        }
    }
    ksort($chart);
    $ranking = [];
    $rooms = [];
    foreach ($perLine as $key => $v) {
        $l = $lines[$key];
        $t = $time[$key] ?? null;
        $ranking[] = ['name' => casa_line_name($l), 'room' => $roomName($l['room']), 'wh' => round($v['wh']), 'eur' => round($v['eur'], 2),
            'share' => $total['wh'] > 0 ? (int) round(100 * $v['wh'] / $total['wh']) : null,
            // ore misurate, accesa (null se il relè non è noto in tutte), in funzione, stand-by in W (null: non ancora calcolato)
            'measuredH' => $t ? $t['h'] : 0, 'onH' => $t && $t['known'] === $t['h'] ? round($t['on'], 1) : null,
            'activeH' => $t ? round($t['act'], 1) : null, 'standbyW' => $standby[$key] ?? null];
        $r = $roomName($l['room']) ?? 'Senza stanza';
        $old = $rooms[$r] ?? ['name' => $r, 'wh' => 0.0, 'eur' => 0.0];
        $rooms[$r] = ['name' => $r, 'wh' => $old['wh'] + $v['wh'], 'eur' => $old['eur'] + $v['eur']];
    }
    usort($ranking, function ($a, $b) { return $b['wh'] <=> $a['wh']; });
    $rooms = array_map(function ($r) use ($total) {
        return ['name' => $r['name'], 'wh' => round($r['wh']), 'eur' => round($r['eur'], 2),
            'share' => $total['wh'] > 0 ? (int) round(100 * $r['wh'] / $total['wh']) : null];
    }, array_values($rooms));
    usort($rooms, function ($a, $b) { return $b['wh'] <=> $a['wh']; });
    $unmeasured = $metered ? max(0.0, $total['wh'] - array_sum(array_column($perLine, 'wh'))) : null;

    // Ultimi 28 giorni ora per ora: fondo notturno, giorno tipo, settimane a confronto, picchi.
    $today = strtotime(date('Y-m-d', $now));
    $hist = casa_total_hours($house, $meters, $today - 28 * 86400, casa_hour_start($now));
    $floors = casa_last_floors($hist, $today, 14);
    $floor = casa_median(array_values(array_filter(array_column($floors, 1), function ($v) { return $v !== null; })));
    $todayFloor = casa_night_floor($hist, $today);
    $typical = ['feriali' => array_fill(0, 24, [0.0, 0]), 'festivi' => array_fill(0, 24, [0.0, 0])];
    $week = 0.0;
    $before = 0.0;
    foreach ($hist as $ora => $v) {
        $k = casa_holiday($ora) ? 'festivi' : 'feriali';
        $h = (int) date('G', $ora);
        $typical[$k][$h] = [$typical[$k][$h][0] + $v[0], $typical[$k][$h][1] + 1];
        if ($ora >= $today - 7 * 86400 && $ora < $today) {
            $week += $v[0];
        } elseif ($ora >= $today - 14 * 86400 && $ora < $today - 7 * 86400) {
            $before += $v[0];
        }
    }
    foreach ($typical as $k => $list) {
        $typical[$k] = array_map(function ($x) { return $x[1] ? (int) round($x[0] / $x[1]) : null; }, $list);
    }
    $peaks = [];
    foreach ($hist as $ora => $v) {
        if ($ora >= $since) {
            $peaks[] = ['t' => $ora, 'w' => (int) round($v[1])];
        }
    }
    usort($peaks, function ($a, $b) { return $b['w'] <=> $a['w']; });
    $opts = casa_query('SELECT potenza, avvisi_en FROM casa_case WHERE id = ?', [(int) $house])->fetch();
    $limit = $opts && $opts['potenza'] !== null ? (int) $opts['potenza'] : null;
    $near = $limit ? count(array_filter($hist, function ($v) use ($limit) { return $v[1] >= 0.9 * $limit; })) : null;

    // Consigli, con la stima in euro all'anno dove si può.
    $tips = [];
    if ($floor !== null && $floor >= 30) {
        $tips[] = ['kind' => 'fondo', 'eur' => $price === null ? null : (int) round($floor * 8.76 * $price),
            'text' => 'Di notte la casa non scende sotto ' . round($floor) . ' W: frigorifero, modem e apparecchi in stand-by. Ogni 10 W in meno sono '
                . ($price === null ? 'circa 88 kWh' : 'circa ' . round(87.6 * $price) . ' €') . ' all\'anno.'];
    }
    if ($ranking && $ranking[0]['share'] !== null && $ranking[0]['share'] >= 25 && count($ranking) > 1) {
        $tips[] = ['kind' => 'primo', 'eur' => null, 'text' => "{$ranking[0]['name']} da solo fa il {$ranking[0]['share']}% dei consumi del periodo."];
    }
    if ($unmeasured !== null && $total['wh'] > 0 && $unmeasured / $total['wh'] >= 0.3) {
        $tips[] = ['kind' => 'nonmisurato', 'eur' => null,
            'text' => 'Il ' . round(100 * $unmeasured / $total['wh']) . '% dei consumi non passa da nessuna presa misurata: forno, piano cottura, scaldabagno o luci.'];
    }
    if ($before > 0 && $week > 1.2 * $before && $week - $before > 2000) {
        $tips[] = ['kind' => 'aumento', 'eur' => null,
            'text' => 'Negli ultimi 7 giorni ' . round(($week - $before) / 1000, 1) . ' kWh in più dei 7 precedenti (+' . round(100 * ($week / $before - 1)) . '%).'];
    }
    if ($near) {
        $tips[] = ['kind' => 'picchi', 'eur' => null, 'text' => "In $near ore degli ultimi 28 giorni la casa ha superato il 90% della potenza del contratto."];
    }
    // Prese accese a vuoto: relè chiuso per almeno metà delle ore misurate, ma il carico lavora poco (le 2 che costano di più).
    $idleTips = [];
    foreach ($ranking as $r) {
        if ($r['onH'] === null || !$r['standbyW'] || $r['standbyW'] < 1 || $r['measuredH'] < 12) {
            continue;
        }
        $idle = $r['onH'] - $r['activeH'];
        $kwhYear = $r['standbyW'] * $idle / $r['measuredH'] * 8.76;
        // 15 kWh l'anno: lascia fuori il frigo (1-2 W tra un ciclo e l'altro), resta per decoder, TV e simili
        if ($idle >= 0.5 * $r['measuredH'] && $kwhYear >= 15) {
            $idleTips[] = ['kind' => 'vuoto', 'kwh' => $kwhYear, 'eur' => $price === null ? null : (int) round($kwhYear * $price),
                'text' => "{$r['name']}: presa accesa " . str_replace('.', ',', (string) $r['onH']) . ' h ma in funzione solo '
                    . str_replace('.', ',', (string) $r['activeH']) . ' h. Il resto del tempo assorbe ' . str_replace('.', ',', (string) $r['standbyW'])
                    . ' W di stand-by: circa ' . round($kwhYear) . ' kWh all\'anno. Spegnerla quando non serve li risparmia.'];
        }
    }
    usort($idleTips, function ($a, $b) { return $b['kwh'] <=> $a['kwh']; });
    foreach (array_slice($idleTips, 0, 2) as $tip) {
        unset($tip['kwh']);
        $tips[] = $tip;
    }
    return ['span' => $hours, 'now' => $now, 'since' => $since, 'end' => $end, 'step' => $step, 'price' => $price, 'priced' => (bool) $prices,
        'total' => ['wh' => (int) round($total['wh']), 'eur' => $prices ? round($total['eur'], 2) : null, 'w' => (int) round($total['wh'] / $hours)],
        'chart' => array_map(null, array_keys($chart), array_map('round', array_values($chart))),
        'ranking' => $ranking, 'rooms' => $rooms, 'unmeasured' => $unmeasured === null ? null : (int) round($unmeasured), 'metered' => $metered,
        'floor' => ['w' => $floor === null ? null : (int) round($floor), 'today' => $todayFloor === null ? null : (int) round($todayFloor), 'nights' => $floors,
            'kwhYear' => $floor === null ? null : (int) round($floor * 8.76), 'eurYear' => $floor === null || $price === null ? null : (int) round($floor * 8.76 * $price)],
        'typical' => $typical, 'week' => ['wh' => (int) round($week), 'before' => (int) round($before)],
        'peaks' => array_slice($peaks, 0, 5), 'limit' => $limit, 'near' => $near, 'tips' => $tips,
        'alerts' => !$opts || (bool) $opts['avvisi_en'], 'lines' => count($lines), 'pi' => casa_pi_extra($house, $now)];
}

function casa_set_energy_options($house, $limit, $alerts) {
    if ($limit !== null && ($limit < 1000 || $limit > 30000)) {
        throw new InvalidArgumentException('Potenza del contratto non valida: da 1000 a 30000 W');
    }
    casa_query('UPDATE casa_case SET potenza = ?, avvisi_en = ? WHERE id = ?', [$limit === null ? null : (int) $limit, $alerts ? 1 : 0, (int) $house]);
}

// Controllo giornaliero (dal cron del sito, una volta al giorno dopo le 8): fondo notturno salito e carichi di ieri
// molto sopra la loro media. Va negli eventi e nell'email degli avvisi dell'account.
function casa_energy_check($owner, $now) {
    if ((int) date('G', $now) < CASA_ALERT_HOUR) {
        return 0;
    }
    $day = date('Y-m-d', $now);
    $sent = 0;
    foreach (casa_houses((int) $owner) as $house) {
        $row = casa_query('SELECT energia_d, avvisi_en FROM casa_case WHERE id = ?', [(int) $house['id']])->fetch();
        if (!$row || $row['energia_d'] === $day) {
            continue;
        }
        casa_query('UPDATE casa_case SET energia_d = ? WHERE id = ?', [$day, (int) $house['id']]);
        if (!(int) $row['avvisi_en']) {
            continue;
        }
        $lines = casa_energy_findings((int) $house['id'], $now);
        if (!$lines) {
            continue;
        }
        foreach ($lines as $line) {
            casa_event('energia-' . $house['id'], $now, $line);
        }
        $email = casa_query('SELECT email FROM casa_avvisi WHERE utente = ?', [(int) $owner])->fetchColumn();
        if ($email) {
            casa_mail($email, "{$house['name']}: " . $lines[0], implode("\n", $lines) . "\n\nDettagli nel pannello Consumi › Energia.\n");
        }
        $sent++;
    }
    return $sent;
}

function casa_energy_findings($house, $now) {
    list($lines, $meters, $loads) = casa_energy_lines($house);
    casa_standby_levels($house, $loads, $now);   // una volta al giorno anche se nessuno apre Energia
    if (!$meters) {
        return [];
    }
    $today = strtotime(date('Y-m-d', $now));
    $hist = casa_total_hours($house, $meters, $today - 15 * 86400, $today + 6 * 3600);
    $out = [];
    $floor = casa_median(array_values(array_filter(array_column(casa_last_floors($hist, $today, 14), 1), function ($v) { return $v !== null; })));
    $last = casa_night_floor($hist, $today);
    if ($floor !== null && $last !== null && $last >= 1.3 * $floor && $last - $floor >= 20) {
        $out[] = 'Stanotte il consumo di fondo è salito a ' . round($last) . ' W (di solito ' . round($floor) . ' W): qualcosa è rimasto acceso?';
    }
    // Ieri contro la media dei 7 giorni prima, carico per carico.
    $yesterday = $today - 86400;
    $days = [];
    foreach (casa_query('SELECT device_id, canale, ora, i FROM casa_ore WHERE casa = ? AND ora >= ? AND ora < ?',
        [(int) $house, $today - 8 * 86400, $today])->fetchAll() as $row) {
        $key = $row['device_id'] . ':' . $row['canale'];
        if (!isset($loads[$key])) {
            continue;
        }
        $k = (int) $row['ora'] >= $yesterday ? 'ieri' : 'prima';
        $days[$key][$k] = ($days[$key][$k] ?? 0.0) + (float) $row['i'];
    }
    foreach ($days as $key => $v) {
        $y = $v['ieri'] ?? 0.0;
        $avg = ($v['prima'] ?? 0.0) / 7;
        if ($avg > 0 && $y >= 2 * $avg && $y - $avg >= 1000) {
            $out[] = casa_line_name($lines[$key]) . ': ieri ' . round($y / 1000, 1) . ' kWh, di solito ' . round($avg / 1000, 1) . ' kWh al giorno.';
        }
    }
    return $out;
}
