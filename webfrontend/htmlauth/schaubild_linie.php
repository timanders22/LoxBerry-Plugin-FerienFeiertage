<?php
/** Schaubild der Linie: was gezeigt und bedient wird. Zeichnen, Pruefen und Senden macht schaubild.php. */
if (!function_exists('fer_config')) {
    $fer_sb_dir = basename(dirname(__DIR__)) === 'plugins' ? dirname(__DIR__, 3) . '/html/plugins/' . basename(__DIR__) : dirname(__DIR__) . '/html';
    require_once $fer_sb_dir . '/ferien_lib.php';
}
if (PHP_SAPI !== 'cli' && realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) { http_response_code(403); exit; }

if (!function_exists('fer_schaubild')) {

function fer_schaubild_upgrade()
{
    $m = fer_paths()['datadir'] . '.upgrade_laeuft';
    clearstatcache(true, $m);
    return is_file($m) && time() - (int) @filemtime($m) < 3600;
}

/** Eintraege einer Liste als Strecken ab $von; $ohne_urlaub laesst den in die Ferien uebernommenen Urlaub weg. */
function fer_schaubild_strecken(array $liste, $art, $von, $bis, $ohne_urlaub = false)
{
    $aus = array();
    foreach ($liste as $e) {
        if (($ohne_urlaub && !empty($e['urlaub'])) || $e['bis'] < $von || $e['von'] > $bis) { continue; }
        $a = strtotime($e['von']);
        $b = strtotime($e['bis']);
        $aus[] = array('von' => $a, 'bis' => strtotime($e['bis'] . ' +1 day') - 60, 'art' => $art, 'text' => $e['name']);
    }
    return $aus;
}

/** Zusammenhaengende freie Zeiten ab heute, die Brueckentage enthalten: array(von, bis, Brueckentage, Tage). */
function fer_schaubild_bruecken($d, array $c, array $tage, $heute)
{
    $aus = array();
    $frei = function ($t) use ($d, $c, $tage, $heute) { return $t >= $heute && (isset($tage[$t]) || fer_frei_ohne_ferien($d, $t, $c)); };
    $zuletzt = '';
    foreach (array_keys($tage) as $t) {
        if ($t <= $zuletzt) { continue; }
        $a = $t;
        $b = $t;
        $n = 1;
        for ($i = 0; $i < 60 && $frei($v = date('Y-m-d', strtotime($a . ' -1 day'))); $i++) { $a = $v; }
        for ($i = 0; $i < 60 && $frei($v = date('Y-m-d', strtotime($b . ' +1 day'))); $i++) { $b = $v; $n += isset($tage[$v]) ? 1 : 0; }
        $aus[] = array($a, $b, $n, (int) round((strtotime($b) - strtotime($a)) / 86400) + 1);
        $zuletzt = $b;
    }
    return $aus;
}

function fer_schaubild_in($tage) { return $tage === 1 ? fer_t('BILD.MORGEN') : sprintf(fer_t('BILD.IN_TAGEN'), $tage); }

/** Karte des naechsten oder laufenden Eintrags. */
function fer_schaubild_naechster(array $liste, $titel, $heute, array $L, $ohne_urlaub = false)
{
    foreach ($liste as $e) {
        if ($e['bis'] < $heute || ($ohne_urlaub && !empty($e['urlaub']))) { continue; }
        $a = strtotime($e['von']);
        $b = strtotime($e['bis']);
        $in = (int) round(($a - strtotime($heute)) / 86400);
        $werte = array(array(fer_t('BILD.AM'), schaubild_wochentag($a, $L) . ' ' . date('d.m.Y', $a)));
        if ($b > $a) {
            $werte = array(array(fer_t('BILD.VON'), date('d.m.Y', $a)), array(fer_t('BILD.BIS'), date('d.m.Y', $b)), array(fer_t('BILD.DAUER'), sprintf(fer_t('BILD.TAGE'), (int) round(($b - $a) / 86400) + 1)));
        }
        array_unshift($werte, array(fer_t('BILD.NAME'), $e['name']));
        return array('name' => $titel, 'lage' => $in <= 0 ? 'an' : 'aus', 'text' => $in > 0 ? fer_schaubild_in($in) : fer_t($b > $a ? 'BILD.LAEUFT' : 'BILD.HEUTE_TEXT'), 'werte' => $werte);
    }
    return array('name' => $titel, 'lage' => 'weg', 'text' => fer_t('BILD.KEINER'));
}

function fer_schaubild_tag($d, $tag, $titel, array $c)
{
    $t = fer_day($d, $tag, $c);
    $werte = array();
    foreach (array('feiertag' => 'TX.FEIERTAG', 'ferien' => 'BILD.L_FERIEN', 'urlaub' => 'BILD.L_URLAUB') as $k => $n) {
        if ($t[$k] && !($k === 'ferien' && $t['urlaub'] && $t['ferien_name'] === $t['urlaub_name'])) { $werte[] = array(fer_t($n), $t[$k . '_name']); }
    }
    if ($t['wochenende']) { $werte[] = array(fer_t('BILD.WOCHENENDE'), fer_t('BILD.JA')); }
    if ($t['bruecke'] && !empty($c['bridge'])) { $werte[] = array(fer_t('BILD.BRUECKENTAG'), fer_t('BILD.JA')); }
    if ($t['schulfrei']) { $werte[] = array(fer_t('BILD.AM_STUECK'), sprintf(fer_t('BILD.TAGE'), $t['freitage'])); }
    return array('name' => $titel, 'lage' => $t['schulfrei'] ? 'an' : 'aus', 'text' => fer_t($t['schulfrei'] ? 'BILD.FREI' : 'BILD.SCHULTAG'), 'werte' => $werte);
}

function fer_schaubild()
{
    $zone = fer_zone_an();
    try { return fer_schaubild_innen(); } finally { fer_zone_aus($zone); }
}

function fer_schaubild_innen()
{
    $L = fer_schaubild_linie();
    $c = fer_config();
    $d = fer_data_innen();
    $heute = date('Y-m-d');
    $von = date('Y-m-01');
    $ende = date('Y-m-d', strtotime($von . ' +12 months'));
    $letzter = date('Y-m-d', strtotime($ende . ' -1 day'));
    $da = !empty($d['quelle_da']);
    $spuren = array();
    if ($da || $d['ferien'] || $d['feiertage'] || $d['urlaub']) {
        $spuren[] = array('name' => fer_t('BILD.L_FERIEN'), 'strecken' => fer_schaubild_strecken($d['ferien'], 0, $von, $letzter, true));
        if ($d['ferien2']) { $spuren[] = array('name' => fer_t('BILD.L_FERIEN'), 'unter' => (string) $c['subdivision2'], 'strecken' => fer_schaubild_strecken($d['ferien2'], 1, $von, $letzter)); }
        $spuren[] = array('name' => fer_t('BILD.L_FEIERTAGE'), 'strecken' => fer_schaubild_strecken($d['feiertage'], 2, $von, $letzter));
        $spuren[] = array('name' => fer_t('BILD.L_URLAUB'), 'strecken' => fer_schaubild_strecken($d['urlaub'], 3, $von, $letzter));
    }
    $mit = !empty($c['bridge']);
    $tage = array();
    $strecken = array();
    for ($t = $heute; $mit && $da && $t <= $letzter; $t = date('Y-m-d', strtotime($t . ' +1 day'))) {
        if (!fer_bridge($d, $t, $c)) { continue; }
        $tage[$t] = 1;
        $strecken[] = array('von' => $t, 'bis' => $t, 'name' => fer_t('BILD.BRUECKENTAG'));
    }
    $bruecken = fer_schaubild_bruecken($d, $c, $tage, $heute);
    $balken = array();
    foreach ($bruecken as $b) {
        $zeit = schaubild_wochentag(strtotime($b[0]), $L) . ' ' . date('d.m.', strtotime($b[0])) . '–' . schaubild_wochentag(strtotime($b[1]), $L) . ' ' . date('d.m.', strtotime($b[1]));
        $balken[] = array('name' => date('d.m.', strtotime($b[0])), 'text' => $zeit, 'wert' => $b[3], 'teile' => array(array(fer_t('BILD.OHNEHIN'), $b[3] - $b[2]), array(fer_t('BILD.EINSATZ'), $b[2])));
    }
    if ($mit && $spuren) { $spuren[] = array('name' => fer_t('BILD.L_BRUECKEN'), 'strecken' => fer_schaubild_strecken($strecken, 4, $von, $letzter)); }
    $karten = array();
    if ($spuren) {
        $karten[] = fer_schaubild_tag($d, $heute, fer_t('BILD.HEUTE'), $c);
        $karten[] = fer_schaubild_tag($d, date('Y-m-d', strtotime('+1 day')), fer_t('BILD.MORGEN_KARTE'), $c);
        $karten[] = fer_schaubild_naechster($d['ferien'], fer_t('BILD.N_FERIEN'), $heute, $L, true);
        $karten[] = fer_schaubild_naechster($d['feiertage'], fer_t('BILD.N_FEIERTAG'), $heute, $L);
        $karten[] = fer_schaubild_naechster($d['urlaub'], fer_t('BILD.N_URLAUB'), $heute, $L);
        if ($mit) {
            $k = fer_schaubild_naechster($strecken, fer_t('BILD.N_BRUECKE'), $heute, $L);
            if ($bruecken) { $k['werte'] = array($k['werte'][1], array(fer_t('BILD.ERGIBT'), sprintf(fer_t('BILD.ERGIBT_W'), $bruecken[0][3], $bruecken[0][2]))); }
            $karten[] = $k;
        }
    }
    $hinweis = '';
    if (!$da) { $hinweis = fer_t('BILD.OHNE_DATEN'); }
    elseif (!empty($d['bis']) && $d['bis'] < $letzter) { $hinweis = sprintf(fer_t('BILD.REICHT_NUR'), date('d.m.Y', strtotime($d['bis']))); }
    $stand = $da ? strtotime((string) $d['stand_ok']) : false;
    $kopf = fer_vorlage_kopf();
    $http = (int) $c['endpunkt_ein'] === 1 && is_string($c['aktionstoken']) && $c['aktionstoken'] !== '' ? $kopf['address'] . '?%s=1&token=' . rawurlencode($c['aktionstoken']) : '';
    $modus = fer_tts($c)['mode'];
    $regler = array();
    if ($mit) {
        $regler[] = array('id' => 'bridge_mode', 'name' => fer_t('T12.BRUECKENMODUS'), 'einstellung' => true, 'art' => 'auswahl', 'wert' => (string) $c['bridge_mode'],
            'werte' => array('klassisch' => fer_t('BILD.M_KLASSISCH'), 'erweitert' => fer_t('BILD.M_ERWEITERT')), 'hilfe' => fer_t('BILD.H_MODUS'));
        if ($c['bridge_mode'] === 'erweitert') {
            $regler[] = array('id' => 'bridge_luecke', 'name' => fer_t('BILD.R_LUECKE'), 'einstellung' => true, 'art' => 'ganz', 'min' => 1, 'max' => 4, 'wert' => (int) $c['bridge_luecke'], 'hilfe' => fer_t('BILD.H_LUECKE'));
        }
    }
    $regler[] = array('id' => 'testpush', 'name' => fer_t('BILD.R_TESTPUSH'), 'befehl' => 'testpush', 'rueckmeldung' => false, 'hilfe' => fer_t('BILD.H_TESTPUSH')) + ($http !== '' ? array('http' => sprintf($http, 'ptest')) : array());
    $regler[] = array('id' => 'ansage', 'name' => fer_t('BILD.R_ANSAGE'), 'befehl' => 'ansage', 'rueckmeldung' => false, 'hilfe' => fer_t('BILD.H_ANSAGE'),
        'sperre' => in_array($modus, array('aus', 'audioserver'), true) ? ansage_kennung_text(strtoupper($modus), fer_ansage_k()) : '') + ($http !== '' ? array('http' => sprintf($http, 'say')) : array());
    return array('stand' => $stand === false ? null : $stand, 'alt_ab' => 3 * FER_ABRUF_TAKT, 'hinweis' => $hinweis, 'regler' => $regler, 'teile' => array(
        array('art' => 'zeitleiste', 'id' => 'jahr', 'titel' => fer_t('BILD.T_JAHR'), 'text' => fer_t('BILD.X_JAHR'), 'von' => strtotime($von), 'bis' => strtotime($ende), 'jetzt' => time(), 'spuren' => $spuren, 'leer' => fer_t('BILD.LEER')),
        array('art' => 'karten', 'id' => 'naechste', 'titel' => fer_t('BILD.T_NAECHSTE'), 'karten' => $karten, 'leer' => fer_t('BILD.LEER')),
        array('art' => 'balken', 'id' => 'bruecken', 'titel' => fer_t('BILD.T_BRUECKEN'), 'text' => fer_t('BILD.X_BRUECKEN'), 'einheit' => fer_t('BILD.E_TAGE'), 'balken' => $balken, 'legende' => array(0 => fer_t('BILD.OHNEHIN'), 1 => fer_t('BILD.EINSATZ')), 'leer' => fer_t($mit ? 'BILD.LEER_BRUECKEN' : 'BILD.BRUECKEN_AUS'))));
}

function fer_schaubild_setzen($k, $w)
{
    if (fer_schaubild_upgrade()) { return fer_t('BILD.G_UPDATE'); }
    $p = fer_paths();
    $c = fer_config();
    $c[$k] = $w;
    if (!fer_config_speichern($c)) { return sprintf(fer_t('MELD.SPEICHERN_FEHL'), $p['config']); }
    fer_zweitschrift_ziehen($p['config'], $p['backup'], $c, array('aktionstoken'));
    return true;
}

function fer_schaubild_linie()
{
    static $L = null;
    if ($L !== null) { return $L; }
    $L = array(
        't' => 'fer_t',
        'titel' => 'Ferien und Feiertage',
        'bild' => 'fer_schaubild',
        'cfg' => 'fer_config',
        'speichern' => function ($block) { return fer_schaubild_setzen('schaubild', $block); },
        'einstellen' => function ($id, $wert) {
            if (!in_array($id, array('bridge_mode', 'bridge_luecke'), true)) { return fer_t('BILD.G_UNBEKANNT'); }
            list($ok, $w, $grund) = fer_wert_pruefen($id, $wert);
            if (!$ok) { return $grund; }
            $r = fer_schaubild_setzen($id, $w);
            if ($r === true) { @unlink(fer_tmpdir() . '/state.json'); }
            return $r;
        },
        'befehle' => function () {
            $p = fer_paths();
            $f = '';
            foreach (array($p['lbhome'] . '/bin/plugins/' . $p['plugin'], dirname(__DIR__, 2) . '/bin') as $o) { if ($f === '' && is_file($o . '/befehle_zuordnung.php')) { $f = $o . '/befehle_zuordnung.php'; } }
            if ($f === '') { return array(); }
            $z = require $f;
            $z['befehle']['testpush']['tun'] = function ($w, $t) {
                $r = fer_befehl_testpush('oberflaeche');
                return array($r['ok'], $r['ok'] ? '' : fer_t('BILD.G_SCHREIBEN'));
            };
            $z['befehle']['ansage']['tun'] = function ($w, $t) {
                $r = fer_befehl_ansage('oberflaeche');
                $satz = $r['ok'] ? '' : ansage_kennung_text((string) $r['r']['kennung'], fer_ansage_k());
                return array($r['ok'], $r['ok'] || $satz !== '' ? $satz : fer_t('BILD.G_ANSAGE'));
            };
            return $z;
        },
        'sperre' => function ($befehl, $wert) { return fer_schaubild_upgrade() ? fer_t('BILD.G_UPDATE') : ''; },
    );
    return $L;
}

}
return fer_schaubild_linie();
