<?php
/**
 * Ferien und Feiertage - Admin-Oberflaeche (v1.2.1)
 * Reiter: Einstellungen | MQTT | Einbindung in Loxone | Brueckentage |
 *         Kommende Ferien | Kommende Feiertage | Test | Logdateien
 * Kompatibel mit PHP 7.4 und PHP 8.x (LoxBerry 3.x/4.x).
 *
 * WICHTIG: LBWeb::lbheader() setzt SDK-GLOBALS (u.a. $cfg aus general.json als
 * stdClass) und wuerde gleichnamige Plugin-Variablen ueberschreiben - daher
 * tragen hier ALLE Variablen ein fe_-Praefix.
 */

require_once __DIR__ . '/eingaben.php';
eingaben_pruefen(array('own_bis' => 1, 'own_name' => 1, 'own_typ' => 1, 'own_von' => 1, 'tts_ziel_art' => 1, 'tts_ziel_ein' => 1,
    'tts_ziel_laut' => 1, 'tts_ziel_loeschen' => 1, 'tts_ziel_sprache' => 1, 'tts_ziel_wo' => 1));
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);
ini_set('display_errors', '0');

/* Pfade - EINE Quelle fuer Oberflaeche und Bibliothek (Gruppe 19, 1.2.28, FE2 b / N3; Bauart Abfahrts-Assistent seit
 * 1.6.13). Bis 1.2.27 definierte diese Seite eine eigene lb_wurzel_ermitteln() (ohne data/plugins und general.json)
 * VOR dem Laden der Bibliothek - wegen function_exists() gewann die schwache Fassung, und die strenge Wurzelpruefung der
 * Bibliothek wirkte hier nicht. Jetzt: die Bibliothek suchen (installiert unter html/plugins/<ordner>/, im Archiv neben
 * htmlauth/), laden, dann alle Pfade aus fer_paths(); das SDK (loxberry_system.php, loxberry_web.php) danach mit der
 * Wurzel aus fer_paths(). Den Fall "Bibliothek fehlt" faengt der Block weiter unten mit einem lesbaren Satz ab. */
$fe_lib_kand = array(
    dirname(dirname(dirname(__DIR__))) . '/html/plugins/' . basename(__DIR__) . '/ferien_lib.php',
    dirname(__DIR__) . '/html/ferien_lib.php',
);
foreach ($fe_lib_kand as $fe_cand) {
    if (is_file($fe_cand)) { require_once $fe_cand; break; }
}
$fe_lbhome = '';
$fe_plugin = 'ferien';
$fe_cfgfile = dirname(dirname(__DIR__)) . '/config/ferien.json';
$fe_bkfile = dirname(dirname(__DIR__)) . '/config/ferien.backup.json';
$fe_logfile = sys_get_temp_dir() . '/ferien-archiv/log/ferien.log';
if (function_exists('fer_paths')) {
    $fe_p = fer_paths();
    $fe_lbhome = $fe_p['lbhome'];
    $fe_plugin = $fe_p['plugin'];
    $fe_cfgfile = $fe_p['config'];
    $fe_bkfile = $fe_p['backup'];
    $fe_logfile = $fe_p['log'];
}
$fe_cfgdir = dirname($fe_cfgfile);
if ($fe_lbhome !== '') {
    $fe_sdk = $fe_lbhome . '/libs/phplib/loxberry_system.php';
    if (file_exists($fe_sdk)) {
        require_once $fe_sdk;
        require_once $fe_lbhome . '/libs/phplib/loxberry_web.php';
    }
}

/* ==================================================================
 * DIE HANDLER STEHEN VOR lbheader() - DAS IST BAUVORSCHRIFT
 * ==================================================================
 *
 * Stand der Kopf davor, war er beim Aufruf von header() schon
 * geschrieben - "Cannot modify header information", und der Knopf
 * "Einstellungen sichern" lieferte eine Seite mit angehaengtem JSON
 * statt einer Datei.
 *
 * Am PHP-CLI ist das unsichtbar: header() ist dort wirkungslos und
 * headers_sent() immer falsch. Und wer OHNE gueltiges Formularmerkmal
 * misst, wird vom Wachposten abgewiesen, bevor der Handler anlaeuft.
 * Beides hat den Fehler lange verdeckt.
 *
 * Reihenfolge: Bibliothek, Konfiguration, Wachposten, Reiterwahl,
 * ALLE Handler samt Downloads, dann erst lbheader(), dann HTML.
 * ================================================================== */
/* Fehlt die Bibliothek, hier abbrechen - und zwar mit einem Satz, den man
 * lesen kann.
 *
 * Bis 1.1.7 stand fuer diesen Fall weiter unten ein freundlicher Hinweis in
 * zwei Reitern ("Die Bibliothek des Plugins wurde nicht geladen"). Er war
 * unerreichbar: die Reiterleiste ruft fer_t() auf, und fer_t() steht in
 * genau der Bibliothek, die dann fehlt. Die Seite starb also lange vorher
 * mit "Call to undefined function fer_t()". Ein Sicherheitsnetz, das erst
 * hinter der Absturzstelle gespannt ist, ist keines.
 *
 * Der Text ist bewusst nicht uebersetzt: die Uebersetzung kaeme aus
 * derselben fehlenden Datei. */
if (!function_exists('fer_config')) {
    header('Content-Type: text/html; charset=utf-8');
    echo '<h2>Ferien und Feiertage</h2>'
       . '<p><b>Die Programmbibliothek <code>ferien_lib.php</code> wurde nicht gefunden.</b></p>'
       . '<p>Gesucht wurde in:</p><ul>';
    foreach ($fe_lib_kand as $fe_cand) {
        echo '<li><code>' . htmlspecialchars($fe_cand, ENT_QUOTES, 'UTF-8') . '</code></li>';
    }
    echo '</ul><p>Das Plugin ist damit nicht arbeitsfaehig. Bitte neu installieren; '
       . 'die Konfiguration bleibt dabei erhalten.</p>';
    exit;
}

/* Die Selbstheilung - EINE Entscheidung, hier nur aufgerufen.
 *
 * Bis 1.2.12 stand an dieser Stelle eine wortgleiche Abschrift der
 * Entscheidung aus fer_config(): "fehlt die Datei, ist sie leer oder '{}'".
 * Zwei Abschriften laufen auseinander, und beide entschieden nach der FORM
 * der Datei statt nach ihrem INHALT. Eine abgeschnittene ferien.json ist
 * weder leer noch "{}" - sie ging an beiden vorbei, und der Block weiter
 * unten ("Beim ersten Aufruf ein Token erzeugen") wuerfelte daraufhin ein
 * neues Aktionstoken und kopierte es ueber die Zweitschrift. Gemessen am
 * 18.09.2026 in WSL/Ubuntu unter PHP 8.3.6; die Einzelheiten stehen bei
 * fer_selbstheilung() in ferien_lib.php.
 *
 * Der function_exists-Vorbehalt ist der desselben Hauses wie in den
 * Handlern darunter: html/ und htmlauth/ liegen auf dem Geraet in
 * getrennten Baeumen, und ein Upgrade kann den einen vor dem anderen
 * erneuern. Fehlt die Funktion, wird NICHT geheilt - der Schutz faellt
 * geschlossen aus, statt auf die alte Bauart zurueckzufallen. */
/* C16 (1.2.16): die Bibliothek stellt beim Einbinden keine Zeitzone mehr ein;
 * diese Seite ist ein eigener Prozess und rechnet in Europe/Berlin. */
date_default_timezone_set('Europe/Berlin');

/* O4 (1.2.16): die Lage der Konfiguration VOR der Heilung festhalten. Die
 * Pflichtzeile "Konfiguration heil" im Reiter Test sah bis dahin nur den
 * Stand danach - eine geheilte Datei war immer heil. */
$fe_vor_heilung = function_exists('fer_konfig_lage') ? fer_konfig_lage() : null;
if (function_exists('fer_selbstheilung')) { fer_selbstheilung(); }

/* Die Zweitschrift wird an fuenf Stellen dieser Datei nachgezogen (die
 * fuenfte, "Einstellungen zurueckspielen", kam mit 1.2.14 dazu). Sie gehen
 * alle durch diesen einen Aufruf, damit die Wache nicht an einer von ihnen
 * vergessen wird: eine Zweitschrift MIT Aktionstoken darf nie durch
 * einen Stand OHNE ersetzt werden (fer_zweitschrift_ziehen(), ferien_lib.php).
 * Fehlt die Bibliothek, bleibt die Zweitschrift unangetastet. */
function fe_zweitschrift($quelle, $ziel, $stand)
{
    if (function_exists('fer_zweitschrift_ziehen')) {
        return fer_zweitschrift_ziehen($quelle, $ziel, (array) $stand, array('aktionstoken'));
    }
    return false;
}

$fe_saved = false; $fe_err = ''; $fe_note = ''; $fe_fehler = array();
/* X-2: $fe_x2 = die zurueckgekehrten Eingaben (GET nach der Umleitung),
 * $fe_x2neu = die Eingaben dieses POST nach einer Beanstandung, $fe_x2bean =
 * die Namen der beanstandeten Felder. */
$fe_x2 = null; $fe_x2neu = null; $fe_x2bean = array();
/* O3 (1.2.16): die Farbe einer Meldung folgt dem Ergebnis ('ok', 'warn',
 * 'err'); Hinweise, die keine Beanstandung einer Eingabe sind, stehen
 * getrennt. Bis 1.2.15 stand jede Meldung im gruenen Kasten - auch
 * "Abruf FEHLGESCHLAGEN" und "cache-fallback". */
$fe_note_art = 'ok'; $fe_hinweise = array();

/** Die Meldung zu einem Abruf - nach dem Ergebnis, nicht nach der Hoffnung. */
function fe_abruf_meldung($ok, $quelle)
{
    if ($quelle === 'frisch') { return array('ok', fer_t('MELD.ABRUF_FRISCH')); }
    if ($quelle === 'teilweise') { return array('warn', fer_t('MELD.ABRUF_TEILWEISE')); }
    if ($quelle === 'cache-fallback') { return array('warn', fer_t('MELD.ABRUF_ALT')); }
    return array('err', fer_t('MELD.ABRUF_FEHL'));
}

/* O1 (1.2.16): die Einmalmeldung fuer POST - Umleitung - GET. Sie liegt im
 * Datenordner (0600) und gilt 120 s; der GET liest sie genau einmal. */
function fe_einmal_datei() { return fer_datadir() . '/einmalmeldung.json'; }
function fe_einmal_schreiben($m)
{
    $m['zeit'] = time();
    return fer_json_schreiben(fe_einmal_datei(), $m, 0600);
}
function fe_einmal_lesen()
{
    $f = fe_einmal_datei();
    if (!is_file($f)) { return null; }
    $d = json_decode((string) @file_get_contents($f), true);
    @unlink($f);
    if (!is_array($d) || !isset($d['zeit']) || abs(time() - (int) $d['zeit']) > 120) { return null; }
    $liste = function ($l) {
        $o = array();
        foreach ((array) $l as $t) { if (is_string($t)) { $o[] = $t; } }
        return $o;
    };
    return array(
        'saved' => !empty($d['saved']),
        'err' => isset($d['err']) && is_string($d['err']) ? $d['err'] : '',
        'note' => isset($d['note']) && is_string($d['note']) ? $d['note'] : '',
        'note_art' => (isset($d['note_art']) && in_array($d['note_art'], array('ok', 'warn', 'err'), true)) ? $d['note_art'] : 'ok',
        'fehler' => $liste(isset($d['fehler']) ? $d['fehler'] : array()),
        'hinweise' => $liste(isset($d['hinweise']) ? $d['hinweise'] : array()),
        'eingaben' => fe_x2_pruefen(isset($d['eingaben']) ? $d['eingaben'] : null),
    );
}

/* X-2 (Regeln/04, Verbesserungsbau 01.10.2026): nach einer Beanstandung
 * stehen die eingetippten Werte wieder im Formular.
 *
 * fe_x2_felder()   - die Positivliste je Formular: Textfelder/Auswahlen und
 *                    Haken getrennt (ein Haken fehlt im POST, wenn er aus ist).
 * fe_x2_sammeln()  - liest die Eingaben aus $_POST, nur die der Liste.
 * fe_x2_pruefen()  - prueft, was aus der Einmalmeldung zurueckkommt.
 * fe_x2m()         - die Markierung eines beanstandeten Feldes.
 * fe_x2typ(), fe_x2zahl() - Zahlenfelder: ein beanstandeter Wert wie "abc"
 *                    liesse sich in einem type="number" nicht zeigen. */
function fe_x2_felder($form)
{
    if ($form === 'save') {
        $f = array('country', 'subdivision', 'lang', 'subdivision2', 'group', 'locality', 'bridge_mode',
                   'bridge_luecke', 'urlaub_vorlauf', 'ics_url', 'ics_typ', 'ics_filter', 'notify_time');
        for ($i = 0; $i < 6; $i++) {
            foreach (array('own_name', 'own_von', 'own_bis', 'own_typ') as $o) { $f[] = $o . '.' . $i; }
        }
        $h = array('school', 'public', 'local_holidays', 'bridge', 'typ_streng', 'halbtag_frei',
                   'notify_audio', 'notify_push', 'n_freetag', 'n_ferienstart', 'n_bridge', 'ics_jaehrlich',
                   'urlaub_als_ferien');
        /* Nr. 36 b, Stufe 2: die Felder der Sprachausgabe nennt das Modul
         * (ansage_x2_felder(), ohne die Sprechtoken); die Loeschhaken sind Haken. */
        foreach (ansage_x2_felder() as $fe_xn) {
            if (preg_match('/_token_loeschen\z/', $fe_xn)) { $h[] = $fe_xn; } else { $f[] = $fe_xn; }
        }
        /* 1.2.34: Tafel und HomePod dazu: ansage_regeln_formular() beanstandet sie, ohne Eintrag hier ging die Beanstandung samt Eingaben verloren. */
        $f[] = 'ansage_tafel_namen'; $f[] = 'ansage_homepod_geraet'; $h[] = 'ansage_tafel_ein'; $h[] = 'ansage_homepod_ein';
        /* 1.2.38 (Bestandspruefung 09.11.2026): ebenso die uebrigen Felder des Regelblocks (Ruhezeit, Sperre) -
         * ansage_regeln_formular() beanstandet sie, und ohne Eintrag kamen nach der Beanstandung die gespeicherten
         * Werte zurueck; der Haken "Ruhezeit" ist ein Haken (abgehakt = '0'). */
        foreach (ansage_regeln_x2_felder() as $fe_xn) {
            if ($fe_xn === 'ansage_ruhe_ein') { $h[] = $fe_xn; } else { $f[] = $fe_xn; }
        }
        /* Welle Mehrfach-Ziele (1.2.29): die Tabelle der weiteren Ziele - im Formular name[2..6], hier name.N
         * (fer_ziele_x2_name()/fer_ziele_x2_post()). Auch die Haken der Tabelle reisen als Text ("1"); ein fehlender
         * heisst "aus" (fe_x2_sammeln() liest Haken nur ohne Index). */
        if (fer_mit_zielen()) {
            for ($fe_xz = 2; $fe_xz <= 6; $fe_xz++) {
                foreach (array('tts_ziel_art', 'tts_ziel_wo', 'tts_ziel_laut', 'tts_ziel_sprache', 'tts_ziel_ein',
                               'tts_ziel_loeschen') as $fe_xn) { $f[] = $fe_xn . '.' . $fe_xz; }
            }
        }
        /* Ansage-2: das Sprechtoken ist ein Geheimnisfeld - es kann als
         * beanstandet MARKIERT werden, sein Wert reist nie mit (weder
         * fe_x2_sammeln() noch fe_x2_pruefen() nehmen ihn an). */
        return array($f, $h, array('tts_alexa_token', 'tts_google_token'));
    }
    if ($form === 'mqtt_save') {
        /* Gruppe 1 (1.2.27): dazu der Haken "Befehle ueber MQTT annehmen" (Befehlsbruecke); Gruppe 19 (1.2.28, V1):
         * "Kalendertage an andere Plugins geben". */
        /* 1.2.49: dazu das Feld "Nachtruhe an Nicht-Schultagen bis". */
        return array(array('mqtt_topic', 'haus_nachtruhe_frei_bis'), array('mqtt_enabled', 'befehle_mqtt_ein', 'haus_kalender_ein'));
    }
    if ($form === 'endpunkt_save') {
        /* Gruppe 19 (1.2.28, Entwurf 3.2): "HTTP-Weg fuer Loxone annehmen" (Reiter Einbindung). */
        return array(array(), array('endpunkt_ein'));
    }
    return array(array(), array());
}

function fe_x2_sammeln($form)
{
    list($felder, $haken) = fe_x2_felder($form);
    $w = array();
    foreach ($felder as $k) {
        $teil = explode('.', $k);
        $v = isset($_POST[$teil[0]]) ? $_POST[$teil[0]] : null;
        if (isset($teil[1])) {
            $v = (is_array($v) && isset($v[(int) $teil[1]])) ? $v[(int) $teil[1]] : null;
        }
        $grenze = $k === 'ics_url' ? 2048 : ($k === 'tts_template' ? 600 : 256);
        if (!is_string($v) || strlen($v) > $grenze || !preg_match('//u', $v)) { continue; }
        $w[$k] = $v;
    }
    foreach ($haken as $k) { $w[$k] = isset($_POST[$k]) ? '1' : '0'; }
    return $w;
}

function fe_x2_pruefen($e)
{
    if (!is_array($e) || !isset($e['form'], $e['werte'], $e['bean']) || !is_string($e['form'])
        || !is_array($e['werte']) || !is_array($e['bean'])) {
        return null;
    }
    $fe_fx = fe_x2_felder($e['form']);
    list($felder, $haken) = $fe_fx;
    $geheim = isset($fe_fx[2]) ? $fe_fx[2] : array();    // Ansage-2: nur markierbar
    $erlaubt = array_merge($felder, $haken);
    if (!$erlaubt) { return null; }
    $w = array();
    foreach ($e['werte'] as $k => $v) {
        if (in_array((string) $k, $erlaubt, true) && is_string($v)) { $w[(string) $k] = $v; }
    }
    $b = array();
    foreach ($e['bean'] as $k) {
        if (is_string($k) && (in_array($k, $erlaubt, true) || in_array($k, $geheim, true))) { $b[] = $k; }
    }
    return array('form' => $e['form'], 'werte' => $w, 'bean' => $b);
}

function fe_x2m($feld)
{
    global $fe_x2;
    return (is_array($fe_x2) && in_array($feld, $fe_x2['bean'], true))
        ? ' class="sm-beanstandet" aria-invalid="true"' : '';
}

function fe_x2typ($feld)
{
    global $fe_x2;
    return (is_array($fe_x2) && in_array($feld, $fe_x2['bean'], true)) ? 'text' : 'number';
}

function fe_x2zahl($feld, $wert)
{
    global $fe_x2;
    if (is_array($fe_x2) && array_key_exists($feld, $fe_x2['werte'])) { return fe_e($fe_x2['werte'][$feld]); }
    return (string) (int) $wert;
}

/* Gruppe 19 (1.2.28, V1, Entwurf 2.6): Folgen einer Aenderung von haus_kalender_ein/mqtt_enabled - nach dem Speichern
 * (Reiter MQTT, Zurueckspielen einer Sicherung). fer_haus_folgen() raeumt die dreizehn Themen haus/kalender ab, wenn diese
 * Installation aufhoert, Anbieter zu sein (und es war oder den Merker traegt); der Merker _haus_frueher bleibt bei 'rest'
 * oder 'kein_broker' stehen - dann raeumen der Minutenlauf und die Deinstallation noch einmal. */
function fe_haus_folgen($alt, $neu)
{
    global $fe_hinweise;
    if (!function_exists('fer_haus_folgen')) { return; }
    list($fe_hm, , $fe_hf) = fer_haus_folgen($alt, $neu);
    if ($fe_hm !== '') { $fe_hinweise[] = $fe_hm; }
    if ($fe_hf !== null) { fer_haus_frueher_setzen($fe_hf === 1); }
}

/** Der Wochentag in der Sprache der Oberflaeche (O5) - nicht date('D'). */
function fe_wochentag($ts) { return fer_t('TAG.T' . date('N', $ts)); }

/* Ferien-b1/Ferien-1 (Verbesserungsbau 01.10.2026): Anzeige der Leser im
 * Reiter Test (fer_leser_liste()). */
function fe_leser_weg($w)
{
    if ($w === 'json') { return fer_t('LESER.WEG_JSON'); }
    if ($w === 'bibliothek') { return fer_t('LESER.WEG_BIBLIOTHEK'); }
    return fer_t('LESER.WEG_ZEILE');
}
function fe_leser_zeit($ts)
{
    $s = max(0, time() - (int) $ts);
    if ($s < 3600) {
        $alter = sprintf(fer_t('LESER.ALTER_MIN'), (int) floor($s / 60));
    } elseif ($s < 2 * 86400) {
        $alter = sprintf(fer_t('LESER.ALTER_STD'), (int) floor($s / 3600));
    } else {
        $alter = sprintf(fer_t('LESER.ALTER_TAG'), (int) floor($s / 86400));
    }
    return sprintf(fer_t('LESER.VOR'), date('d.m.Y H:i', (int) $ts), $alter);
}
function fe_leser_ergebnis($e)
{
    if ($e === '200') { return fer_t('LESER.E_200'); }
    if ($e === '503') { return fer_t('LESER.E_503'); }
    if ($e === 'daten') { return fer_t('LESER.E_DATEN'); }
    if ($e === 'keine_daten') { return fer_t('LESER.E_KEINE'); }
    if (preg_match('/^\d{1,3}\z/', $e)) { return sprintf(fer_t('LESER.E_HTTP'), (int) $e); }
    return '-';
}
function fe_leser_erkannt($erk, $hinweis)
{
    $t = array('quelle' => 'LESER.ERK_QUELLE', 'referer' => 'LESER.ERK_REFERER', 'ua' => 'LESER.ERK_UA',
               'skript' => 'LESER.ERK_SKRIPT');
    $s = fer_t(isset($t[$erk]) ? $t[$erk] : 'LESER.ERK_UNBEKANNT');
    return $hinweis !== '' ? $s . ': ' . $hinweis : $s;
}

/* ---------------------------------------------------------------- *
 * Der Wachposten - EIN Posten, vor allen Handlern.
 * Abgewiesen heisst gemeldet, und es wird NICHTS ausgefuehrt: $_POST
 * wird geleert, nur der aktive Reiter bleibt stehen, damit der Bediener
 * nach der Abweisung dort steht, wo er war.
 * ---------------------------------------------------------------- */
$fer_wache = fer_wachposten();
if ($fer_wache !== '') {
    $fer_reiter_merk = isset($_POST['activetab']) && is_string($_POST['activetab'])
        ? (string) $_POST['activetab'] : null;
    $_POST = array();
    if ($fer_reiter_merk !== null) {
        $_POST['activetab'] = $fer_reiter_merk;
    }
    /* O3 (1.2.16): die Abweisung ist ein Fehler, keine Beanstandung einer
     * gespeicherten Eingabe. Bis 1.2.15 stand sie unter "Gespeichert, aber
     * nicht alles wurde uebernommen" - gespeichert war nichts. */
    $fe_err = $fer_wache;
}


/* Wer einen Reiter hinzufuegt, muss DREI Stellen mitziehen: die Reiterleiste,
   den Bereich (sm-pane mit gleicher id) und diese Positivliste. Fehlt der
   Name hier, springt die Seite nach jedem Absenden zurueck auf Einstellungen. */
$fe_muster = '/^tab-(settings|schaubild|mqtt|loxone|bridge|vacation|holiday|test|log)\z/';
$fe_tab = preg_match($fe_muster, (string) (isset($_POST['activetab']) ? $_POST['activetab'] : ''))
    ? (string) $_POST['activetab'] : 'tab-settings';

// ---------- Loxone-Vorlage herunterladen (Hausstandard) ----------
/* Welle Bild 18 (1.2.26; Entwurf Welle 18 ff, Entscheidung 8): dazu die Ausgangsvorlage "Ferien und Feiertage
   Aktionen" (Ansage jetzt, Test-Push) mit dem Aktionstoken. */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['vorlage_vo']) && function_exists('fer_vorlage_vo')) {
    list($fe_vname, $fe_vinhalt) = fer_vorlage_vo();
    while (ob_get_level() > 0) { @ob_end_clean(); }
    header('Content-Type: application/x-download');
    header('Content-Disposition: attachment; filename="' . $fe_vname . '"');
    echo $fe_vinhalt;
    exit;
}
/* Gruppe 1 / MQTT (1.2.27): die Vorlage der MQTT-Befehle (Befehlsbruecke, eigener Ausgang "Ferien und Feiertage
   MQTT-Befehle" an den UDP-Eingang des Gateways). Fuer die WERTE gibt es keine Importvorlage (Hausherr 19.10.2026:
   einfacher Virtueller Eingang je Gateway-Name, siehe Namenstabelle im Reiter). Laesst sich die Befehlsvorlage nicht
   bauen, steht der Grund oben als Fehler. */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['vorlage_befehle']) && function_exists('fer_vorlage_befehle')) {
    $fe_vb = fer_vorlage_befehle();
    if ($fe_vb !== null) {
        while (ob_get_level() > 0) { @ob_end_clean(); }
        header('Content-Type: application/x-download');
        header('Content-Disposition: attachment; filename="' . $fe_vb[0] . '"');
        echo $fe_vb[1];
        exit;
    }
    list(, $fe_vb_grund) = fer_bruecke_liste();
    $fe_err = sprintf(fer_t('BEFEHL.NICHT_LADBAR'), $fe_vb_grund);
    $fe_tab = 'tab-loxone';
}
/* Gruppe 19 (1.2.28, N2/E-E8): die lesenden Ansichten Zeile, JSON und Debug ueber die Oberflaeche - hinter der
   LoxBerry-Anmeldung und unabhaengig vom Haken "HTTP-Weg fuer Loxone annehmen" (ferien.php antwortet ohne ihn mit
   403). Weissliste, vor lbheader wie die Downloads; dieselbe Ausgabe wie ferien.php (fer_ansicht()). */
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['ansicht']) && is_string($_GET['ansicht'])
    && in_array($_GET['ansicht'], array('zeile', 'json', 'debug'), true) && function_exists('fer_ansicht')) {
    list($fe_ac, $fe_atyp, $fe_atext) = fer_ansicht($_GET['ansicht']);
    http_response_code($fe_ac);
    header('Content-Type: ' . $fe_atyp);
    header('Cache-Control: no-store');
    echo $fe_atext;
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['vorlage']) && function_exists('fer_vorlage')) {
    list($fe_vname, $fe_vinhalt) = fer_vorlage();
    while (ob_get_level() > 0) { @ob_end_clean(); }
    header('Content-Type: application/x-download');
    header('Content-Disposition: attachment; filename="' . $fe_vname . '"');
    echo $fe_vinhalt;
    exit;
}
// Die Reiter sind echte Verweise. Wer sie anklickt (oder ein Lesezeichen
// darauf setzt), landet ueber ?form= im richtigen Bereich - auch dann, wenn
// im Browser kein JavaScript laeuft.
if (isset($_GET['form']) && preg_match($fe_muster, 'tab-' . preg_replace('/[^a-z]/', '', (string) $_GET['form']))) {
    $fe_tab = 'tab-' . preg_replace('/[^a-z]/', '', (string) $_GET['form']);
}
/** Klasse fuer den gerade sichtbaren Reiter bzw. Bereich. */

function fe_aktiv($id) { global $fe_tab; return $fe_tab === $id ? ' sm-active' : ''; }

$fe_sb = require __DIR__ . '/schaubild_linie.php';
function fe_schaubild_felder() { return fer_fmt() . '<input data-role="none" type="hidden" name="activetab" value="tab-schaubild">'; }
if ($_SERVER['REQUEST_METHOD'] === 'GET') { schaubild_abruf($fe_sb, fe_schaubild_felder()); }
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'schaubild') {
    list($fe_sb_ok, $fe_note) = schaubild_absenden($fe_sb, $_POST);
    $fe_note_art = $fe_sb_ok ? 'ok' : 'err';
    $fe_tab = 'tab-schaubild';
}

// ---------- Neues Aktionstoken erzeugen (ab 1.1.7) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['token_neu'])) {
    $fe_cfg_tok = fer_config();
    $fe_cfg_tok['aktionstoken'] = fer_token_erzeugen();
    /* C8 (1.2.16): ueber fer_config_speichern() - Nebendatei, 0600,
     * Laengenvergleich, rename. O3: scheitert das Schreiben, sagt die Seite
     * es; bis 1.2.15 erschien bei schreibgeschuetzter Konfiguration gar
     * nichts, und das alte Token blieb. */
    if (fer_config_speichern($fe_cfg_tok)) {
        fe_zweitschrift($fe_cfgfile, $fe_bkfile, $fe_cfg_tok);
        $fe_note = fer_t('MELD.TOKEN_NEU');
    } else {
        $fe_err = sprintf(fer_t('MELD.TOKEN_NEU_FEHL'), $fe_cfgfile);
    }
    $fe_tab = 'tab-loxone';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['clearlog'])) {
    @mkdir(dirname($fe_logfile), 0775, true);
    if (@file_put_contents($fe_logfile, '[' . date('Y-m-d H:i:s') . "] Protokoll geleert (Admin-Oberflaeche)\n") !== false) {
        $fe_note = fer_t('MELD.LOG_GELEERT');
    } else {
        $fe_err = sprintf(fer_t('MELD.LOG_FEHL'), $fe_logfile);
    }
    $fe_tab = 'tab-log';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['fetchnow']) && function_exists('fer_fetch')) {
    list($fe_ok, $fe_q) = fer_fetch(true);
    fer_state(true);
    list($fe_note_art, $fe_note) = fe_abruf_meldung($fe_ok, $fe_q);
    /* Gruppe 19 (1.2.28, N2): "Neu abrufen" im Reiter Test ist derselbe Vorgang (bis 1.2.27 ein Verweis auf
     * ferien.php?refresh=1&debug=1 mit Token) - danach der Verweis auf die Debug-Ansicht. */
    if ($fe_tab === 'tab-test') { $fe_hinweise[] = fer_t('MELD.ABRUF_DEBUG'); }
}

/* Gruppe 19 (1.2.28, N2/E-E8): Test-Push aus dem Reiter Test als POST - dieselbe Stelle wie ferien.php?ptest=1 und die
 * Befehlsbruecke (fer_befehl_testpush()), ohne Token, unabhaengig vom Haken "HTTP-Weg fuer Loxone annehmen". */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['testpush']) && function_exists('fer_befehl_testpush')) {
    $fe_tp = fer_befehl_testpush('oberflaeche');
    $fe_note_art = $fe_tp['ok'] ? 'ok' : 'err';
    $fe_note = $fe_tp['ok'] ? fer_t('MELD.PTEST_OK') : fer_t('MELD.PTEST_FEHL');
    $fe_tab = 'tab-test';
}

/* Gruppe 19 (1.2.28, Entscheidung 2, Entwurf 3.2): "HTTP-Weg fuer Loxone annehmen" - eigenes kleines Formular im
 * Abschnitt "Bisherige Anlagen (HTTP)" des Reiters Einbindung. */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['endpunkt_save'])) {
    $fe_new = fer_config();
    $fe_new['endpunkt_ein'] = isset($_POST['endpunkt_ein']) ? 1 : 0;
    if (fer_config_speichern($fe_new)) {
        $fe_saved = true;
        fe_zweitschrift($fe_cfgfile, $fe_bkfile, $fe_new);
        $fe_hinweise[] = fer_t($fe_new['endpunkt_ein'] ? 'MELD.EP_EIN' : 'MELD.EP_AUS');
    } else {
        $fe_err = sprintf(fer_t('MELD.SPEICHERN_FEHL'), $fe_cfgfile);
    }
    $fe_tab = 'tab-loxone';
}

/* Ferien-a1 (Verbesserungsbau 01.10.2026): Probe gegen die Quelle (DE-BY).
 * Schreibt nicht in die Termindatei; das Ergebnis steht danach im Reiter Test. */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['quellprobe']) && function_exists('fer_quellprobe')) {
    list($fe_qart, $fe_qerg) = fer_quellprobe();
    if ($fe_qart === 'ok') {
        $fe_note_art = 'ok';
        $fe_note = fer_t('QPROBE.M_OK');
    } elseif ($fe_qart === 'teilweise') {
        $fe_note_art = 'warn';
        $fe_note = fer_t('QPROBE.M_TEIL');
    } elseif ($fe_qart === 'gebremst' && is_array($fe_qerg)) {
        $fe_note_art = 'warn';
        $fe_note = sprintf(fer_t('QPROBE.M_GEBREMST'), date('H:i:s', (int) $fe_qerg['zeit']),
            max(1, 60 - (time() - (int) $fe_qerg['zeit'])));
    } else {
        $fe_note_art = 'err';
        $fe_note = fer_t('QPROBE.M_FEHL');
    }
    $fe_tab = 'tab-test';
}

/* Nr. 36 b, Stufe 2: Testansage mit den GESPEICHERTEN Einstellungen ueber die
 * gemeinsame Sprachausgabe (ansage_testansage(): ein fester Satz aus der Sprachdatei),
 * fuer jede Ausgabeart. Bis 1.2.22 war die Testansage ein Verweis auf ?say=1 mit dem
 * Aktionstoken (F5 im neuen Fenster sprach erneut, Entwurf B6) und ein eigener Knopf
 * nur fuer Google. POST - Umleitung - GET wie alle Handler: F5 loest nichts erneut aus.
 * Protokoll und Meldung nennen nie Text oder Token. */
/* Welle Mehrfach-Ziele (Sprachmodul 1.2.1): die Knoepfe "Testansage an Ziel n" schicken ansage_test_ziel=n - es spricht
 * nur dieses Ziel; der bisherige Knopf spricht an alle Ziele gleichzeitig. Eine unbrauchbare Nummer spricht nichts. */
/* 1.2.50: Testmeldung an SignalBot (Knopf unter den Ansage-Regeln). */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['meld_test'])) {
    list($meld_ok, $meld_satz) = fer_meld_test();
    if ($meld_ok) { $fe_note_art = 'ok'; $fe_note = $meld_satz; } else { $fe_note_art = 'err'; $fe_note = $meld_satz; }
    $fe_tab = 'tab-test';
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['ansage_test']) || isset($_POST['ansage_test_ziel']))) {
    $fe_tcfg = fer_config();
    $fe_tk = fer_ansage_k();
    $fe_tnur = (isset($_POST['ansage_test_ziel']) && fer_mit_zielen()) ? ansage_test_ziel($_POST) : 0;
    if (isset($_POST['ansage_test_ziel']) && $fe_tnur === 0) {
        $fe_tr = array('stand' => 0, 'kennung' => 'ZIEL_UNBEKANNT|-', 'art' => '-', 'http' => 0, 'zeile' => '', 'zeichen' => 0);
    } elseif ($fe_tnur >= 1) {
        $fe_tr = ansage_testansage(fer_ansage_vor_ort($fe_tcfg), $fe_tk, $fe_tnur);
    } else {
        $fe_tr = ansage_testansage(fer_ansage_vor_ort($fe_tcfg), $fe_tk);
    }
    fer_log('Testansage' . ($fe_tnur >= 1 ? ' an Ziel ' . $fe_tnur : '') . ': ' . ansage_kurz($fe_tr));
    if ($fe_tr['stand'] === 1) {
        $fe_note_art = 'ok';
        $fe_note = fer_t('TTS.M_TEST_OK');
    } elseif ($fe_tr['kennung'] === 'AUS') {
        $fe_note_art = 'warn';
        $fe_note = fer_t('TTS.M_TEST_AUS');
    } else {
        $fe_note_art = $fe_tr['stand'] === -1 ? 'warn' : 'err';
        $fe_note = sprintf(fer_t('TTS.M_TEST_FEHL'), ansage_kennung_text($fe_tr['kennung'], $fe_tk));
    }
    $fe_tab = 'tab-test';
}

// ---------- MQTT speichern (eigener Reiter seit 1.1.5, Hausstandard) ----------
// NICHT den save-Handler mitbenutzen: der setzt Haken per isset() und wuerde
// beim Absenden des MQTT-Formulars die Einstellungs-Haken auf 0 stellen.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mqtt_save'])) {
    $fe_new = function_exists('fer_config') ? fer_config() : array();
    if (!is_array($fe_new)) { $fe_new = array(); }
    $fe_new['mqtt_enabled'] = isset($_POST['mqtt_enabled']) ? 1 : 0;
    /* Gruppe 1 (1.2.27, Befehlsbruecke; Entwurf gemeinsam 2.11): der Haken "Befehle ueber MQTT annehmen" wohnt im
     * MQTT-Formular (Regeln/07 Abschnitt 7). Die Bruecke startet bzw. endet sofort beim Speichern
     * (fer_bruecke_schalten() weiter unten), sonst ueber den Waechter in bin/cron.php; eine laufende Bruecke liest die Einstellungen spaetestens alle 30 s. */
    $fe_new['befehle_mqtt_ein'] = isset($_POST['befehle_mqtt_ein']) ? 1 : 0;
    /* Gruppe 19 (1.2.28, V1): "Kalendertage an andere Plugins geben (haus/kalender/...)", ab Werk aus. */
    $fe_mqtt_alt = $fe_new;
    $fe_new['haus_kalender_ein'] = isset($_POST['haus_kalender_ein']) ? 1 : 0;
    /* 1.2.49 (Hausherr 22.11.2026): "Nachtruhe an Nicht-Schultagen bis" - leer oder HH:MM; abweisen statt verbiegen. Fehlt das
     * Feld (aelteres Formular), bleibt der gespeicherte Wert. */
    if (array_key_exists('haus_nachtruhe_frei_bis', $_POST)) {
        list($fe_nok, $fe_nw, $fe_ng) = fer_wert_pruefen('haus_nachtruhe_frei_bis', $_POST['haus_nachtruhe_frei_bis']);
        if ($fe_nok) {
            $fe_new['haus_nachtruhe_frei_bis'] = $fe_nw;
        } else {
            $fe_fehler[] = sprintf(fer_t('MELD.ABGEWIESEN'), fer_t('MQTT.HAUS_NACHT_L'), $fe_ng,
                (isset($fe_new['haus_nachtruhe_frei_bis']) && is_string($fe_new['haus_nachtruhe_frei_bis']) && $fe_new['haus_nachtruhe_frei_bis'] !== '')
                    ? $fe_new['haus_nachtruhe_frei_bis'] : fer_t('MELD.LEER'));
            $fe_x2bean[] = 'haus_nachtruhe_frei_bis';
        }
    }
    /* O2 (1.2.16): abweisen statt verbiegen. Bis 1.2.15 wurde "ferien/kueche"
     * still zu "ferien/kche", "ferien test" zu "ferientest" und "haus/ferien/#"
     * zu "haus/ferien/" - und alle Themen wanderten ohne ein Wort. Ein leeres
     * Feld heisst weiter: die Vorgabe "ferien". */
    $fe_te = isset($_POST['mqtt_topic']) ? $_POST['mqtt_topic'] : 'ferien';
    if (is_string($fe_te) && trim($fe_te) === '') { $fe_te = 'ferien'; }
    list($fe_tok, $fe_tw, $fe_tg) = fer_wert_pruefen('mqtt_topic', $fe_te);
    if ($fe_tok && hb_bereich($fe_tw) !== '' && $fe_tw !== trim((string) fer_config()['mqtt_topic'])) {   // nur NEUE Eingaben: ein schon gespeichertes Praefix sperrt das Speichern
        // des Reiters nicht (Regeln/07; Bauart Einspeisebremse 0.9.25)
        /* 1.2.50 (Entscheidung des Hausherrn 23.11.2026 "Nur gemeinsame Bereiche", Regeln/07): kein Praefix auf einem
         * gemeinsamen Bereich unter haus/ - nur hier und beim Zurueckspielen, nicht in der Pruefung beim Lesen der
         * Konfiguration: ein schon gespeichertes bleibt in Betrieb, der Reiter Test meldet es. */
        $fe_fehler[] = sprintf(fer_t('HAUSBEREICH.FEHLER'), $fe_tw, hb_bereich($fe_tw));
        $fe_x2bean[] = 'mqtt_topic';
    } elseif ($fe_tok) {
        $fe_new['mqtt_topic'] = $fe_tw;
    } else {
        $fe_fehler[] = sprintf(fer_t('MELD.ABGEWIESEN'), fer_t('TEXT.TOPIC_PRFIX'), $fe_tg,
            is_string($fe_new['mqtt_topic']) ? $fe_new['mqtt_topic'] : 'ferien');
        $fe_x2bean[] = 'mqtt_topic';
    }
    if ($fe_fehler) {
        /* Entscheidung 16 (30.09.2026): bei einer Beanstandung wird NICHTS
         * gespeichert - auch der Haken nicht. Bis hierher wurde "MQTT an"
         * gespeichert, waehrend das Praefix abgewiesen war. Die Eingaben
         * kommen per X-2 zurueck ins Formular. */
        $fe_x2neu = array('form' => 'mqtt_save', 'werte' => fe_x2_sammeln('mqtt_save'),
                          'bean' => array_values(array_unique($fe_x2bean)));
    } elseif (fer_config_speichern($fe_new)) {
        $fe_saved = true;
        fe_zweitschrift($fe_cfgfile, $fe_bkfile, $fe_new);
        /* M1 (1.2.16): nach dem Einschalten und nach einem Praefixwechsel
         * sendet der naechste Lauf SOFORT den Vollsatz - nicht erst, wenn der
         * 30-min-Merker abgelaufen ist. */
        @unlink(fer_tmpdir() . '/mqtt_sig.txt');
        @unlink(fer_tmpdir() . '/mqtt_beat');
        /* Gruppe 1 (1.2.27; Entwurf ff E7): die Abo-Datei des Gateways V1 auf das neue Praefix bringen. */
        if (function_exists('fer_abo_datei')) { fer_abo_datei(fer_mqtt_praefix($fe_new), true); }
        /* Gruppe 1 (1.2.27, Befehlsbruecke): sofort schalten - starten, wenn Haken und MQTT an sind, sonst anhalten
         * (fer_bruecke_schalten()). Der Waechter im Minutenlauf startet nach einem Start hoechstens alle 600 s neu;
         * ohne den Direktstart liefe die Bruecke nach dem Einschalten bis zu 10 Minuten nicht. */
        if (function_exists('fer_bruecke_schalten')) {
            list($fe_brc, $fe_bart, $fe_baus) = fer_bruecke_schalten($fe_new);
            if ($fe_bart === 'start' && $fe_brc === 0) {
                $fe_hinweise[] = fer_t('BEFEHL.M_EIN') . ' ' . $fe_baus;
            } elseif ($fe_bart === 'start') {
                $fe_fehler[] = sprintf(fer_t('BEFEHL.M_START_FEHL'), $fe_baus);
            } elseif ($fe_bart === 'stop' && $fe_brc === 0) {
                $fe_hinweise[] = fer_t('BEFEHL.M_AUS');
            } elseif ($fe_bart === 'stop') {
                $fe_fehler[] = sprintf(fer_t('BEFEHL.M_STOP_FEHL'), $fe_baus);
            }
        }
        /* Gruppe 19 (1.2.28, V1): Haken an -> der naechste Minutenlauf schickt den vollen Satz; Haken oder MQTT aus ->
         * die dreizehn Themen haus/kalender abraeumen (mit Ruecklesen), nur als (ehemaliger) Anbieter. */
        fe_haus_folgen($fe_mqtt_alt, $fe_new);
    } else {
        $fe_err = sprintf(fer_t('MELD.SPEICHERN_FEHL'), $fe_cfgfile);
    }
    $fe_tab = 'tab-mqtt';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save']) && !isset($_POST['meld_test'])) {     // 1.2.50: der Knopf Testmeldung (im selben Formular) speichert nicht
    // Der Stand VOR dem Speichern - daran wird spaeter erkannt, ob sich die
    // Region geaendert hat und die Termine neu geholt werden muessen.
    $fe_vorher = function_exists('fer_config') ? fer_config() : array();
    if (!is_array($fe_vorher)) { $fe_vorher = array(); }
    /* Beanstandungen werden GESAMMELT und danach zusammen gemeldet - nicht
     * eine nach der anderen. Seit dem Verbesserungsbau 01.10.2026
     * (Entscheidung 16) wird bei einer Beanstandung NICHTS gespeichert, auch
     * nicht die uebrigen Felder; verloren geht dabei keine Eingabe: alle
     * eingetippten Werte stehen nach der Umleitung wieder im Formular, die
     * beanstandeten markiert (X-2, Regeln/04). Bis dahin wurden die
     * uebrigen Felder gespeichert und das beanstandete behielt seinen Wert. */
    $fe_new = array();
    /* O2 (Durchgang 30.09.2026): Eingaben werden abgewiesen und benannt, nie
     * still verbogen. Bis 1.2.15 wurden unter anderem 100.4 zu 100
     * (Lautstaerke), 70000 zu 65535 (Port), "de-DE" zu "dede", "XX" zu "DE",
     * "DE BY!" zu "DEBY" und 2.9 zu 2 (Brueckenluecke) - ohne eine Zeile auf
     * der Seite (13 gemessene Faelle). Jetzt prueft fer_wert_pruefen() -
     * dieselbe Pruefung wie beim Zurueckspielen einer Sicherung -, ein
     * abgewiesener Wert behaelt den bisherigen, und die Seite nennt Feld,
     * Grund und den geltenden Wert. Alle Beanstandungen werden gesammelt. */
    $fe_post = function ($k, $vorgabe) { return isset($_POST[$k]) ? $_POST[$k] : $vorgabe; };
    $fe_pruef = function ($schluessel, $wert, $alt, $name) use (&$fe_fehler, &$fe_x2bean) {
        list($ok, $v, $grund) = fer_wert_pruefen($schluessel, $wert);
        if ($ok) { return $v; }
        $fe_x2bean[] = str_replace('.', '_', $schluessel);     // X-2: notify.time -> notify_time
        $fe_fehler[] = sprintf(fer_t('MELD.ABGEWIESEN'), $name, $grund,
            (is_scalar($alt) && (string) $alt !== '') ? (string) $alt : fer_t('MELD.LEER'));
        return $alt;
    };
    $fe_alt = function ($k, $vorgabe) use ($fe_vorher) {
        return array_key_exists($k, $fe_vorher) ? $fe_vorher[$k] : $vorgabe;
    };
    $fe_new['country'] = $fe_pruef('country', $fe_post('country', 'DE'), $fe_alt('country', 'DE'), fer_t('TEXT.LAND'));
    $fe_new['subdivision'] = $fe_pruef('subdivision', $fe_post('subdivision', ''), $fe_alt('subdivision', 'DE-BY'),
        fer_t('TEXT.BUNDESLAND_REGION'));
    /* Sprache der Ferien- und Feiertagsnamen. Bis 1.1.7 fest 'DE'; bis
     * 1.2.15 wurde ein unbekannter Wert still zu 'DE'. */
    $fe_new['lang'] = $fe_pruef('lang', $fe_post('lang', ''), $fe_alt('lang', 'DE'), fer_t('T12.SPRACHE_NAMEN'));
    $fe_new['school'] = isset($_POST['school']) ? 1 : 0;
    $fe_new['public'] = isset($_POST['public']) ? 1 : 0;
    $fe_new['locality'] = $fe_pruef('locality', $fe_post('locality', ''), $fe_alt('locality', ''),
        fer_t('TEXT.ARBEITSORT_GEMEINDE_RTLICHE_SONDER'));
    $fe_new['local_holidays'] = isset($_POST['local_holidays']) ? 1 : 0;
    $fe_new['bridge'] = isset($_POST['bridge']) ? 1 : 0;

    /* --- ab 1.2.0 ---------------------------------------------------- */
    $fe_new['subdivision2'] = $fe_pruef('subdivision2', $fe_post('subdivision2', ''), $fe_alt('subdivision2', ''),
        fer_t('T12.REGION2'));
    if ($fe_new['subdivision2'] !== '' && $fe_new['subdivision2'] === $fe_new['subdivision']) {
        $fe_fehler[] = fer_t('MELD.REGION2_GLEICH');
        $fe_x2bean[] = 'subdivision2';
        $fe_new['subdivision2'] = '';
    }
    $fe_new['group'] = $fe_pruef('group', $fe_post('group', ''), $fe_alt('group', ''), fer_t('T12.SCHULART'));
    $fe_new['bridge_mode'] = $fe_pruef('bridge_mode', $fe_post('bridge_mode', 'klassisch'),
        $fe_alt('bridge_mode', 'klassisch'), fer_t('T12.BRUECKENMODUS'));
    /* Die Obergrenze 4 ist gemessen, nicht gegriffen: eine gewoehnliche Woche
     * hat fuenf Werktage, mit 5 waere jeder Werktag des Jahres ein
     * Brueckentag (254 statt 32 in 366 Tagen, DE-BY, 18.08.2026). */
    $fe_new['bridge_luecke'] = $fe_pruef('bridge_luecke', $fe_post('bridge_luecke', '4'), $fe_alt('bridge_luecke', 4),
        fer_t('T12.LUECKE'));
    $fe_new['typ_streng'] = isset($_POST['typ_streng']) ? 1 : 0;
    $fe_new['halbtag_frei'] = isset($_POST['halbtag_frei']) ? 1 : 0;
    /* Kalenderadresse: abweisen statt zurechtbiegen. Ein "webcal://"-Verweis,
     * wie ihn Apple ausgibt, ist keine Adresse, die file_get_contents oeffnen
     * kann - stillschweigend ein http davorzusetzen waere geraten. */
    list($fe_iok, $fe_iv) = fer_wert_pruefen('ics_url', $fe_post('ics_url', ''));
    if ($fe_iok) {
        $fe_new['ics_url'] = $fe_iv;
    } else {
        $fe_fehler[] = fer_t('MELD.ICS_URL');
        $fe_x2bean[] = 'ics_url';
        $fe_new['ics_url'] = is_string($fe_alt('ics_url', '')) ? $fe_alt('ics_url', '') : '';
    }
    $fe_new['ics_typ'] = $fe_pruef('ics_typ', $fe_post('ics_typ', 'urlaub'), $fe_alt('ics_typ', 'urlaub'), fer_t('T12.ICS_TYP'));
    $fe_new['ics_filter'] = $fe_pruef('ics_filter', $fe_post('ics_filter', ''), $fe_alt('ics_filter', ''), fer_t('T12.ICS_FILTER'));
    /* Gruppe 19 (1.2.28, V4 Option E): jaehrliche Ganztagstermine nur mit Filterwort - mit leerem Filter wird gespeichert,
     * der Haken wirkt aber nicht (gelbe Meldung). */
    $fe_new['ics_jaehrlich'] = isset($_POST['ics_jaehrlich']) ? 1 : 0;
    $fe_new['urlaub_als_ferien'] = isset($_POST['urlaub_als_ferien']) ? 1 : 0;   // 1.2.39, Issue #2
    $fe_new['urlaub_vorlauf'] = $fe_pruef('urlaub_vorlauf', $fe_post('urlaub_vorlauf', '1'), $fe_alt('urlaub_vorlauf', 1),
        fer_t('T12.VORLAUF'));
    // MQTT wohnt seit 1.1.5 im eigenen Reiter mit eigenem Formular - hier
    // aus dem Bestand uebernehmen, sonst loescht 'Speichern' die Werte.
    $fe_new['mqtt_enabled'] = isset($fe_vorher['mqtt_enabled']) ? (int) $fe_vorher['mqtt_enabled'] : 0;
    $fe_new['mqtt_topic'] = isset($fe_vorher['mqtt_topic']) && $fe_vorher['mqtt_topic'] !== '' ? $fe_vorher['mqtt_topic'] : 'ferien';
    /* Gruppe 1 (1.2.27): ebenso der Haken der Befehlsbruecke - sonst schaltete "Speichern" sie still ab. */
    $fe_new['befehle_mqtt_ein'] = isset($fe_vorher['befehle_mqtt_ein']) ? (int) $fe_vorher['befehle_mqtt_ein'] : 0;
    /* Gruppe 19 (1.2.28): ebenso die Haken anderer Reiter und der Merker "war Anbieter" - $fe_new entsteht hier neu. Ohne
     * endpunkt_ein stuende der Schluessel nicht in der Datei, und die Lese-Regel schaltete den HTTP-Weg einer
     * Neuinstallation still ein. */
    $fe_new['endpunkt_ein'] = isset($fe_vorher['endpunkt_ein']) ? (int) $fe_vorher['endpunkt_ein'] : 0;
    $fe_new['haus_kalender_ein'] = isset($fe_vorher['haus_kalender_ein']) ? (int) $fe_vorher['haus_kalender_ein'] : 0;
    $fe_new['haus_nachtruhe_frei_bis'] = (isset($fe_vorher['haus_nachtruhe_frei_bis']) && is_string($fe_vorher['haus_nachtruhe_frei_bis']))
        ? $fe_vorher['haus_nachtruhe_frei_bis'] : '';        // 1.2.49, wie die Haken darueber
    if (!empty($fe_vorher['_haus_frueher'])) { $fe_new['_haus_frueher'] = 1; }
    // Dasselbe gilt fuer das Aktionstoken (ab 1.1.7). $fe_new wird hier von
    // Grund auf neu gebaut - genau daran gingen am 13.08.2026 in drei anderen
    // Linien die Token verloren, und mit ihnen alle Adressen in Loxone.
    $fe_new['aktionstoken'] = isset($fe_vorher['aktionstoken']) ? (string) $fe_vorher['aktionstoken'] : '';
    // Eigene Termine
    $fe_new['own'] = array();
    $fe_on = isset($_POST['own_name']) ? (array) $_POST['own_name'] : array();
    $fe_ov = isset($_POST['own_von']) ? (array) $_POST['own_von'] : array();
    $fe_ob = isset($_POST['own_bis']) ? (array) $_POST['own_bis'] : array();
    $fe_ot = isset($_POST['own_typ']) ? (array) $_POST['own_typ'] : array();
    for ($fe_i = 0; $fe_i < 6; $fe_i++) {
        $fe_zname = trim(is_string(isset($fe_on[$fe_i]) ? $fe_on[$fe_i] : '') ? (string) (isset($fe_on[$fe_i]) ? $fe_on[$fe_i] : '') : '');
        $v = trim(is_string(isset($fe_ov[$fe_i]) ? $fe_ov[$fe_i] : '') ? (string) (isset($fe_ov[$fe_i]) ? $fe_ov[$fe_i] : '') : '');
        $b = trim(is_string(isset($fe_ob[$fe_i]) ? $fe_ob[$fe_i] : '') ? (string) (isset($fe_ob[$fe_i]) ? $fe_ob[$fe_i] : '') : '');
        if ($v === '' && $b === '' && $fe_zname === '') { continue; }   // leere Zeile, still uebergehen
        if (fer_tag_norm($v) !== $v) {
            /* Bis 1.1.7 verschwand so eine Zeile lautlos, und die
             * nachfolgenden rutschten eine Position nach oben. Der Anwender
             * sah nur "Konfiguration gespeichert" und eine Tabelle ohne
             * seine Eingabe. Melden ist richtig, blockieren nicht. Seit
             * 1.2.16 gilt auch ein Datum, das es nicht gibt (2026-02-30),
             * als falsch. */
            $fe_fehler[] = sprintf(fer_t($v === '' ? 'MELD.OWN_VON_LEER' : 'MELD.OWN_VON'), $fe_i + 1,
                $fe_zname !== '' ? $fe_zname : '-', $v);
            $fe_x2bean[] = 'own_von.' . $fe_i;
            continue;
        }
        if ($b !== '' && fer_tag_norm($b) !== $b) {
            $fe_fehler[] = sprintf(fer_t('MELD.OWN_BIS'), $fe_i + 1, $b);
            $fe_x2bean[] = 'own_bis.' . $fe_i;
            $b = $v;
        }
        if ($b === '') { $b = $v; }
        if ($b < $v) {
            $fe_fehler[] = sprintf(fer_t('MELD.OWN_TAUSCH'), $fe_i + 1);
            $fe_x2bean[] = 'own_von.' . $fe_i;
            $fe_x2bean[] = 'own_bis.' . $fe_i;
            $fe_tausch = $v; $v = $b; $b = $fe_tausch;
        }
        $fe_new['own'][] = array(
            'name' => $fe_zname,
            'von' => $v, 'bis' => $b,
            'typ' => in_array((string) (isset($fe_ot[$fe_i]) && is_string($fe_ot[$fe_i]) ? $fe_ot[$fe_i] : ''), array('feiertag', 'urlaub'), true) ? (string) $fe_ot[$fe_i] : 'ferien',
        );
    }

    /* Die Meldezeit: abweisen statt zurechtbiegen.
     *
     * Bis 1.1.7 stand hier nur ein Muster \d{1,2}:\d{2} mit stillem Rueckfall
     * auf 19:00. Gemessen am 18.08.2026 hiess das:
     *   "99:99" bestand die Pruefung und wurde gespeichert; fer_ann_start()
     *           klemmte es hinterher auf 23:59 - die Ansage kam also zu einer
     *           Zeit, die niemand eingestellt hatte.
     *   "25:00" ergab 23:00, ebenfalls lautlos.
     *   "7:5"   fiel durch das Muster und ergab wortlos wieder 19:00.
     * In allen drei Faellen sah der Anwender nach dem Speichern eine andere
     * Zeit als die eingegebene und erfuhr nicht, warum. */
    $fe_zeit_alt = isset($fe_vorher['notify']['time']) && is_string($fe_vorher['notify']['time']) ? $fe_vorher['notify']['time'] : '19:00';
    $fe_zeit = $fe_pruef('notify.time', $fe_post('notify_time', ''), $fe_zeit_alt, fer_t('TEXT.MELDEZEIT_AM_VORABEND'));
    $fe_new['notify'] = array(
        'audio' => isset($_POST['notify_audio']) ? 1 : 0,
        'push' => isset($_POST['notify_push']) ? 1 : 0,
        'time' => $fe_zeit,
        'freetag' => isset($_POST['n_freetag']) ? 1 : 0,
        'ferienstart' => isset($_POST['n_ferienstart']) ? 1 : 0,
        'bridge_month' => isset($_POST['n_bridge']) ? 1 : 0,
    );
    /* Nr. 36 b, Stufe 2: die Sprachausgabe liest das Modul (ansage_formular_lesen()):
     * Ausgabeart aus fer_ansage_modi(), Adresse und Vorlage im Heimnetz, Zonen,
     * Lautstaerke 1-100, Sprechtoken (leer = behalten, Haken = loeschen, beides zugleich
     * ist ein Widerspruch). Jede Beanstandung kommt in die Liste dieses Formulars, das
     * Feld wird markiert, die Eingabe reist zurueck (X-2), gespeichert wird nichts
     * (Nr. 16). Die Meldungen nennen nie ein Token. */
    $fe_tts_alt = (isset($fe_vorher['tts']) && is_array($fe_vorher['tts'])) ? $fe_vorher['tts'] : array();
    list($fe_tts_alt) = ansage_vervollstaendigen($fe_tts_alt, 'musicserver');
    $fe_tmangel = array();
    $fe_tbean = array();
    $fe_thinw = array();     // Welle Mehrfach-Ziele (Sprachmodul 1.2.1): Hinweise des Moduls, die das Speichern nicht verhindern
    $fe_new['tts'] = ansage_formular_lesen($_POST, $fe_tts_alt, $fe_tmangel, $fe_tbean,
        array('modi' => fer_ansage_modi(), 'ziele' => fer_mit_zielen(), 'token_vor_ort' => true, 'aus_gewinnt' => true), fer_ansage_k(), $fe_thinw);
    list($fe_new['ansage_regeln']) = ansage_regeln_formular($_POST, fer_ansage_regeln(), array(), $fe_tmangel, $fe_tbean, fer_ansage_k());     // S2: Wann gesprochen wird (Stamm)
    // 1.2.50: der Block 'Meldungen an SignalBot' (eine Beanstandung haelt das Speichern an, wie die Ansage)
    $fe_new['meldung'] = meld_formular_lesen($_POST, isset($fe_vorher['meldung']) ? $fe_vorher['meldung'] : null, fer_meld_anlaesse(), $fe_tmangel, $fe_tbean, fer_meld_k(), fer_meld_haken_vorgabe());
    // 1.2.34: ein eingetipptes oder geloeschtes Sprechtoken ist nicht mehr vom Nachbarn; bis 1.2.33 verlor das Speichern den Vermerk ganz.
    $fe_new['schaubild'] = isset($fe_vorher['schaubild']) ? $fe_vorher['schaubild'] : schaubild_vorgaben();
    $fe_new['ansage_token_herkunft'] = ansage_token_herkunft_formular($_POST, isset($fe_vorher['ansage_token_herkunft']) ? $fe_vorher['ansage_token_herkunft'] : array());
    foreach ($fe_tmangel as $fe_tm) { $fe_fehler[] = $fe_tm['text']; }
    foreach ($fe_tbean as $fe_tb) { $fe_x2bean[] = fer_ziele_x2_name($fe_tb); }     // 1.2.29: name[N] der Tabelle -> name.N
    /* C8 (1.2.16): ueber fer_config_speichern() - Nebendatei, 0600,
     * Laengenvergleich, rename. */
    if ($fe_fehler) {
        /* Entscheidung 16: nichts speichern, die Eingaben kommen per X-2
         * zurueck. Kein Abruf, kein Raeumen des Zwischenspeichers - es hat
         * sich ja nichts geaendert. */
        $fe_x2neu = array('form' => 'save', 'werte' => fe_x2_sammeln('save'),
                          'bean' => array_values(array_unique($fe_x2bean)));
    } elseif (fer_config_speichern($fe_new)) {
        $fe_saved = true;
        foreach ($fe_thinw as $fe_th) { $fe_hinweise[] = $fe_th['text']; }     // Welle Mehrfach-Ziele: erst nach dem Speichern
        fe_zweitschrift($fe_cfgfile, $fe_bkfile, $fe_new);
        /* Gruppe 19 (1.2.28, V4): gespeichert, aber ohne Filterwort wirkt der Haken nicht - gelbe Meldung. */
        if (!empty($fe_new['ics_jaehrlich']) && trim((string) $fe_new['ics_filter']) === '') {
            $fe_hinweise[] = fer_t('MELD.ICS_JAEHRLICH_OHNE');
        }
        // Zwischenspeicher raeumen - und zwar den RICHTIGEN.
        //
        // Bis 1.0.1 stand hier zweimal ein fester Pfad unter /tmp/ferien/.
        // Fuer state.json ging das gut (dort liegt sie tatsaechlich), fuer
        // termine.json nicht: die Termindatei liegt in data/plugins/<ordner>/,
        // nicht in /tmp. Der Aufruf loeschte also nichts.
        //
        // Die Folge war ein Fehler, den man beim Einrichten sofort trifft:
        // Bundesland von Bayern auf Berlin umstellen, speichern - und es
        // aendert sich nichts. Denn fer_fetch() sieht eine Termindatei, die
        // keine sieben Tage alt ist, und liefert sie unveraendert zurueck.
        // Erst eine Woche spaeter oder nach "Jetzt abrufen" kamen die
        // richtigen Daten.
        //
        // Deshalb: die Pfade ueber die Funktionen holen, und wenn sich die
        // REGION geaendert hat, die Termindatei entfernen, damit der naechste
        // Abruf wirklich neu holt. Aendert sich nur die Meldezeit, bleibt sie
        // liegen - dann waere ein Abruf reine Last fuer die fremde
        // Schnittstelle.
        if (function_exists('fer_tmpdir')) {
            @unlink(fer_tmpdir() . '/state.json');
        }
        /* Was einen NEUEN ABRUF noetig macht - und was nicht.
         *
         * subdivision2 und group aendern die Abfrage an die Datenquelle,
         * gehoeren also hierher. typ_streng und halbtag_frei ausdruecklich
         * NICHT: sie werten die vorhandenen Daten anders aus, und ein Abruf
         * waere reine Last fuer eine fremde Schnittstelle. Der
         * Zwischenspeicher state.json wird trotzdem verworfen, gleich
         * unterhalb - sonst wirkte die Umstellung bis zu eine Stunde nicht. */
        $fe_regionsfelder = array('country', 'subdivision', 'subdivision2', 'group',
                                  'lang', 'school', 'public',
                                  'locality', 'local_holidays');
        // Kalender: aendert sich die Adresse oder der Filter, ist der
        // zwischengespeicherte Stand nicht mehr der gemeinte.
        foreach (array('ics_url', 'ics_filter', 'ics_jaehrlich') as $fe_if) {
            $fe_a = isset($fe_vorher[$fe_if]) ? (string) $fe_vorher[$fe_if] : '';
            if ($fe_a !== (string) $fe_new[$fe_if] && function_exists('fer_datadir')) {
                @unlink(fer_datadir() . '/kalender.json');
                break;
            }
        }
        $fe_region_neu = false;
        foreach ($fe_regionsfelder as $fe_rf) {
            $fe_alt = isset($fe_vorher[$fe_rf]) ? $fe_vorher[$fe_rf] : null;
            if ((string) $fe_alt !== (string) $fe_new[$fe_rf]) { $fe_region_neu = true; break; }
        }
        if ($fe_region_neu) {
            /* Erst holen, dann ersetzen (C3, C5; 1.2.16). Bis 1.2.15 wurde die
             * Termindatei VOR dem Abruf geloescht; fiel die Quelle aus, gab es
             * danach gar keine Daten, und der Endpunkt meldete SCHULTAG=1. Jetzt
             * bleibt die Datei liegen, gilt aber nicht mehr (andere Region,
             * fer_region_passt()): scheitert der Abruf, antwortet der Endpunkt
             * mit 503 statt mit den Ferien der alten Region. */
            fer_log('Region geaendert - die Daten werden neu geholt.');
            list($fe_rok, $fe_rq) = fer_fetch(true);
            fer_state(true);
            list($fe_note_art, $fe_note) = fe_abruf_meldung($fe_rok, $fe_rq);
            $fe_note = fer_t('MELD.REGION_NEU') . ' ' . $fe_note;
        }
    } else {
        $fe_err = sprintf(fer_t('MELD.SPEICHERN_FEHL'), $fe_cfgfile);
    }
}

$fe_cfg = function_exists('fer_config') ? fer_config() : array();
if (!is_array($fe_cfg)) { $fe_cfg = array(); }
/* Dieselbe Ruecksicht wie in fer_config(): jeder neue Schluessel hat den
 * Vorgabewert, der das bisherige Verhalten fortsetzt. Diese Liste ist die
 * zweite Stelle, an der sie stehen - sie greift, wenn fer_config() nicht
 * geladen werden konnte, und muss deshalb dasselbe sagen. */
$fe_cfg += array('country' => 'DE', 'subdivision' => 'DE-BY', 'lang' => 'DE', 'school' => 1, 'public' => 1,
    'locality' => '', 'local_holidays' => 0, 'bridge' => 1, 'own' => array(), 'mqtt_enabled' => 1, 'mqtt_topic' => 'ferien',
    'befehle_mqtt_ein' => 0,      // Gruppe 1 (1.2.27): wie fer_vorgaben() - MQTT ab Werk ein (E4), Befehle aus
    'endpunkt_ein' => 0, 'haus_kalender_ein' => 0, 'ics_jaehrlich' => 0,     // Gruppe 19 (1.2.28): wie fer_vorgaben()
    'haus_nachtruhe_frei_bis' => '',     // 1.2.49: wie fer_vorgaben()
    'notify' => array(), 'tts' => array(), 'aktionstoken' => '',
    'subdivision2' => '', 'group' => '', 'bridge_mode' => 'klassisch', 'bridge_luecke' => 4,
    'typ_streng' => 0, 'halbtag_frei' => 1, 'ics_url' => '', 'ics_typ' => 'urlaub',
    'ics_filter' => '', 'urlaub_vorlauf' => 1, 'urlaub_als_ferien' => 1);

/* Beim ERSTEN Aufruf ein Token erzeugen, damit die Adressen fuer Loxone
 * sofort benutzbar sind (es schuetzt ?say= und ?ptest= im unangemeldeten
 * ferien.php).
 *
 * "Beim ersten" heisst seit 1.2.13: nur, wenn nicht schon eine Zweitschrift
 * MIT Aktionstoken danebenliegt. Liegt eine, ist dies keine Erstinstallation,
 * sondern eine Anlage, deren Konfiguration unlesbar ist und deren
 * Selbstheilung nicht durchkam - kein Schreibrecht, volles Dateisystem. Ein
 * NEUES Token waere dann kein Anfang, sondern der endgueltige Verlust des
 * alten: es steht in jeder Loxone-Adresse und laesst sich nicht
 * zurueckrechnen.
 *
 * Die Zweitschrift-Wache faengt genau diesen Fall NICHT ab, und das ist
 * gemessen (18.09.2026, Messstelle "wache" des Pruefstands, beide
 * Heilstellen zurueckgebaut): ein frisch gewuerfeltes Token ist ein
 * gueltiger Wert und geht durch die Wache hindurch. Deshalb faellt der
 * Schutz hier geschlossen aus - es wird nichts gewuerfelt und nichts
 * geschrieben, und der Bediener bekommt den Grund zu lesen. Die naechste
 * gelungene Selbstheilung holt das alte Token zurueck. */
$fe_zweit_voll = function_exists('fer_config_hat_inhalt')
    && function_exists('fer_inhalt_oder_null')
    && fer_config_hat_inhalt(fer_inhalt_oder_null($fe_bkfile));
if (empty($fe_cfg['aktionstoken']) && $fe_zweit_voll) {
    $fe_hinweise[] = fer_t('WACHE.KEIN_TOKEN');
    if (function_exists('fer_log_if_changed')) {
        fer_log_if_changed('tokenschutz', 'Die Konfiguration traegt kein Aktionstoken, die '
            . 'Zweitschrift aber schon - es wird KEIN neues erzeugt: ' . $fe_bkfile);
    }
} elseif (empty($fe_cfg['aktionstoken'])) {
    $fe_cfg['aktionstoken'] = function_exists('fer_token_erzeugen')
        ? fer_token_erzeugen() : bin2hex(random_bytes(12));
    /* C8/C9 (1.2.16): ueber fer_config_speichern() - 0600 vor dem Inhalt. Bis
     * 1.2.15 entstand hier die erste Konfiguration mit 644 (gemessen am Geraet
     * 28.09.2026): das Aktionstoken war fuer jeden lokalen Benutzer lesbar. */
    if (fer_config_speichern($fe_cfg)) {
        fe_zweitschrift($fe_cfgfile, $fe_bkfile, $fe_cfg);
    }
}
$fe_notify = is_array($fe_cfg['notify']) ? $fe_cfg['notify'] : array();
$fe_notify += array('audio' => 1, 'push' => 0, 'time' => '19:00', 'freetag' => 1, 'ferienstart' => 1, 'bridge_month' => 1);
$fe_tts = is_array($fe_cfg['tts']) ? $fe_cfg['tts'] : array();
list($fe_tts) = ansage_vervollstaendigen($fe_tts, 'musicserver');    // Nr. 36 b: eine Vorgabenliste
$fe_st = function_exists('fer_state') ? fer_state() : array();
/* Was die Aussieb-Einstellungen auf DIESER Anlage betreffen wuerden - nicht
 * "koennte etwas aendern", sondern eine Zahl. Gelesen wird die rohe
 * Termindatei, damit die Zahl auch dann stimmt, wenn schon gesiebt wird. */
$fe_stat = function_exists('fer_artstatistik') ? fer_artstatistik()
    : array('feiertage_fremd' => 0, 'ferien_fremd' => 0, 'halbtage' => 0, 'arten' => array(), 'gesamt' => 0);
/* C1 (1.2.16): bis 1.2.15 brachte ein Land als Liste (aus einer Sicherung)
 * unter PHP 8.5 JEDEN Seitenaufbau hier zum Absturz (TypeError in
 * strtoupper()), und die eigene Sicherung liess sich nicht mehr zurueckspielen,
 * weil deren Handler hinter der Absturzstelle stand. */
$fe_land = is_string($fe_cfg['country']) ? $fe_cfg['country'] : 'DE';
$fe_subs = function_exists('fer_subdivisions') ? fer_subdivisions($fe_land) : array();
$fe_loglines = array();
if (is_file($fe_logfile)) {
    $fe_loglines = array_slice(array_reverse(file($fe_logfile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: array()), 0, 300);
}

function fe_d($iso) { return preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $iso) ? date('d.m.Y', strtotime($iso)) : '-'; }

$fe_frame = class_exists('LBWeb', false);
$fe_host = fe_e(isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '<loxberry-ip>');

/* ---------------- Einstellungen sichern ----------------
 *
 * Ausgegeben wird die VOLLE Konfiguration - samt Aktionstoken. Ohne ihn
 * stuenden nach dem Zurueckspielen alle Felder richtig, und das Plugin
 * kaeme trotzdem nicht an die Anlage; die Datei waere wertlos. Damit
 * traegt sie ein Geheimnis, und der Hinweis am Knopf sagt das. */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['fer_sichern'])) {
    /* 1.2.44: Kopf und Inhalt baut das gemeinsame Sicherungsmodul (fer_sicherung_bauen(), sicherung_bauen()): der
     * Kopf traegt _hinweis, _plugin, _fassung und _stand. Nie ein Sprechtoken, nie der Vermerk
     * ansage_token_herkunft (bis 1.2.36 stand er darin). X-3 (Verbesserungsbau 01.10.2026) wie bisher: wuerde das
     * eigene Zurueckspielen die Datei abweisen, sagt es der Kopf "_warnung" - nur mit den NAMEN der
     * Einstellungen; geliefert wird trotzdem vollstaendig (Entscheidung 13). */
    $fer_js = sicherung_json(fer_sicherung_bauen(fer_config()));
    if ($fer_js !== '') {
        while (ob_get_level() > 0) { @ob_end_clean(); }
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="ferienfeiertage_einstellungen_'
               . date('Ymd_His') . '.json"');
        echo $fer_js;
        exit;
    }
    $fe_err = fer_t('TEXT.SICH_SCHREIBFEHLER');
}

/* ---------------- Einstellungen zurueckspielen ----------------
 *
 * 1.2.44: den Eingang prueft das gemeinsame Sicherungsmodul (sicherung_eingang(), Modul 1.1.0, Entscheidung des
 * Hausherrn 12.11.2026) - in jeder Linie gleich: zuerst der Haken zurueck_ok (ohne ihn wird nichts gelesen und nichts
 * geaendert), dann is_uploaded_file() (sonst liesse sich jede Datei des Servers unterschieben) und die Groessengrenze
 * des Moduls; erst danach wird die Datei gelesen. */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['fer_zurueck'])) {
    /* Die Meldungen sind reiner Text, die Seite maskiert sie genau einmal (O3) - das Modul bekommt deshalb 'e' ohne
     * Maskierung (Regeln/05 "Meldungen als Klartext"). */
    $fer_b = array('e' => function ($s) { return $s; }) + fer_sicherung_beschreibung();
    list($fer_roh, $fer_ab) = sicherung_eingang($fer_b, $_POST, $_FILES, 'fer_sicherung');
    if ($fer_ab !== null) {
        $fer_m = sicherung_meldungen($fer_b, $fer_ab);
        $fe_err = implode(' ', $fer_m['fehler']);
    } else {
        /* 1.2.44: das gemeinsame Sicherungsmodul (sicherung_zurueckspielen(), Beschreibung
         * fer_sicherung_beschreibung()) liest, prueft, verwirft Unbekanntes mit Namen, laesst leere Werte den
         * bisherigen stehen und aendert bei einer Beanstandung GAR NICHTS (alle Beanstandungen, nicht nur die erste).
         * Die Schritte dieser Linie davor und danach stehen in den Rueckrufen, dieselben wie bis 1.2.43. */
        $fer_b['speichern'] = function ($neu) use ($fe_cfgfile, $fe_bkfile) {
            if (!fer_config_speichern($neu)) { return false; }
            /* Die Zweitschrift mitziehen. Bis 1.2.13 blieb sie auf dem Stand VOR dem Zurueckspielen stehen, und die
             * naechste Selbstheilung holte genau diesen alten Stand zurueck (Pruefung-FerienFeiertage-1.2.14, R1/R2).
             * Die Wache in fe_zweitschrift() gilt auch hier: eine Datei ohne Aktionstoken ersetzt keine Zweitschrift
             * mit (R3). Ob sie danach inhaltsgleich ist, misst das Modul ('zweitschrift') und sagt es. */
            fe_zweitschrift($fe_cfgfile, $fe_bkfile, $neu);
            /* C1/C2 (1.2.16): gespeichert heisst, das Ruecklesen der Konfiguration zeigt den zurueckgespielten
             * Stand - sonst meldet das Modul den Schreibfehler, und der Dienst wird nicht nachgezogen. */
            return fer_inhalt_oder_null($fe_cfgfile) == $neu;
        };
        $fer_b['zweitschrift'] = function () use ($fe_cfgfile, $fe_bkfile) { return array($fe_cfgfile, $fe_bkfile); };
        $fer_b['nachziehen'] = function ($neu, $vorher) {
            global $fe_hinweise, $fe_fehler;
            $h = array();
            /* Die Sprechtoken stehen nicht in der Sicherung; die geltenden bleiben (fer_sicherung_vorbereiten()). */
            $vt = (is_array($vorher) && isset($vorher['tts']) && is_array($vorher['tts'])) ? $vorher['tts'] : array();
            if (isset($vt['alexa_token']) && ansage_token_ok($vt['alexa_token'])) { $h[] = fer_t('ALEXA.SICH_BLEIBT'); }
            if (isset($vt['google_token']) && ansage_token_ok($vt['google_token'])) { $h[] = fer_t('GOOGLE.SICH_BLEIBT'); }
            /* Den Dienst nachziehen: Zwischenstand und MQTT-Signatur gehoeren zur alten Konfiguration. Der naechste
             * Minutenlauf (bin/cron.php) rechnet neu und sendet bei eingeschaltetem MQTT alle Werte neu. */
            @unlink(fer_tmpdir() . '/state.json');
            @unlink(fer_tmpdir() . '/mqtt_sig.txt');
            /* Gruppe 19 (1.2.28, FE3, Entscheidung 1 "nur fer_bruecke_schalten()"): die Bruecke sofort schalten wie
             * beim Speichern im Reiter MQTT - bis 1.2.27 erst der Waechter (<= 60 s, nach einem Start bis 600 s). */
            list($fer_brc, $fer_bart, $fer_baus) = fer_bruecke_schalten($neu);
            if ($fer_bart === 'start' && $fer_brc === 0) {
                $h[] = fer_t('BEFEHL.M_EIN') . ' ' . $fer_baus;
            } elseif ($fer_bart === 'start') {
                $fe_fehler[] = sprintf(fer_t('BEFEHL.M_START_FEHL'), $fer_baus);
            } elseif ($fer_bart === 'stop' && $fer_brc === 0) {
                $h[] = fer_t('BEFEHL.M_AUS');
            } elseif ($fer_bart === 'stop') {
                $fe_fehler[] = sprintf(fer_t('BEFEHL.M_STOP_FEHL'), $fer_baus);
            }
            /* V1 (Entwurf 2.6 c): schaltet die Sicherung haus_kalender_ein oder MQTT aus, raeumt eine (ehemalige)
             * Anbieter-Installation die Themen haus/kalender ab. Der alte Stand traegt den Merker _haus_frueher. */
            $fe_vor = $fe_hinweise;
            $fe_hinweise = array();
            fe_haus_folgen($vorher, $neu);
            $h = array_merge($h, $fe_hinweise);
            $fe_hinweise = $fe_vor;
            $h[] = fer_t('TEXT.SICH_DIENST');
            return $h;
        };
        $fer_b['log'] = 'fer_log';
        $fer_r = sicherung_zurueckspielen($fer_b, $fer_roh);
        $fer_m = sicherung_meldungen($fer_b, $fer_r);
        if ($fer_r['gespeichert']) {
            /* O3 (1.2.16): "uebernommen" im gruenen Kasten, was dazu gesagt werden muss, darunter. */
            $fe_note = (string) array_shift($fer_m['hinweise']);
            $fe_hinweise = array_merge($fe_hinweise, $fer_m['hinweise']);
            foreach ($fer_m['fehler'] as $fer_x) { $fe_fehler[] = $fer_x; }
        } else {
            $fe_err = implode(' ', $fer_m['fehler']);
        }
    }
}


/* ---------- O1: POST - Umleitung - GET (Bauart D, Regeln/04) ----------
 *
 * "Jeder POST-Handler endet mit einer Umleitung." Bis 1.2.15 antworteten
 * alle sechs Handler mit HTTP 200 ohne Location; F5 nach "Neues Token"
 * wuerfelte erneut (gemessen: drei verschiedene Token aus einem POST), F5
 * nach "Jetzt abrufen" fragte die fremde Quelle noch einmal. Jetzt: das
 * Ergebnis als Einmalmeldung ablegen, 303 auf den Reiter, beim GET einmal
 * zeigen. Das gilt auch fuer einen POST ohne gueltiges Formularmerkmal. Die
 * Downloads (Vorlage, Sicherung) haben oben schon geendet. Laesst sich die
 * Einmalmeldung nicht ablegen, wird wie bisher ohne Umleitung gezeigt. */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (fe_einmal_schreiben(array('saved' => $fe_saved ? 1 : 0, 'err' => $fe_err, 'note' => $fe_note,
            'note_art' => $fe_note_art, 'fehler' => array_values($fe_fehler),
            'hinweise' => array_values($fe_hinweise), 'eingaben' => $fe_x2neu))) {
        header('Location: index.php?form=' . substr($fe_tab, 4), true, 303);
        exit;
    }
    fer_log('Die Einmalmeldung liess sich nicht ablegen - die Seite wird ohne Umleitung gezeigt.');
    $fe_x2 = $fe_x2neu;
} else {
    $fe_einmal = fe_einmal_lesen();
    if ($fe_einmal !== null) {
        $fe_saved = $fe_saved || $fe_einmal['saved'];
        if ($fe_einmal['err'] !== '') { $fe_err = $fe_einmal['err']; }
        if ($fe_einmal['note'] !== '') { $fe_note = $fe_einmal['note']; $fe_note_art = $fe_einmal['note_art']; }
        $fe_fehler = array_merge($fe_einmal['fehler'], $fe_fehler);
        $fe_hinweise = array_merge($fe_einmal['hinweise'], $fe_hinweise);
        $fe_x2 = $fe_einmal['eingaben'];
    }
}

/* X-2: die Anzeige der Formulare. Ohne Beanstandung ist $fe_anz die
 * Konfiguration; nach einer Beanstandung stehen darin die eingetippten Werte
 * des beanstandeten Formulars (nur dessen Felder). Nur fuer die ANZEIGE -
 * gespeichert ist davon nichts. */
$fe_anz = $fe_cfg; $fe_nanz = $fe_notify;
if (is_array($fe_x2)) {
    $fe_xw = $fe_x2['werte'];
    $fe_hinweise[] = fer_t('EINGABE.ZURUECK');
    if ($fe_x2['form'] === 'save') {
        foreach (array('country', 'subdivision', 'lang', 'subdivision2', 'group', 'locality', 'bridge_mode',
                       'bridge_luecke', 'urlaub_vorlauf', 'ics_url', 'ics_typ', 'ics_filter') as $fe_xk) {
            if (isset($fe_xw[$fe_xk])) { $fe_anz[$fe_xk] = $fe_xw[$fe_xk]; }
        }
        foreach (array('school', 'public', 'local_holidays', 'bridge', 'typ_streng', 'halbtag_frei', 'ics_jaehrlich',
                       'urlaub_als_ferien') as $fe_xk) {
            if (isset($fe_xw[$fe_xk])) { $fe_anz[$fe_xk] = (int) $fe_xw[$fe_xk]; }
        }
        foreach (array('notify_time' => 'time') as $fe_xk => $fe_xz) {
            if (isset($fe_xw[$fe_xk])) { $fe_nanz[$fe_xz] = $fe_xw[$fe_xk]; }
        }
        foreach (array('notify_audio' => 'audio', 'notify_push' => 'push', 'n_freetag' => 'freetag',
                       'n_ferienstart' => 'ferienstart', 'n_bridge' => 'bridge_month') as $fe_xk => $fe_xz) {
            if (isset($fe_xw[$fe_xk])) { $fe_nanz[$fe_xz] = (int) $fe_xw[$fe_xk]; }
        }
        // Nr. 36 b, Stufe 2: die Felder der Sprachausgabe zeigt ansage_formular_html() ueber die X-2-Hooks.
        $fe_anz['own'] = array();
        for ($fe_xi = 0; $fe_xi < 6; $fe_xi++) {
            $fe_anz['own'][$fe_xi] = array(
                'name' => isset($fe_xw['own_name.' . $fe_xi]) ? $fe_xw['own_name.' . $fe_xi] : '',
                'von' => isset($fe_xw['own_von.' . $fe_xi]) ? $fe_xw['own_von.' . $fe_xi] : '',
                'bis' => isset($fe_xw['own_bis.' . $fe_xi]) ? $fe_xw['own_bis.' . $fe_xi] : '',
                'typ' => isset($fe_xw['own_typ.' . $fe_xi]) ? $fe_xw['own_typ.' . $fe_xi] : 'ferien');
        }
    } elseif ($fe_x2['form'] === 'mqtt_save') {
        if (isset($fe_xw['mqtt_topic'])) { $fe_anz['mqtt_topic'] = $fe_xw['mqtt_topic']; }
        if (isset($fe_xw['mqtt_enabled'])) { $fe_anz['mqtt_enabled'] = (int) $fe_xw['mqtt_enabled']; }
        if (isset($fe_xw['befehle_mqtt_ein'])) { $fe_anz['befehle_mqtt_ein'] = (int) $fe_xw['befehle_mqtt_ein']; }
        if (isset($fe_xw['haus_kalender_ein'])) { $fe_anz['haus_kalender_ein'] = (int) $fe_xw['haus_kalender_ein']; }
        if (isset($fe_xw['haus_nachtruhe_frei_bis'])) { $fe_anz['haus_nachtruhe_frei_bis'] = (string) $fe_xw['haus_nachtruhe_frei_bis']; }
    }
}

/* Gruppe 19 (1.2.28, E5): der Hilfelink zeigt auf die eigene Wiki-Seite (seit 01.10.2026), nicht auf die Startseite. */
require_once __DIR__ . '/fassung.php';   // Fassung im Titel: gemeinsames Stueck fassung.php (21.11.2026)
if ($fe_frame) { LBWeb::lbheader(plugin_kopftitel('Ferien und Feiertage', __DIR__), 'https://wiki.loxberry.de/plugins/ferienfeiertage/start', 'help.html'); }

?>
<style>
.sm-wrap { max-width: 940px; margin: 0 auto; font-family: -apple-system, 'Segoe UI', Roboto, sans-serif; color: #333; }
.sm-wrap h2 { color: #6dac20; margin: 24px 0 10px; font-size: 1.15em; border-bottom: 2px solid #e0e0e0; padding-bottom: 6px; }
.sm-wrap label { display: block; font-weight: 600; font-size: 0.88em; color: #555; margin: 10px 0 4px; }
.sm-wrap input[type=text], .sm-wrap input[type=number], .sm-wrap select, .sm-wrap textarea {
  width: 100%; padding: 8px 10px; border: 1px solid #ccc; border-radius: 6px; font-size: 0.95em; box-sizing: border-box; }
.sm-wrap input[type=checkbox] { width: 17px; height: 17px; margin: 0; vertical-align: middle; }
.sm-row { display: flex; gap: 12px; flex-wrap: wrap; }
.sm-row > div { flex: 1; min-width: 150px; }
.sm-row > div > label:not([style]) { min-height: 2.6em; display: flex; align-items: flex-end; }
.sm-btn { background: #6dac20; color: #fff !important; border: 0; border-radius: 6px; padding: 10px 22px; font-size: 1em; cursor: pointer; margin-top: 18px; font-weight: 600; }
.sm-alert { border-radius: 8px; padding: 10px 14px; margin: 12px 0; }
.sm-ok { background: #e8f5e9; border: 1px solid #a5d6a7; }
.sm-err { background: #ffebee; border: 1px solid #ef9a9a; }
.sm-warn { background: #fff8e1; border: 1px solid #ffe082; }
.sm-info { background: #e3f2fd; border: 1px solid #90caf9; font-size: 0.9em; }
.sm-mono { font-family: ui-monospace, monospace; background: #f5f5f5; padding: 2px 6px; border-radius: 4px; }
.sm-small { font-size: 0.82em; color: #666; margin-top: 3px; }
.sm-hinweis { border: 1px solid #cfe3b0; background: #f2f8ea; border-radius: 6px;
    padding: 10px 12px; margin: 12px 0; font-size: 0.9em; }
/* Nr. 36 b, Stufe 2: Klassen des Formularblocks der gemeinsamen Sprachausgabe, wortgleich
   aus VORLAGE_hausstandard.css.html (.sm-hinweis steht schon darueber). */
.sm-feld { margin: 14px 0; }
.sm-feld > label { display: block; font-weight: 600; font-size: 0.9em; color: #555; margin: 0 0 4px; }
.sm-hilfe { font-size: 0.85em; color: #555; margin: 4px 0 0; max-width: 640px; }
.sm-tabs { display: flex; gap: 4px; margin: 14px 0 0; border-bottom: 2px solid #6dac20; flex-wrap: wrap; }
.sm-tab { background: #eee; border: 1px solid #ccc; border-bottom: 0; border-radius: 8px 8px 0 0; padding: 9px 18px; cursor: pointer; font-size: 0.95em; color: #444 !important; text-shadow: none !important;
  display: inline-block; text-decoration: none !important; }
.sm-tab:visited, .sm-tab:hover { text-decoration: none !important; }
.sm-tab.sm-active { background: #6dac20; color: #fff !important; border-color: #6dac20; font-weight: 600; }
.sm-pane { display: none; padding-top: 4px; }
.sm-pane.sm-active { display: block; }
.sm-log { text-shadow: none !important; background: #1e1e1e; color: #d4d4d4; font-family: ui-monospace, monospace; font-size: 0.82em; padding: 12px; border-radius: 8px; max-height: 480px; overflow: auto; white-space: pre-wrap; }
.sm-step { margin: 10px 0; padding: 10px 14px; background: #fafafa; border-left: 4px solid #6dac20; border-radius: 0 8px 8px 0; }
.sm-tbl { border-collapse: collapse; margin: 8px 0; }
.sm-tbl th, .sm-tbl td { border: 1px solid #ddd; padding: 6px 10px; text-align: left; font-size: 0.9em; }
.sm-tbl th { background: #f0f0f0; }
/* Wortgetreu aus VORLAGE_hausstandard.css.html (B54, 17.09.2026): jede Tabelle
   mit Eingabefeldern kommt in .sm-breit. lb-content schneidet seitlich ab; an
   BatterieBMS waren so zwei Spalten im Browser nicht erreichbar. */
.sm-breit { overflow-x: auto; -webkit-overflow-scrolling: touch; margin: 10px 0; }
.sm-breit .sm-tbl { margin: 0; min-width: 760px; }
.sm-wrap .sm-btn, .sm-wrap a.sm-btn, .sm-wrap button { text-shadow: none !important; box-shadow: none !important; }
.sm-wrap a.sm-btn, .sm-wrap a.sm-btn:visited, .sm-wrap a.sm-btn:hover { color: #fff !important; text-decoration: none; }

/* --- Einheitliches Kachel-Raster im Reiter Test (Hausstandard) --- */
.sm-h3 { color: #4f7d17; font-size: 1.0em; font-weight: 700; margin: 16px 0 2px; text-shadow: none !important; }
.sm-knopfreihe { display: flex; flex-wrap: wrap; gap: 10px; margin: 10px 0 4px; align-items: stretch; }
.sm-knopfreihe form { margin: 0; display: flex; flex-wrap: wrap; gap: 10px; max-width: 100%; }
.sm-knopfreihe form > label, .sm-knopfreihe form > input { align-self: center; }
@media (max-width: 640px) {
    .sm-wrap .sm-knopfreihe .sm-btn, .sm-wrap a.sm-btn, .sm-wrap button.sm-btn { min-width: 0; max-width: 100%; box-sizing: border-box; white-space: normal; flex-shrink: 1; }
    .sm-wrap select[data-role], .sm-wrap textarea[data-role], .sm-wrap input[data-role] { max-width: 100%; box-sizing: border-box; }
    .sm-wrap label { white-space: normal; }
    .sm-wrap code, .sm-wrap .sm-mono { overflow-wrap: anywhere; }
}
.sm-knopfreihe .sm-btn { flex: 0 0 auto; min-width: 250px; text-align: center;
    display: inline-flex; align-items: center; justify-content: center; line-height: 1.25; }
.sm-legende { display: flex; flex-wrap: wrap; gap: 14px; margin: 10px 0 2px; font-size: 0.86em; color: #555; }
.sm-legende span { display: inline-flex; align-items: center; gap: 6px; }
.sm-punkt { width: 13px; height: 13px; border-radius: 3px; display: inline-block; }
.sm-wrap .sm-btn.sm-b-lesen   { background: #6dac20 !important; }
.sm-wrap .sm-btn.sm-b-technik { background: #546e7a !important; }
.sm-wrap .sm-btn.sm-b-aktion  { background: #e0620d !important; }
/* Eigene Hover- und Fokusfarben je Gruppe - sonst uebernimmt der Rahmen. */
.sm-wrap .sm-btn.sm-b-lesen:hover,   .sm-wrap .sm-btn.sm-b-lesen:focus   { background: #5c9219 !important; color: #fff !important; }
.sm-wrap .sm-btn.sm-b-technik:hover, .sm-wrap .sm-btn.sm-b-technik:focus { background: #435962 !important; color: #fff !important; }
.sm-wrap .sm-btn.sm-b-aktion:hover,  .sm-wrap .sm-btn.sm-b-aktion:focus  { background: #b84f0a !important; color: #fff !important; }
.sm-punkt.sm-b-lesen   { background: #6dac20; }
.sm-punkt.sm-b-technik { background: #546e7a; }
.sm-punkt.sm-b-aktion  { background: #e0620d; }
/* Ein Auswahlfeld muss man als Auswahlfeld erkennen. Nachgezogen am
   05.09.2026 nach Regeln/04; Wortlaut aus VORLAGE_hausstandard.css.html.

   Am Geraet gemessen (LoxBerry 4.0.0.15, components.css): die Rahmen-CSS
   zeichnet seit der neuen Oberflaeche selbst einen Pfeil - Regel
   ".lb-content select". Darauf kann sich eine Plugin-Oberflaeche nicht
   verlassen: die Regel gibt es erst seit dieser Fassung, und die eigene
   Feldregel loescht sie, sobald sie die Kurzform "background:" benutzt.
   Dann steht ein Auswahlfeld da, das aussieht wie ein Textfeld.

   Die Raute im SVG wird als %23 geschrieben: eine rohe Raute beendet in
   einer CSS-Adresse den Wert. */
.sm-wrap select {
    appearance: none; -webkit-appearance: none; -moz-appearance: none;
    background-image: url("data:image/svg+xml;charset=UTF-8,%3Csvg xmlns='http://www.w3.org/2000/svg' width='14' height='9' viewBox='0 0 14 9'%3E%3Cpath d='M1 1l6 6 6-6' fill='none' stroke='%234f7d17' stroke-width='2'/%3E%3C/svg%3E");
    background-repeat: no-repeat; background-position: right 10px center;
    padding-right: 32px; cursor: pointer; }
.sm-tbl select { padding-right: 28px; background-position: right 7px center; }

/* Nachgetragen 05.09.2026: die Klasse stand im Quelltext, aber
   nirgends im Stilblock - der Kasten stand rahmenlos da. Wortlaut
   unveraendert aus VORLAGE_hausstandard.css.html. */
.sm-warnung { border: 1px solid #f0c9a0; background: #fdf4ec; border-radius: 6px;
    padding: 10px 12px; margin: 12px 0; font-size: 0.9em; }
/* X-2 (Regeln/04, Verbesserungsbau 01.10.2026): ein beanstandetes Feld nach
   der Umleitung. EIGENE Zutat, nicht aus VORLAGE_hausstandard.css.html; nur
   background-color, damit der Pfeil der Auswahlfelder bleibt. */
.sm-wrap .sm-beanstandet { border: 2px solid #e0620d !important; background-color: #fdf4ec !important; }
/* Welle Bild 18 (1.2.26): Bild der Bausteine aus dem gemeinsamen Musterprojekt, Seiten, Schritte und Hinweise
   je Baustein-Liste (wie Spotpreis Octopus 1.1.25). */
.sm-bild { margin: 12px 0; }
.sm-bild img { max-width: 100%; height: auto; border: 1px solid #ccc; border-radius: 4px; background: #fff; }
.sm-bild figcaption { font-size: .9em; color: #555; margin-top: 4px; }
.sm-wrap h4.sm-h4 { color: #4f7d17; font-size: 0.98em; font-weight: 700; margin: 22px 0 4px;
    padding-top: 10px; border-top: 1px solid #e0e0e0; }
.sm-schritte { margin: 6px 0 0 18px; padding: 0; }
.sm-schritte li { margin: 3px 0; }
/* Gruppe 1 (1.2.27): Kopierknopf der Namenstabelle (Reiter Einbindung). */
.sm-wrap button.sm-kopier { font-size: 0.8em; padding: 1px 6px; margin-left: 4px; border: 1px solid #ccc; border-radius: 4px;
    background: #f5f5f5; color: #333; cursor: pointer; text-shadow: none !important; box-shadow: none !important; }

</style>
<div class="sm-wrap">

<?php if ($fe_saved) { ?><div class="sm-alert sm-ok"><b><?php echo fer_t('TEXT.KONFIGURATION_GESPEICHERT'); ?></b> <?php echo fer_t('TEXT.INKL_SICHERUNGSKOPIE_FR_UPDATES_DI'); ?></div><?php } ?>
<?php if ($fe_note !== '') { ?><div class="sm-alert <?= $fe_note_art === 'err' ? 'sm-err' : ($fe_note_art === 'warn' ? 'sm-warn' : 'sm-ok') ?>"><?= fe_e($fe_note) ?></div><?php } ?>
<?php if ($fe_err !== '') { ?><div class="sm-alert sm-err"><b><?php echo fer_t('TEXT.FEHLER'); ?></b> <?= fe_e($fe_err) ?></div><?php } ?>
<?php /* Beanstandungen: gesammelt und gelb. Seit dem Verbesserungsbau
   01.10.2026 (Entscheidung 16) ist bei einer Beanstandung nichts gespeichert;
   die Ueberschrift sagt dann "Nicht uebernommen", und der Hinweis darunter
   sagt, dass die eingetippten Werte wieder im Formular stehen (X-2). */ ?>
<?php if ($fe_fehler) { ?><div class="sm-alert sm-warn"><b><?php echo fer_t($fe_saved ? 'TEXT.M_BEANSTANDUNG' : 'MELD.M_NICHT_GESPEICHERT'); ?></b>
<ul style="margin:6px 0 0 18px;padding:0;"><?php foreach ($fe_fehler as $fe_m) { ?><li><?= fe_e($fe_m) ?></li><?php } ?></ul></div><?php } ?>
<?php if ($fe_hinweise) { ?><div class="sm-alert sm-warn"><b><?php echo fer_t('MELD.M_HINWEIS'); ?></b>
<ul style="margin:6px 0 0 18px;padding:0;"><?php foreach ($fe_hinweise as $fe_m) { ?><li><?= fe_e($fe_m) ?></li><?php } ?></ul></div><?php } ?>

<?php if (!empty($fe_st)) { ?>
<div class="sm-alert sm-info">
<?php if (!empty($fe_st['quelle_da'])) { ?>
<?php if (empty($fe_st['ok'])) { ?><b><?php echo fer_t('MELD.OK0'); ?></b><br><?php } ?>
<?php /* ACHTUNG: 'heute' und 'schulfrei' sind ARRAY-SCHLUESSEL aus fer_state(),
   keine Anzeigetexte. Bis 1.0.1 standen hier fer_t('TEXT.HEUTE_2') bzw.
   fer_t('TEXT.SCHULFREI') - offensichtlich durch einen Durchlauf entstanden,
   der Zeichenketten pauschal in Sprachschluessel umgeschrieben hat. Auf
   Deutsch fiel das nicht auf, weil TEXT.HEUTE_2 zufaellig "heute" ergibt.
   Auf Englisch liefert derselbe Schluessel "today", der Zugriff geht ins
   Leere, und der gesamte Statuskasten bleibt leer. Diese Schluessel duerfen
   NIE uebersetzt werden. */ ?>
<b><?php echo fer_t('TEXT.HEUTE'); ?><?= fe_e(fe_d($fe_st['heute']['datum'])) ?>):</b>
<?= $fe_st['heute']['schulfrei'] ? '<b>' . fer_t('TEXT.SCHULFREI') . '</b>' : fer_t('TEXT.NORMALER_SCHULTAG') ?>
<?= $fe_st['heute']['feiertag'] ? ' &middot; ' . fer_t('TX.FEIERTAG') . ': <b>' . fe_e($fe_st['heute']['feiertag_name']) . '</b>' : '' ?>
<?= $fe_st['heute']['ferien'] ? ' &middot; ' . fer_t('TX.FERIEN') . ': <b>' . fe_e($fe_st['heute']['ferien_name']) . '</b>' : '' ?>
<?= $fe_st['heute']['bruecke'] ? ' &middot; <b>' . fer_t('TEXT.BRCKENTAG') . '</b>' : '' ?><br>
<b><?php echo fer_t('TEXT.MORGEN'); ?></b> <?= $fe_st['morgen']['schulfrei'] ? '<b>' . fer_t('TEXT.SCHULFREI') . '</b>' : fer_t('TX.SCHULTAG') ?>
<?= $fe_st['morgen']['feiertag'] ? ' (' . fe_e($fe_st['morgen']['feiertag_name']) . ')' : '' ?>
<?= $fe_st['morgen']['ferien'] ? ' (' . fe_e($fe_st['morgen']['ferien_name']) . ')' : '' ?><br>
<?php if ($fe_st['naechste']['in'] >= 0) { ?>
<?= $fe_st['naechste']['rest'] > 0
    ? sprintf(fer_t('TX.FERIEN_LAUFEN'), fe_e($fe_st['naechste']['name']), (int) $fe_st['naechste']['rest'], fe_e(fe_d($fe_st['naechste']['bis'])))
    : sprintf(fer_t('TX.FERIEN_KOMMEN'), fe_e($fe_st['naechste']['name']), (int) $fe_st['naechste']['in'], fe_e(fe_d($fe_st['naechste']['von'])), fe_e(fe_d($fe_st['naechste']['bis'])), (int) $fe_st['naechste']['dauer']) ?><br>
<?php } ?>
<?php if ($fe_st['feiertag_naechster']['in'] >= 0) { ?>
<?php echo fer_t('TEXT.NCHSTER_FEIERTAG'); ?> <b><?= fe_e($fe_st['feiertag_naechster']['name']) ?></b> in <?= (int) $fe_st['feiertag_naechster']['in'] ?> <?php echo fer_t('TEXT.TAGEN'); ?><?= fe_e(fe_d($fe_st['feiertag_naechster']['datum'])) ?>)<br>
<?php } ?>
<?php /* Die Zahl, die ein Wochenende von den Sommerferien unterscheidet.
   Sie steht bewusst hier oben und nicht in einem Reiter: es ist die einzige
   Angabe des Plugins, an der eine Heizungsentscheidung haengt. */ ?>
<?php if (isset($fe_st['heute']['freitage'])) { ?>
<b><?php echo fer_t('T12.SB_FREITAGE'); ?></b>
<?= (int) $fe_st['heute']['freitage'] > 0
    ? sprintf(fe_e(fer_t('T12.SB_FREITAGE_N')), (int) $fe_st['heute']['freitage'])
    : sprintf(fe_e(fer_t('T12.SB_FREITAGE_0')), (int) $fe_st['morgen']['freitage']) ?><br>
<?php } ?>
<?php if (!empty($fe_st['urlaub']['aktiv'])) { ?>
<b><?php echo fer_t('T12.SB_URLAUB'); ?></b>
<?= sprintf(fe_e(fer_t('T12.SB_URLAUB_N')), fe_e($fe_st['urlaub']['name']),
    (int) $fe_st['urlaub']['rest']) ?>
<?= !empty($fe_st['urlaub']['heim']) ? ' <b>' . fe_e(fer_t('T12.SB_HEIM')) . '</b>' : '' ?><br>
<?php } ?>
<span class="sm-small"><?php echo fer_t('TEXT.DATEN_REICHEN_BIS'); ?> <?= fe_e(fe_d($fe_st['reicht_bis'])) ?> <?php echo fer_t('TEXT.STAND'); ?> <?= fe_e(substr((string) $fe_st['stand_ok'], 0, 10)) ?><?= !empty($fe_st['teilausfall']) ? ' &middot; ' . fe_e(sprintf(fer_t('MELD.TEILAUSFALL'), implode(', ', (array) $fe_st['teilausfall']))) : '' ?></span>
<?php } else { ?>
<b><?php echo fer_t('TEXT.NOCH_KEINE_DATEN_GELADEN'); ?></b> <?php echo fer_t('TEXT.BITTE_UNTEN_LAND_UND_BUNDESLAND_WH'); ?>
<?php } ?>
</div>
<?php if (!empty($fe_st['warnung'])) { ?><div class="sm-alert sm-warn"><b><?php echo fer_t('TEXT.ACHTUNG'); ?></b> <?php echo fer_t('TEXT.DIE_FERIEN_FEIERTAGSDATEN_REICHEN_'); ?></div><?php } ?>
<?php } ?>

<?php /* Kopf (Entscheidung Nr. 43, seit 1.2.24): Statusuebersicht ueber den
   Reitern, immer sichtbar (der Tageskasten darueber nur mit Daten). Nur
   $fe_cfg und $fe_st (fer_state(), oben schon gelesen) - keine eigene
   Abfrage. Einen Dienst gibt es nicht: der Minuten-Cron (bin/cron.php)
   holt die Daten und meldet ueber MQTT. */
$fe_k_land = isset($fe_cfg['country']) && is_string($fe_cfg['country']) ? $fe_cfg['country'] : '';
$fe_k_sub = isset($fe_cfg['subdivision']) && is_string($fe_cfg['subdivision']) ? $fe_cfg['subdivision'] : '';
$fe_k_ts = !empty($fe_st['stand_ok']) ? strtotime((string) $fe_st['stand_ok']) : false;
$fe_k_alter = isset($fe_st['alter_tage']) ? (int) $fe_st['alter_tage'] : -1; ?>
<table class="sm-tbl" style="max-width:620px">
<tr><th><?php echo fer_t('TEXT.KOPF_EIGENSCHAFT'); ?></th><th><?php echo fer_t('TEXT.KOPF_WERT'); ?></th></tr>
<tr><td><?php echo fer_t('TEXT.KOPF_DIENST'); ?></td><td><?php echo fer_t('TEXT.KOPF_OHNE_DIENST'); ?></td></tr>
<tr><td><?php echo fer_t('TEXT.REGION'); ?></td>
    <td><?= fe_e(in_array($fe_k_land, fer_laender(), true) ? fer_t('LAND.' . $fe_k_land) : $fe_k_land) ?><?= $fe_k_sub !== '' ? ' &middot; ' . fe_e($fe_k_sub) : '' ?></td></tr>
<tr><td><?php echo fer_t('TEXT.KOPF_DATEN'); ?></td>
<?php if (empty($fe_st['quelle_da'])) { ?>
    <td><?php echo fer_t('TEXT.NOCH_KEINE_DATEN_GELADEN'); ?></td>
<?php } elseif (!empty($fe_st['ok'])) { ?>
    <td><?php echo fer_t('TEXT.KOPF_DATEN_OK'); ?></td>
<?php } else { ?>
    <td><?php echo fer_t('TEXT.KOPF_DATEN_LUECKE'); ?></td>
<?php } ?></tr>
<tr><td><?php echo fer_t('TEXT.KOPF_ABRUF'); ?></td>
    <td><?= $fe_k_ts ? fe_e(date('d.m.Y H:i', $fe_k_ts))
        . ($fe_k_alter > 0 ? ' (' . fe_e(sprintf(fer_t('TEXT.KOPF_VOR_TAGEN'), $fe_k_alter)) . ')'
           : ($fe_k_alter === 0 ? ' (' . fe_e(fer_t('TEXT.KOPF_HEUTE')) . ')' : ''))
        : '&ndash;' ?></td></tr>
</table>

<?php /* Echte Verweise, keine <div>-Attrappen.
   Bis 1.0.1 waren die Reiter <div>-Elemente, die erst ein Klick-Empfaenger
   in JavaScript benutzbar machte. Alle Bereiche stehen aber auf
   display:none, und sm-active setzte ausschliesslich dieses JavaScript -
   ohne JavaScript war die Seite deshalb LEER. Jetzt entscheidet der Server,
   was sichtbar ist; das JavaScript schaltet nur noch schneller um, damit
   nicht jeder Reiterwechsel die Seite neu laedt. */ ?>
<div class="sm-tabs">
    <a class="sm-tab<?= fe_aktiv('tab-settings') ?>" data-pane="tab-settings" href="index.php?form=settings"><?php echo fer_t('REITER.EINSTELLUNGEN'); ?></a>
    <a class="sm-tab<?= fe_aktiv('tab-schaubild') ?>" data-pane="tab-schaubild" href="index.php?form=schaubild"><?php echo fer_t('SCHAUBILD.REITER'); ?></a>
    <a class="sm-tab<?= fe_aktiv('tab-mqtt') ?>" data-pane="tab-mqtt" href="index.php?form=mqtt"><?php echo fer_t('REITER.MQTT'); ?></a>
    <a class="sm-tab<?= fe_aktiv('tab-loxone') ?>" data-pane="tab-loxone" href="index.php?form=loxone"><?php echo fer_t('REITER.LOXONE'); ?></a>
    <a class="sm-tab<?= fe_aktiv('tab-bridge') ?>" data-pane="tab-bridge" href="index.php?form=bridge"><?php echo fer_t('REITER.BRUECKENTAGE'); ?></a>
    <a class="sm-tab<?= fe_aktiv('tab-vacation') ?>" data-pane="tab-vacation" href="index.php?form=vacation"><?php echo fer_t('REITER.FERIEN'); ?></a>
    <a class="sm-tab<?= fe_aktiv('tab-holiday') ?>" data-pane="tab-holiday" href="index.php?form=holiday"><?php echo fer_t('REITER.FEIERTAGE'); ?></a>
    <?php /* data-reload: dieser eine Reiter laedt die Seite wirklich neu.
       Die Selbstpruefung ruft den eigenen Endpunkt auf, und das soll sie nur
       dann tun, wenn jemand hinsieht - nicht bei jedem Seitenaufbau. Ohne das
       Neuladen waere der Reiter leer, weil sein Inhalt serverseitig gar nicht
       erst erzeugt wurde. */ ?>
    <a class="sm-tab<?= fe_aktiv('tab-test') ?>" data-pane="tab-test" data-reload="1" href="index.php?form=test"><?php echo fer_t('REITER.TEST'); ?></a>
    <a class="sm-tab<?= fe_aktiv('tab-log') ?>" data-pane="tab-log" href="index.php?form=log"><?php echo fer_t('REITER.LOG'); ?></a>
</div>

<!-- ================= <?php echo fer_t('TEXT.EINSTELLUNGEN'); ?> ================= -->
<div class="sm-pane<?= fe_aktiv('tab-settings') ?>" id="tab-settings">
<div class="sm-hinweis"><?php echo fer_t('TEXT.WAS_IST_DAS'); ?></div>
<?php /* Gruppe 19 (1.2.28, N4/E-E10): "Jetzt abrufen" ist orange - im Reiter kommt kein grauer Knopf mehr vor (Regeln/04). */ ?>
<div class="sm-legende">
<span><i class="sm-punkt sm-b-aktion"></i> <?php echo fer_t('LEGENDE.AKTION'); ?></span>
</div>
<form action="index.php" method="post" autocomplete="off">
  <?php echo fer_fmt(); ?>
<input data-role="none" type="hidden" name="save" value="1">
<input data-role="none" type="hidden" name="activetab" value="tab-settings">

<h2><?php echo fer_t('TEXT.REGION'); ?></h2>
<div class="sm-row">
    <div>
        <label><?php echo fer_t('TEXT.LAND'); ?></label>
        <select data-role="none" name="country"<?= fe_x2m('country') ?>>
<?php /* O5 (1.2.16): die Laendernamen aus der Sprachdatei. */
foreach (fer_laender() as $fe_k) { ?>
            <option value="<?= $fe_k ?>"<?= $fe_anz['country'] === $fe_k ? ' selected' : '' ?>><?= fe_e(fer_t('LAND.' . $fe_k)) ?></option>
<?php } ?>
        </select>
        <div class="sm-small"><?php echo fer_t('TEXT.NACH_DEM_WECHSEL_SPEICHERN_DANACH_'); ?></div>
    </div>
    <div>
        <label><?php echo fer_t('TEXT.BUNDESLAND_REGION'); ?></label>
<?php if ($fe_subs) { ?>
        <select data-role="none" name="subdivision"<?= fe_x2m('subdivision') ?>>
            <option value=""><?php echo fer_t('TEXT.GANZES_LAND_NUR_BUNDESWEITE_FEIERT'); ?></option>
<?php /* O2 (1.2.16): eine gespeicherte Region, die nicht in der Liste steht,
   bleibt waehlbar. Bis 1.2.15 wurde sie beim naechsten unveraenderten
   Speichern still zu "Ganzes Land" - der Browser schickte die erste Zeile. */
if (is_string($fe_anz['subdivision']) && $fe_anz['subdivision'] !== '' && !isset($fe_subs[$fe_anz['subdivision']])) { ?>
            <option value="<?= fe_e($fe_anz['subdivision']) ?>" selected><?= fe_e($fe_anz['subdivision']) ?> (<?php echo fer_t('MELD.NICHT_IN_LISTE'); ?>)</option>
<?php } ?>
<?php foreach ($fe_subs as $fe_code => $fe_name) { ?>
            <option value="<?= fe_e($fe_code) ?>"<?= $fe_anz['subdivision'] === $fe_code ? ' selected' : '' ?>><?= fe_e($fe_name) ?> (<?= fe_e($fe_code) ?>)</option>
<?php } ?>
        </select>
<?php } else { ?>
        <input data-role="none" type="text" name="subdivision"<?= fe_x2m('subdivision') ?> value="<?= fe_e($fe_anz['subdivision']) ?>" placeholder="z. B. DE-BY">
        <div class="sm-small"><?php echo fer_t('TEXT.LISTE_KONNTE_NICHT_GELADEN_WERDEN_'); ?></div>
<?php } ?>
    </div>
    <div>
        <label><?php echo fer_t('T12.SPRACHE_NAMEN'); ?></label>
        <select data-role="none" name="lang"<?= fe_x2m('lang') ?>>
<?php foreach (array('DE' => 'Deutsch', 'EN' => 'English', 'FR' => 'Fran&ccedil;ais', 'IT' => 'Italiano',
                     'NL' => 'Nederlands', 'PL' => 'Polski', 'CS' => '&Ccaron;e&scaron;tina') as $fe_k => $fe_v) { ?>
            <option value="<?= $fe_k ?>"<?= $fe_anz['lang'] === $fe_k ? ' selected' : '' ?>><?= $fe_v ?></option>
<?php } ?>
        </select>
        <div class="sm-small"><?php echo fer_t('T12.SPRACHE_NAMEN_H'); ?></div>
    </div>
</div>

<div class="sm-row" style="margin-top:8px;">
    <div>
        <label><?php echo fer_t('T12.REGION2'); ?></label>
<?php if ($fe_subs) { ?>
        <select data-role="none" name="subdivision2"<?= fe_x2m('subdivision2') ?>>
            <option value=""><?php echo fer_t('T12.REGION2_AUS'); ?></option>
<?php if (is_string($fe_anz['subdivision2']) && $fe_anz['subdivision2'] !== '' && !isset($fe_subs[$fe_anz['subdivision2']])) { ?>
            <option value="<?= fe_e($fe_anz['subdivision2']) ?>" selected><?= fe_e($fe_anz['subdivision2']) ?> (<?php echo fer_t('MELD.NICHT_IN_LISTE'); ?>)</option>
<?php } ?>
<?php foreach ($fe_subs as $fe_code => $fe_name) { ?>
            <option value="<?= fe_e($fe_code) ?>"<?= $fe_anz['subdivision2'] === $fe_code ? ' selected' : '' ?>><?= fe_e($fe_name) ?> (<?= fe_e($fe_code) ?>)</option>
<?php } ?>
        </select>
<?php } else { ?>
        <input data-role="none" type="text" name="subdivision2"<?= fe_x2m('subdivision2') ?> value="<?= fe_e($fe_anz['subdivision2']) ?>" placeholder="z. B. DE-BW">
<?php } ?>
        <div class="sm-small"><?php echo fer_t('T12.REGION2_H'); ?></div>
    </div>
<?php $fe_gruppen = function_exists('fer_gruppen') ? fer_gruppen($fe_land) : array(); ?>
<?php if ($fe_gruppen) { ?>
    <div>
        <label><?php echo fer_t('T12.SCHULART'); ?></label>
        <select data-role="none" name="group"<?= fe_x2m('group') ?>>
            <option value=""><?php echo fer_t('T12.SCHULART_ALLE'); ?></option>
<?php foreach ($fe_gruppen as $fe_code => $fe_name) { ?>
            <option value="<?= fe_e($fe_code) ?>"<?= $fe_anz['group'] === $fe_code ? ' selected' : '' ?>><?= fe_e($fe_name) ?> (<?= fe_e($fe_code) ?>)</option>
<?php } ?>
        </select>
        <div class="sm-small"><?php echo fer_t('T12.SCHULART_H'); ?></div>
    </div>
<?php } else { ?>
    <?php /* Kein Feld ohne Wirkung: fuehrt das Land keine Schularten, gibt es
       auch nichts auszuwaehlen. Der bestehende Wert wird trotzdem
       mitgeschickt, damit ihn ein Speichern nicht loescht. */ ?>
    <input data-role="none" type="hidden" name="group" value="<?= fe_e($fe_anz['group']) ?>">
<?php } ?>
</div>
<div class="sm-row" style="margin-top:8px;">
    <div>
        <label><?php echo fer_t('TEXT.ARBEITSORT_GEMEINDE_RTLICHE_SONDER'); ?></label>
        <select data-role="none" name="locality"<?= fe_x2m('locality') ?>>
            <option value=""<?= $fe_anz['locality'] === '' ? ' selected' : '' ?>><?php echo fer_t('TEXT.ALLE_ANDEREN_STDTE_UND_GEMEINDEN'); ?></option>
            <option value="DE-BY-AU"<?= $fe_anz['locality'] === 'DE-BY-AU' ? ' selected' : '' ?>><?php echo fer_t('TEXT.STADTGEBIET_AUGSBURG_MIT_FRIEDENSF'); ?></option>
            <option value="BY-EV"<?= $fe_anz['locality'] === 'BY-EV' ? ' selected' : '' ?>><?php echo fer_t('TEXT.BAYERN_BERWIEGEND_EVANGELISCHE_GEM'); ?></option>
            <option value="SN-KATH"<?= $fe_anz['locality'] === 'SN-KATH' ? ' selected' : '' ?>><?php echo fer_t('TEXT.SACHSEN_KATHOLISCHE_GEMEINDE_IM_SO'); ?></option>
            <option value="TH-KATH"<?= $fe_anz['locality'] === 'TH-KATH' ? ' selected' : '' ?>><?php echo fer_t('TEXT.THRINGEN_EICHSFELD_BZW_KATHOLISCHE'); ?></option>
        </select>
        <div class="sm-small"><?php echo fer_t('TEXT.DREI_FEIERTAGE_GELTEN'); ?> <b><?php echo fer_t('TEXT.NICHT_IM_GANZEN_BUNDESLAND'); ?></b><?php echo fer_t('TEXT.SONDERN_NUR_IN_BESTIMMTEN_GEMEINDE'); ?><br>
        <?php echo fer_t('TEXT.TEXT'); ?> <b><?php echo fer_t('TEXT.MARI_HIMMELFAHRT'); ?></b> <?php echo fer_t('TEXT.IST_IN_BAYERN_NUR_IN_DEN_RUND_1_70'); ?><br>
        &bull; <b><?php echo fer_t('TEXT.FRONLEICHNAM'); ?></b> <?php echo fer_t('TEXT.IST_IN_SACHSEN_NUR_IN_DEN_KATHOLIS'); ?><br>
        &bull; <b><?php echo fer_t('TEXT.FRIEDENSFEST'); ?></b> <?php echo fer_t('TEXT.GILT_NUR_IM_STADTGEBIET_AUGSBURG'); ?><br>
        <?php echo fer_t('TEXT.IM_ZWEIFEL_HILFT_DIE_GEMEINDE_ODER'); ?></div>
    </div>
</div>
<div style="margin-top:8px;">
    <label style="display:inline-flex;align-items:center;gap:6px;margin-right:20px;">
        <input data-role="none" type="checkbox" name="school" <?= !empty($fe_anz['school']) ? 'checked' : '' ?>> <?php echo fer_t('TEXT.SCHULFERIEN_AUSWERTEN'); ?>
    </label>
    <label style="display:inline-flex;align-items:center;gap:6px;margin-right:20px;">
        <input data-role="none" type="checkbox" name="public" <?= !empty($fe_anz['public']) ? 'checked' : '' ?>> <?php echo fer_t('TEXT.GESETZLICHE_FEIERTAGE_AUSWERTEN'); ?>
    </label>
    <label style="display:inline-flex;align-items:center;gap:6px;margin-right:20px;">
        <input data-role="none" type="checkbox" name="local_holidays" <?= !empty($fe_anz['local_holidays']) ? 'checked' : '' ?>> <?php echo fer_t('TEXT.AUCH_NUR_RTLICHE_FEIERTAGE'); ?>
    </label>
    <label style="display:inline-flex;align-items:center;gap:6px;">
        <input data-role="none" type="checkbox" name="bridge" <?= !empty($fe_anz['bridge']) ? 'checked' : '' ?>> <?php echo fer_t('TEXT.BRCKENTAGE_ERKENNEN'); ?>
    </label>
    <div class="sm-small"><?php echo fer_t('TEXT.AUCH_NUR_RTLICHE_FEIERTAGE_NIMMT'); ?> <b><?php echo fer_t('MELD.ALLE'); ?></b> <?php echo fer_t('TEXT.ORTSGEBUNDENEN_FEIERTAGE_DER_REGIO'); ?> <b><?php echo fer_t('TEXT.BRCKENTAG'); ?></b> <?php echo fer_t('TEXT.IST_EIN_WERKTAG_ZWISCHEN_FEIERTAG_'); ?></div>
</div>
<div class="sm-alert sm-info" style="margin-top:10px;"><?php echo fer_t('TEXT.DATENQUELLE'); ?> <b><?php echo fer_t('TEXT.OPENHOLIDAYSAPI_ORG'); ?></b> <?php echo fer_t('TEXT.AMTLICHE_FERIEN_UND_FEIERTAGSDATEN'); ?></div>

<h2><?php echo fer_t('T12.H_AUSWERTUNG'); ?></h2>
<div class="sm-row">
    <div>
        <label><?php echo fer_t('T12.BRUECKENMODUS'); ?></label>
        <select data-role="none" name="bridge_mode"<?= fe_x2m('bridge_mode') ?> id="bridge_mode" onchange="feBruecke()">
            <option value="klassisch"<?= $fe_anz['bridge_mode'] !== 'erweitert' ? ' selected' : '' ?>><?php echo fer_t('T12.BM_KLASSISCH'); ?></option>
            <option value="erweitert"<?= $fe_anz['bridge_mode'] === 'erweitert' ? ' selected' : '' ?>><?php echo fer_t('T12.BM_ERWEITERT'); ?></option>
        </select>
        <div class="sm-small"><?php echo fer_t('T12.BM_H'); ?></div>
    </div>
    <div id="luecke_feld">
        <label><?php echo fer_t('T12.LUECKE'); ?></label>
        <input data-role="none" type="<?= fe_x2typ('bridge_luecke') ?>" name="bridge_luecke"<?= fe_x2m('bridge_luecke') ?> min="1" max="4" value="<?= fe_x2zahl('bridge_luecke', $fe_anz['bridge_luecke']) ?>">
        <div class="sm-small"><?php echo fer_t('T12.LUECKE_H'); ?></div>
    </div>
    <div>
        <label><?php echo fer_t('T12.VORLAUF'); ?></label>
        <input data-role="none" type="<?= fe_x2typ('urlaub_vorlauf') ?>" name="urlaub_vorlauf"<?= fe_x2m('urlaub_vorlauf') ?> min="0" max="14" value="<?= fe_x2zahl('urlaub_vorlauf', $fe_anz['urlaub_vorlauf']) ?>">
        <div class="sm-small"><?php echo fer_t('T12.VORLAUF_H'); ?></div>
    </div>
</div>
<div style="margin-top:10px;">
    <label style="display:inline-flex;align-items:center;gap:6px;">
        <input data-role="none" type="checkbox" name="urlaub_als_ferien" <?= !empty($fe_anz['urlaub_als_ferien']) ? 'checked' : '' ?>> <?php echo fe_e(fer_t('T12.URLAUB_ALS_FERIEN')); ?>
    </label>
    <div class="sm-small"><?php echo fe_e(fer_t('T12.URLAUB_ALS_FERIEN_H')); ?></div>
</div>
<div style="margin-top:10px;">
    <label style="display:inline-flex;align-items:center;gap:6px;margin-right:20px;">
        <input data-role="none" type="checkbox" name="typ_streng" <?= !empty($fe_anz['typ_streng']) ? 'checked' : '' ?>> <?php echo fer_t('T12.TYP_STRENG'); ?>
    </label>
    <label style="display:inline-flex;align-items:center;gap:6px;">
        <input data-role="none" type="checkbox" name="halbtag_frei" <?= !empty($fe_anz['halbtag_frei']) ? 'checked' : '' ?>> <?php echo fer_t('T12.HALBTAG_FREI'); ?>
    </label>
    <div class="sm-small"><?php echo fer_t('T12.TYP_STRENG_H'); ?></div>
    <?php /* Keine Vermutung, sondern die Zahl aus den geladenen Daten dieser
       Anlage. Wer eine Auswahl trifft, soll vorher wissen, was sie ergibt. */ ?>
    <div class="sm-hinweis"><?= sprintf(fe_e(fer_t('T12.BETRIFFT')),
        (int) $fe_stat['feiertage_fremd'], (int) $fe_stat['ferien_fremd'],
        (int) $fe_stat['halbtage'], (int) $fe_stat['gesamt']) ?>
    <?php if ($fe_stat['arten']) { $fe_al = array();
        foreach ($fe_stat['arten'] as $fe_ak => $fe_an) { $fe_al[] = $fe_ak . ': ' . $fe_an; }
        echo '<br>' . fe_e(fer_t('T12.BETRIFFT_ARTEN')) . ' ' . fe_e(implode(', ', $fe_al)); } ?>
    </div>
</div>

<h2><?php echo fer_t('T12.H_KALENDER'); ?></h2>
<div class="sm-small"><?php echo fer_t('T12.ICS_ERKLAERUNG'); ?></div>
<div class="sm-row" style="margin-top:6px;">
    <div style="flex:2;">
        <label><?php echo fer_t('T12.ICS_URL'); ?></label>
        <input data-role="none" type="text" name="ics_url"<?= fe_x2m('ics_url') ?> value="<?= fe_e($fe_anz['ics_url']) ?>" placeholder="https://calendar.google.com/calendar/ical/.../basic.ics">
        <div class="sm-small"><?php echo fer_t('T12.ICS_URL_H'); ?></div>
    </div>
    <div>
        <label><?php echo fer_t('T12.ICS_TYP'); ?></label>
        <select data-role="none" name="ics_typ"<?= fe_x2m('ics_typ') ?>>
            <option value="urlaub"<?= $fe_anz['ics_typ'] === 'urlaub' ? ' selected' : '' ?>><?php echo fer_t('TEXT.URLAUB_ABWESEND'); ?></option>
            <option value="ferien"<?= $fe_anz['ics_typ'] === 'ferien' ? ' selected' : '' ?>><?php echo fer_t('TEXT.WIE_FERIEN_2'); ?></option>
            <option value="feiertag"<?= $fe_anz['ics_typ'] === 'feiertag' ? ' selected' : '' ?>><?php echo fer_t('TEXT.WIE_FEIERTAG_2'); ?></option>
        </select>
    </div>
    <div>
        <label><?php echo fer_t('T12.ICS_FILTER'); ?></label>
        <input data-role="none" type="text" name="ics_filter"<?= fe_x2m('ics_filter') ?> value="<?= fe_e($fe_anz['ics_filter']) ?>" placeholder="Urlaub">
        <div class="sm-small"><?php echo fer_t('T12.ICS_FILTER_H'); ?></div>
    </div>
</div>
<?php /* Gruppe 19 (1.2.28, V4 Option E): ab Werk aus, wirkt nur mit Filterwort. */ ?>
<label style="display:inline-flex;align-items:center;gap:6px;">
    <input data-role="none" type="checkbox" name="ics_jaehrlich" <?= !empty($fe_anz['ics_jaehrlich']) ? 'checked' : '' ?>> <?php echo fe_e(fer_t('T12.ICS_JAEHRLICH')); ?>
</label>
<div class="sm-small"><?php echo fe_e(fer_t('T12.ICS_JAEHRLICH_H')); ?></div>

<h2><?php echo fer_t('TEXT.EIGENE_TERMINE_OPTIONAL'); ?></h2>
<div class="sm-small"><?php echo fer_t('TEXT.FR_BETRIEBSFERIEN_URLAUB_ODER_SCHU'); ?><br>
&bull; <b><?php echo fer_t('TEXT.WIE_FERIEN'); ?></b> <?php echo fer_t('TEXT.ZHLT_IN'); ?> <span class="sm-mono"><?php echo fer_t('TEXT.FERIEN'); ?></span>/<span class="sm-mono"><?php echo fer_t('TEXT.SCHULFREI_2'); ?></span>.<br>
&bull; <b><?php echo fer_t('TEXT.WIE_FEIERTAG'); ?></b> <?php echo fer_t('TEXT.ZUSTZLICH_IN'); ?> <span class="sm-mono"><?php echo fer_t('TEXT.FEIERTAG'); ?></span>.<br>
&bull; <b><?php echo fer_t('TEXT.URLAUB_ABWESEND_2'); ?></b> <?php echo fer_t('TEXT.BEDEUTET_DAS_HAUS_IST_LEER_ZUSTZLI'); ?>&#32;
<span class="sm-mono"><?php echo fer_t('TEXT.URLAUB_1'); ?></span> <?php echo fer_t('TEXT.GESETZT_DAMIT_LOXONE_AUTOMATISCH_I'); ?> <b><?php echo fer_t('TEXT.URLAUBSMODUS'); ?></b> <?php echo fer_t('TEXT.GEHEN_KANN_ANWESENHEITSSIMULATION_'); ?> <span class="sm-mono"><?php echo fer_t('TEXT.URLAUBENDE_1'); ?></span> <?php echo fer_t('TEXT.AM_LETZTEN_URLAUBSTAG_LSST_SICH_DA'); ?><br>
<?php echo fer_t('TEXT.DAS_DATUM_BEZEICHNET_GANZE_TAGE_AB'); ?> <span class="sm-mono"><?php echo fer_t('TEXT.URLAUBENDE'); ?></span> <?php echo fer_t('TEXT.WIEDER_AUF_SCHRITT4D_EIN_VORZIEHEN'); ?></div>
<div class="sm-breit">
<table class="sm-tbl" style="width:100%;">
<tr><th style="width:30%;"><?php echo fer_t('TEXT.BEZEICHNUNG'); ?></th><th style="width:20%;"><?php echo fer_t('TEXT.VON_JJJJ_MM_TT'); ?></th><th style="width:20%;"><?php echo fer_t('MELD.SP_BIS'); ?></th><th style="width:24%;"><?php echo fer_t('MELD.SP_ART'); ?></th></tr>
<?php for ($fe_i = 0; $fe_i < 6; $fe_i++) {
    $fe_o = isset($fe_anz['own'][$fe_i]) ? (array) $fe_anz['own'][$fe_i] : array();
    $fe_o += array('name' => '', 'von' => '', 'bis' => '', 'typ' => 'ferien'); ?>
<tr>
<td><input data-role="none" type="text" name="own_name[]"<?= fe_x2m('own_name.' . $fe_i) ?> value="<?= fe_e($fe_o['name']) ?>" placeholder="<?= $fe_i === 0 ? 'z. B. Betriebsferien' : '' ?>"></td>
<td><input data-role="none" type="text" name="own_von[]"<?= fe_x2m('own_von.' . $fe_i) ?> value="<?= fe_e($fe_o['von']) ?>" placeholder="2026-08-03"></td>
<td><input data-role="none" type="text" name="own_bis[]"<?= fe_x2m('own_bis.' . $fe_i) ?> value="<?= fe_e($fe_o['bis']) ?>" placeholder="2026-08-14"></td>
<td><select data-role="none" name="own_typ[]"<?= fe_x2m('own_typ.' . $fe_i) ?>>
    <option value="ferien"<?= ($fe_o['typ'] !== 'feiertag' && $fe_o['typ'] !== 'urlaub') ? ' selected' : '' ?>><?php echo fer_t('TEXT.WIE_FERIEN_2'); ?></option>
    <option value="feiertag"<?= $fe_o['typ'] === 'feiertag' ? ' selected' : '' ?>><?php echo fer_t('TEXT.WIE_FEIERTAG_2'); ?></option>
    <option value="urlaub"<?= $fe_o['typ'] === 'urlaub' ? ' selected' : '' ?>><?php echo fer_t('TEXT.URLAUB_ABWESEND'); ?></option>
</select></td>
</tr>
<?php } ?>
</table>
</div>

<h2><?php echo fer_t('TEXT.BENACHRICHTIGUNGEN'); ?></h2>
<div style="margin-bottom:10px;">
    <label style="display:inline-flex;align-items:center;gap:6px;margin-right:24px;">
        <input data-role="none" type="checkbox" name="notify_audio" <?= !empty($fe_nanz['audio']) ? 'checked' : '' ?>> <?php echo fer_t('TEXT.AUDIOAUSGABE_AKTIV'); ?>
    </label>
    <label style="display:inline-flex;align-items:center;gap:6px;">
        <input data-role="none" type="checkbox" name="notify_push" <?= !empty($fe_nanz['push']) ? 'checked' : '' ?>> <?php echo fer_t('TEXT.PUSH_NACHRICHT_AKTIV'); ?>
    </label>
    <div class="sm-small"><?php echo fer_t('TEXT.BEIDES_AN_ANSAGE_PUSH_NUR_EINES_AN'); ?> <span class="sm-mono"><?php echo fer_t('TEXT.ANN_1'); ?></span> <?php echo fer_t('TEXT.ANLEITUNG_SCHRITT_4'); ?></div>
</div>
<div class="sm-row">
    <div>
        <label><?php echo fer_t('TEXT.MELDEZEIT_AM_VORABEND'); ?></label>
        <input data-role="none" type="text" name="notify_time"<?= fe_x2m('notify_time') ?> value="<?= fe_e($fe_nanz['time']) ?>" placeholder="19:00">
    </div>
    <div>
        <label style="min-height:2.6em;display:flex;align-items:flex-end;"><?php echo fer_t('TEXT.TEXT_2'); ?></label>
        <label style="display:inline-flex;align-items:center;gap:6px;font-weight:600;">
            <input data-role="none" type="checkbox" name="n_freetag" <?= !empty($fe_nanz['freetag']) ? 'checked' : '' ?>> <?php echo fer_t('TEXT.MELDEN_WENN_MORGEN_SCHULFREI_IST'); ?>
        </label><br>
        <label style="display:inline-flex;align-items:center;gap:6px;font-weight:600;">
            <input data-role="none" type="checkbox" name="n_ferienstart" <?= !empty($fe_nanz['ferienstart']) ? 'checked' : '' ?>> <?php echo fer_t('TEXT.MELDEN_AM_VORABEND_DES_FERIENBEGIN'); ?>
        </label><br>
        <label style="display:inline-flex;align-items:center;gap:6px;font-weight:600;">
            <input data-role="none" type="checkbox" name="n_bridge" <?= !empty($fe_nanz['bridge_month']) ? 'checked' : '' ?>> <?php echo fer_t('TEXT.IM_JANUAR_DIE_BRCKENTAGE_DES_JAHRE'); ?>
        </label>
    </div>
</div>

<h2><?php echo fer_t('TEXT.SPRACHAUSGABE'); ?></h2>
<?php /* Nr. 36 b, Stufe 2: der Formularblock der gemeinsamen Sprachausgabe
   (ansage_formular_html(), Klassen sm-feld/sm-hilfe/sm-hinweis aus der Vorlage).
   X-2 ueber die Hooks: nach einer Beanstandung stehen die eingetippten Werte wieder
   da, das Feld ist markiert. Die Sprechtoken reisen nie in die Seite (Kennwortfeld,
   der Platzhalter nennt nur die Laenge). */
echo ansage_formular_html($fe_tts, array(
    'w' => function ($n, $g) {
        global $fe_x2;
        return (is_array($fe_x2) && $fe_x2['form'] === 'save' && array_key_exists($n, $fe_x2['werte']))
            ? $fe_x2['werte'][$n] : $g;
    },
    'm' => function ($n) { return fe_x2m(fer_ziele_x2_name($n)); },     // 1.2.29: name[N] der Tabelle -> name.N
    'c' => function ($n, $g) {
        global $fe_x2;
        return (is_array($fe_x2) && $fe_x2['form'] === 'save' && isset($fe_x2['werte'][$n]))
            ? $fe_x2['werte'][$n] === '1' : (bool) $g;
    },
    'modi' => fer_ansage_modi(),
    /* Welle Mehrfach-Ziele (Sprachmodul 1.2.1): Tabelle der weiteren Ausgabeziele; nach einer Beanstandung traegt sie das Eingetippte. */
    'ziele' => fer_mit_zielen(),
    'ziele_post' => (is_array($fe_x2) && $fe_x2['form'] === 'save') ? fer_ziele_x2_post($fe_x2['werte']) : null), fer_ansage_k());
echo ansage_regeln_html(fer_ansage_regeln(), array(), array(), array(
    'w' => function ($n, $g) {
        global $fe_x2;
        return (is_array($fe_x2) && $fe_x2['form'] === 'save' && array_key_exists($n, $fe_x2['werte']))
            ? $fe_x2['werte'][$n] : $g;
    },
    'm' => function ($n) { return fe_x2m(fer_ziele_x2_name($n)); },
    'c' => function ($n, $g) {
        global $fe_x2;
        return (is_array($fe_x2) && $fe_x2['form'] === 'save' && isset($fe_x2['werte'][$n]))
            ? $fe_x2['werte'][$n] === '1' : (bool) $g;
    },
    'token_vor_ort' => true), fer_ansage_k()); ?>
<?= fer_meld_form_html(fer_config()) ?>
<div class="sm-hilfe"><?= fe_e(fer_t('TTS.H_TESTANSAGE')) ?></div>

<button data-role="none" class="sm-btn sm-b-aktion" type="submit"><?php echo fer_t('TEXT.SPEICHERN'); ?></button>
</form>
<form action="index.php" method="post" style="margin-top:8px;">
  <?php echo fer_fmt(); ?>
    <input data-role="none" type="hidden" name="fetchnow" value="1">
    <input data-role="none" type="hidden" name="activetab" value="tab-settings">
    <?php /* Gruppe 19 (1.2.28, N4): fragt die Quelle und ERSETZT termine.json - Reihe "Loest etwas aus" (orange). */ ?>
    <button data-role="none" class="sm-btn sm-b-aktion" type="submit" style="margin-top:0;"><?php echo fer_t('TEXT.JETZT_ABRUFEN'); ?></button>
</form>
</div>

<!-- ================= Reiter: Schaubild ================= -->
<div class="sm-pane<?= fe_aktiv('tab-schaubild') ?>" id="tab-schaubild">
<h2><?php echo fer_t('SCHAUBILD.REITER'); ?></h2>
<?= schaubild_reiter_html($fe_sb, fe_schaubild_felder()) ?>
<p class="sm-small"><?php echo fer_t('BILD.LISTEN'); ?> <a href="index.php?form=vacation"><?php echo fer_t('REITER.FERIEN'); ?></a> &middot; <a href="index.php?form=holiday"><?php echo fer_t('REITER.FEIERTAGE'); ?></a> &middot; <a href="index.php?form=bridge"><?php echo fer_t('REITER.BRUECKENTAGE'); ?></a> &middot; <a href="index.php?form=settings"><?php echo fer_t('BILD.EINTRAGEN'); ?></a></p>
</div>

<!-- ================= Einbindung in Loxone ================= -->
<!-- ================= Reiter: MQTT (eigener Reiter seit 1.1.5, Hausstandard) ================= -->
<div class="sm-pane<?= fe_aktiv('tab-mqtt') ?>" id="tab-mqtt">
<div class="sm-legende">
<span><i class="sm-punkt sm-b-aktion"></i> <?php echo fer_t('LEGENDE.AKTION'); ?></span>
</div>
<form action="index.php" method="post">
  <?php echo fer_fmt(); ?>
<input data-role="none" type="hidden" name="mqtt_save" value="1">
<input data-role="none" type="hidden" name="activetab" value="tab-mqtt">
<h2><?php echo fer_t('TEXT.MQTT_OPTIONAL'); ?></h2>
<?php if (function_exists('fer_mqtt_gateway_autostart') && fer_mqtt_gateway_autostart() === false) { ?><div class="sm-alert sm-warn"><b>MQTT:</b> <?php echo fer_t('TEXT.W_AUTOSTART'); ?></div><?php } ?>
<label style="display:inline-flex;align-items:center;gap:6px;">
    <input data-role="none" type="checkbox" name="mqtt_enabled" <?= !empty($fe_anz['mqtt_enabled']) ? 'checked' : '' ?>> <?php echo fer_t('TEXT.ZUSTAND_PER_MQTT_VERFFENTLICHEN'); ?>
</label>
<div class="sm-row" style="margin-top:6px;">
    <div>
        <label><?php echo fer_t('TEXT.TOPIC_PRFIX'); ?></label>
        <input data-role="none" type="text" name="mqtt_topic"<?= fe_x2m('mqtt_topic') ?> value="<?= fe_e($fe_anz['mqtt_topic']) ?>" placeholder="ferien">
        <div class="sm-small"><?php echo fer_t('TEXT.NUTZT_DAS'); ?> <b><?php echo fer_t('TEXT.LOXBERRY_MQTT_GATEWAY'); ?></b>.</div>
    </div>
</div>
<?php /* Gruppe 1 (1.2.27, Befehlsbruecke; Entwurf gemeinsam 2.11): ab Werk aus, mit dem Satz zum offenen UDP-Eingang. */ ?>
<label style="display:inline-flex;align-items:center;gap:6px;margin-top:12px;">
    <input data-role="none" type="checkbox" name="befehle_mqtt_ein" <?= !empty($fe_anz['befehle_mqtt_ein']) ? 'checked' : '' ?>> <?php echo fe_e(fer_t('T12.MQ_BEFEHLE_HAKEN')); ?>
</label>
<div class="sm-small"><?php echo fe_e(fer_t('T12.MQ_BEFEHLE_H')); ?></div>
<?php /* Gruppe 19 (1.2.28, V1, Entscheidung 3): Anbieter haus/kalender/* - ab Werk aus, nur mit MQTT. */ ?>
<label style="display:inline-flex;align-items:center;gap:6px;margin-top:12px;">
    <input data-role="none" type="checkbox" name="haus_kalender_ein" <?= !empty($fe_anz['haus_kalender_ein']) ? 'checked' : '' ?>> <?php echo fe_e(fer_t('MQTT.HAUS_HAKEN')); ?>
</label>
<div class="sm-small"><?php echo fe_e(fer_t('MQTT.HAUS_WIRKT')); ?></div>
<div class="sm-hilfe"><?php echo fe_e(fer_t('MQTT.HAUS_HINWEIS')); ?></div>
<?php /* 1.2.49 (Hausherr 22.11.2026): Vorgabe fuer das Ende der Nachtruhe der Ansagen an Nicht-Schultagen, ab Werk leer. */ ?>
<div class="sm-row" style="margin-top:12px;">
    <div>
        <label for="haus_nachtruhe_frei_bis"><?php echo fe_e(fer_t('MQTT.HAUS_NACHT_L')); ?></label>
        <input data-role="none" type="time" id="haus_nachtruhe_frei_bis" name="haus_nachtruhe_frei_bis"<?= fe_x2m('haus_nachtruhe_frei_bis') ?> value="<?= fe_e(isset($fe_anz['haus_nachtruhe_frei_bis']) ? (string) $fe_anz['haus_nachtruhe_frei_bis'] : '') ?>">
        <div class="sm-hilfe"><?php echo fe_e(fer_t('MQTT.HAUS_NACHT_H')); ?></div>
    </div>
</div>

<button data-role="none" class="sm-btn sm-b-aktion" type="submit"><?php echo fer_t('TEXT.SPEICHERN'); ?></button>
</form>

<?php
/* Das Abo und die vollstaendige Themenliste.
 *
 * ZWEI FEHLER AUS 1.1.7 STECKEN IN DIESEM ABSCHNITT.
 *
 * Erstens fehlte das Abo ganz. Ohne den Eintrag im MQTT-Gateway kommt am
 * Miniserver nichts an, und das ist die haeufigste Fehlerursache ueberhaupt.
 *
 * Zweitens stand hier eine Aufzaehlung von neun Themen als SPRACHSCHLUESSEL -
 * und die englische Sprachdatei uebersetzte sie: /no_school, /schoolday,
 * /public_holiday. Veroeffentlicht wurden aber immer die deutschen Namen.
 * Wer die Oberflaeche auf Englisch stellte, abonnierte ferien/no_school und
 * bekam nie eine Nachricht, waehrend das Gateway ferien/schulfrei verteilte.
 * Acht der neun genannten Themen waren falsch; nur /name stimmte zufaellig.
 *
 * Deshalb kommt die Liste jetzt aus fer_felder() - derselben Quelle, aus der
 * der Sender seine Themen nimmt. Ein Thema, das hier steht, wird auch
 * gesendet; ein gesendetes fehlt hier nicht. Uebersetzt wird die SPALTE,
 * nicht der Themenname. */
$fe_praefix = trim((string) $fe_cfg['mqtt_topic']) !== '' ? trim((string) $fe_cfg['mqtt_topic']) : 'ferien';
?>
<div class="sm-step"><b><?php echo fer_t('T12.MQ_ABO'); ?></b><br>
<?php echo fer_t('T12.MQ_ABO_H'); ?>
<table class="sm-tbl">
<tr><th><?php echo fer_t('TEXT.EIGENSCHAFT'); ?></th><th><?php echo fer_t('TEXT.WERT'); ?></th></tr>
<tr><td><?php echo fer_t('T12.MQ_EINTRAG'); ?></td><td><span class="sm-mono"><?= fe_e($fe_praefix) ?>/#</span></td></tr>
</table>
<b><?php echo fer_abo_text(); ?></b>
</div>

<h2><?php echo fer_t('T12.MQ_THEMEN'); ?></h2>
<?php /* 1.2.26: gezaehlt werden nur Felder mit Thema - das Lebenszeichen ZAEHLER steht nur in der Loxone-Zeile. */
$fe_mit_thema = array_filter(fer_felder(), function ($f) { return $f[5] !== ''; }); ?>
<?php /* Gruppe 19 (1.2.28, E6): ok steht seit 1.2.28 auch im Lebenszeichen - in der Tabelle nur einmal (bei den Feldern). */
$fe_lz = fer_mqtt_lebenszeichen($fe_st);
unset($fe_lz['ok']); ?>
<div class="sm-small" style="margin-bottom:6px;"><?= sprintf(fe_e(fer_t('T12.MQ_THEMEN_H')),
    count($fe_mit_thema) + count(fer_mqtt_texte($fe_st)) + count($fe_lz)) ?>
<?php echo fer_t('MELD.MQ_RETAIN_H'); ?></div>
<?php /* M4 (1.2.16): Spalte "zurueckbehalten" (Entscheidung 3). Alle Themen
   dieser Linie sind Tageswerte oder Dienstaussagen und gehen mit "publish"
   hinaus (Entscheidung 3/8) - die Spalte steht trotzdem da, damit man es
   nachlesen kann und ein spaeteres retained Thema hier auffaellt. */ ?>
<table class="sm-tbl" style="width:100%;">
<tr><th><?php echo fer_t('T12.MQ_THEMA'); ?></th><th><?php echo fer_t('T12.MQ_FELD'); ?></th><th><?php echo fer_t('TEXT.BEDEUTUNG'); ?></th><th><?php echo fer_t('MELD.MQ_RETAIN'); ?></th></tr>
<?php foreach ($fe_mit_thema as $fe_fn => $fe_fd) { ?>
<tr><td><span class="sm-mono"><?= fe_e($fe_praefix . '/' . $fe_fd[5]) ?></span></td>
<td><span class="sm-mono"><?= fe_e($fe_fn) ?></span></td><td><?= fe_e($fe_fd[4]) ?></td><td><?php echo fer_t('MELD.NEIN'); ?></td></tr>
<?php } ?>
<?php foreach (fer_mqtt_texte($fe_st) as $fe_tt => $fe_tw) { ?>
<tr><td><span class="sm-mono"><?= fe_e($fe_praefix . '/' . $fe_tt) ?></span></td>
<td><span class="sm-small"><?php echo fer_t('T12.MQ_NUR_MQTT'); ?></span></td>
<td><?php echo fer_t('T12.MQ_TEXTWERT'); ?> <span class="sm-mono"><?= fe_e($fe_tw) ?></span></td><td><?php echo fer_t('MELD.NEIN'); ?></td></tr>
<?php } ?>
<?php foreach ($fe_lz as $fe_tt => $fe_tw) { ?>
<tr><td><span class="sm-mono"><?= fe_e($fe_praefix . '/' . $fe_tt) ?></span></td>
<td><span class="sm-small"><?php echo fer_t('T12.MQ_NUR_MQTT'); ?></span></td>
<td><?php echo fer_t($fe_tt === 'datum' ? 'MELD.MQ_DATUM' : ($fe_tt === 'status/zaehler' ? 'MELD.MQ_ZAEHLER' : 'MELD.MQ_TS')); ?></td><td><?php echo fer_t('MELD.NEIN'); ?></td></tr>
<?php } ?>
</table>
</div>

<div class="sm-pane<?= fe_aktiv('tab-loxone') ?>" id="tab-loxone">
<h2><?php echo fer_t('TEXT.EINBINDUNG_IN_LOXONE_SCHRITT_FR_SC'); ?></h2>
<?php /* Gruppe 19 (1.2.28, N5, Regeln/04): EINE gesammelte Legende oben im Reiter - bis 1.2.27 standen zwei mitten im
   Reiter und keine ueber der ersten Knopfreihe (Befehlsvorlage). */ ?>
<div class="sm-legende">
<span><i class="sm-punkt sm-b-technik"></i> <?php echo fer_t('LEGENDE.TECHNIK'); ?></span>
<span><i class="sm-punkt sm-b-aktion"></i> <?php echo fer_t('LEGENDE.AKTION'); ?></span>
</div>
<p><?php echo fer_t('TEXT.DER_MINISERVER_BEKOMMT_FERTIG_AUSG'); ?> <b><?php echo fer_t('TEXT.IST_HEUTE_SCHULFREI_IST_MORGEN_SCH'); ?></b>
<?php echo fer_t('TEXT.DAMIT_LASSEN_SICH_WECKER_MORGEN_BR'); ?></p>
<?php
/* Gruppe 1 / MQTT (1.2.27; Entwurf ff 2.5, E4-E7, E11; Hausherr 18.10.2026: Musterprojekt, Vorlagen und Haus nur noch
   MQTT, der HTTP-Weg bleibt fuer bestehende Anlagen). Der MQTT-Weg ist der Hauptweg (Schritt 1-9); die bisherigen
   Schritte 1-2 stehen unter "Bisherige Anlagen (HTTP)". Alle Namen kommen aus derselben Rechnung wie der Sender
   (fer_mqtt_praefix(), fer_mqtt_gateway_name()); die Hakenliste fuer Gateway V2 aus fer_mqtt_hakenliste() - die Themen
   der MQTT-Vorlage und die Texte der Musterseiten, verdrahtet = steht in der Baustein-Liste. */
$fe_eb_pf = fer_mqtt_praefix($fe_cfg);
$fe_eb_gw = fer_gateway_fassung();
list(, $fe_eb_abo_da) = fer_abo_datei($fe_eb_pf);
$fe_eb_haken = fer_mqtt_hakenliste($fe_cfg);
$fe_eb_seite = 0;
foreach ($fe_eb_haken as $fe_h) {
    if ($fe_h[2]) { $fe_eb_seite++; }
}
list($fe_eb_bl, $fe_eb_bl_fehl) = fer_bruecke_liste(); ?>
<h3 class="sm-h3"><?php echo fe_e(fer_t('T12.EB_MQTT_TITEL')); ?></h3>
<div class="sm-hilfe"><?php echo fe_e(fer_t('T12.EB_MQTT_TEXT')); ?></div>

<div class="sm-step"><b><?php echo fe_e(fer_t('T12.EB_S1_TITEL')); ?></b><br>
<?php echo fe_e(fer_t('T12.EB_S1_TEXT')); ?>
<?php if (!empty($fe_cfg['mqtt_enabled'])) { ?>
<div class="sm-small" id="eb-mqtt-ein"><?php echo fe_e(fer_t('T12.EB_S1_EIN')); ?></div>
<?php } else { ?>
<div class="sm-alert sm-err" id="eb-mqtt-aus"><b><?php echo fe_e(fer_t('T12.EB_S1_AUS')); ?></b></div>
<?php } ?>
</div>

<div class="sm-step" id="eb-gateway"><b><?php echo fe_e(fer_t('T12.EB_S2_TITEL')); ?></b>
<?php if ($fe_eb_gw > 0) { ?> <span class="sm-small sm-mono"><?php echo sprintf(fer_t('T12.ABO_GEMESSEN'), (int) $fe_eb_gw); ?></span><?php } ?><br>
<?php if ($fe_eb_gw <= 0) { ?><div class="sm-small"><?php echo fe_e(fer_t('T12.EB_S2_UNBEKANNT')); ?></div><?php } ?>
<?php if ($fe_eb_gw <= 1) { ?>
<div id="eb-v1"><?php echo fe_e(sprintf(fer_t($fe_eb_abo_da ? 'T12.EB_S2_V1' : 'T12.EB_S2_V1_FEHLT'), $fe_eb_pf . '/#')); ?></div>
<?php } ?>
<?php if ($fe_eb_gw <= 0 || $fe_eb_gw >= 2) { ?>
<div id="eb-v2" style="margin-top:6px;"><?php echo fe_e(sprintf(fer_t('T12.EB_S2_V2'), $fe_eb_pf)); ?></div>
<div class="sm-breit"><table class="sm-tbl" id="eb-hakenliste">
<tr><th>#</th><th><?php echo fe_e(fer_t('T12.EB_HAKEN_SP_THEMA')); ?></th><th><?php echo fe_e(fer_t('T12.EB_HAKEN_SP_NAME')); ?></th><th><?php echo fe_e(fer_t('T12.EB_HAKEN_SP_SEITE')); ?></th><th><?php echo fe_e(fer_t('T12.EB_HAKEN_SP_NC')); ?></th></tr>
<?php foreach ($fe_eb_haken as $fe_hi => $fe_h) { ?>
<tr><td><?php echo (int) $fe_hi + 1; ?></td><td><span class="sm-mono"><?php echo fe_e($fe_h[0]); ?></span></td><td><span class="sm-mono"><?php echo fe_e($fe_h[1]); ?></span></td><td><?php echo $fe_h[2] ? fe_e(fer_t('T12.EB_HAKEN_JA')) : '&ndash;'; ?></td><td><?php echo (isset($fe_h[4]) && $fe_h[4] === 'N') ? fe_e(fer_t('T12.EB_HAKEN_JA_NC')) : '&ndash;'; ?></td></tr>
<?php } ?>
</table></div>
<div class="sm-small"><?php echo fe_e(sprintf(fer_t('T12.EB_HAKEN_ZAHL'), count($fe_eb_haken), $fe_eb_seite)); ?> <?php echo fe_e(fer_t('T12.EB_HAKEN_RESET')); ?></div>
<div class="sm-small" id="eb-noncached"><?php echo fe_e(sprintf(fer_t('T12.EB_HAKEN_NC'), fer_mqtt_gateway_name($fe_eb_pf, 'ok'))); ?></div>
<div class="sm-small" id="eb-reconnect" style="margin-top:4px;"><?php echo fe_e(sprintf(fer_t('T12.EB_RECONNECT'), fer_mqtt_gateway_name($fe_eb_pf, 'ok'))); ?></div>
<?php } ?>
</div>

<?php /* Gruppe 1 (1.2.27; Entscheidung des Hausherrn 19.10.2026): keine Importvorlage fuer die Werte, sondern die
   Namenstabelle - je Zahl ein Virtueller Eingang, je Text ein Virtueller Texteingang, Name exakt (Kopierknopf).
   Der Kopierknopf braucht kein navigator.clipboard (LoxBerry laeuft ueber http, dort fehlt es): er markiert den Namen
   in einem Hilfsfeld und kopiert mit execCommand; geht beides nicht, bleibt der Name markiert. */
$fe_eb_nt = fer_mqtt_namenstabelle($fe_cfg); ?>
<div class="sm-step" id="eb-eingaenge"><b><?php echo fe_e(fer_t('T12.EB_S3_TITEL')); ?></b><br>
<?php echo fe_e(fer_t('T12.EB_S3_TEXT')); ?>
<ul class="sm-schritte">
<li><?php echo fe_e(fer_t('T12.EB_S3_RECHTE')); ?></li>
<li><?php echo fe_e(fer_t('T12.EB_S3_MUSTER')); ?></li>
</ul>
<div class="sm-breit"><table class="sm-tbl" id="eb-namen">
<tr><th><?php echo fe_e(fer_t('T12.EB_NT_NAME')); ?></th><th><?php echo fe_e(fer_t('T12.EB_NT_BEDEUTUNG')); ?></th><th><?php echo fe_e(fer_t('T12.EB_NT_BEREICH')); ?></th><th><?php echo fe_e(fer_t('T12.EB_NT_ART')); ?></th></tr>
<?php foreach ($fe_eb_nt as $fe_ne) { ?>
<tr><td style="white-space:nowrap;"><span class="sm-mono"><?php echo fe_e($fe_ne[0]); ?></span> <button data-role="none" type="button" class="sm-kopier" data-name="<?php echo fe_e($fe_ne[0]); ?>" title="<?php echo fe_e(fer_t('T12.EB_NT_KOPIEREN')); ?>"><?php echo fe_e(fer_t('T12.EB_NT_KOPIEREN')); ?></button></td>
<td><?php echo fe_e($fe_ne[1]); ?><?php if ($fe_ne[4]) { ?> <span class="sm-small">(<?php echo fe_e(fer_t('T12.EB_NT_SEITE')); ?>)</span><?php } ?></td>
<td class="sm-small"><?php echo fe_e($fe_ne[2]); ?></td>
<td><?php echo fe_e(fer_t($fe_ne[3] === 'text' ? 'T12.EB_NT_TEXT' : 'T12.EB_NT_ZAHL')); ?></td></tr>
<?php } ?>
</table></div>
<script>
(function () {
  var knoepfe = document.querySelectorAll('#eb-namen button.sm-kopier');
  for (var i = 0; i < knoepfe.length; i++) {
    knoepfe[i].addEventListener('click', function () {
      var f = document.createElement('textarea');
      f.value = this.getAttribute('data-name');
      f.setAttribute('readonly', '');
      f.style.position = 'absolute'; f.style.left = '-9999px';
      document.body.appendChild(f);
      f.select();
      var ok = false;
      try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
      document.body.removeChild(f);
      this.textContent = ok ? '\u2713' : this.getAttribute('data-name');
    });
  }
})();
</script>
</div>

<div class="sm-step"><b><?php echo fe_e(fer_t('T12.EB_S5_TITEL')); ?></b><br>
<?php echo fe_e(sprintf(fer_t('T12.EB_S5_TEXT'), fer_mqtt_gateway_name($fe_eb_pf, 'status/zaehler'))); ?>
</div>

<div class="sm-step" id="eb-befehle"><b><?php echo fe_e(fer_t('BEFEHL.TITEL')); ?></b><br>
<?php if ($fe_eb_bl === null) { ?>
<div class="sm-alert sm-err"><?php echo fe_e(sprintf(fer_t('BEFEHL.NICHT_LADBAR'), $fe_eb_bl_fehl)); ?></div>
<?php } else {
    $fe_eb_bp = function_exists('bb_pfade') ? bb_pfade() : array();
    $fe_eb_port = $fe_eb_bp ? bb_broker($fe_eb_bp)['udpin'] : 11884; ?>
<?php echo fe_e(sprintf(fer_t('BEFEHL.TEXT'), (int) $fe_eb_port)); ?>
<div class="<?= !empty($fe_cfg['befehle_mqtt_ein']) ? 'sm-small' : 'sm-alert sm-warn' ?>" id="eb-befehle-haken"><?php echo fe_e(fer_t(!empty($fe_cfg['befehle_mqtt_ein']) ? 'BEFEHL.HAKEN_AN' : 'BEFEHL.HAKEN_AUS')); ?></div>
<div class="sm-breit"><table class="sm-tbl" id="eb-befehlsliste">
<tr><th><?php echo fe_e(fer_t('BEFEHL.SP_TITEL')); ?></th><th><?php echo fe_e(fer_t('BEFEHL.SP_THEMA')); ?></th><th><?php echo fe_e(fer_t('BEFEHL.SP_BEFEHL')); ?></th><th><?php echo fe_e(fer_t('BEFEHL.SP_SPERRE')); ?></th><th><?php echo fe_e(fer_t('BEFEHL.SP_QUITTUNG')); ?></th></tr>
<?php foreach ($fe_eb_bl['befehle'] as $fe_bb) { ?>
<tr><td><?php echo fe_e($fe_bb['titel']); ?><div class="sm-small"><?php echo fe_e(fer_t($fe_bb['kachel'])); ?></div></td>
<td><span class="sm-mono"><?php echo fe_e($fe_bb['thema']); ?></span></td>
<td><span class="sm-mono"><?php echo fe_e(isset($fe_bb['loxone']['ein']) ? $fe_bb['loxone']['ein'] : ''); ?></span></td>
<td class="sm-small"><?php echo fe_e(sprintf(fer_t('BEFEHL.SPERRE'), (int) $fe_bb['sperre_s'])); ?></td>
<td><?php echo fe_e(fer_t($fe_bb['quittung'] === 'uebergeben' ? 'BEFEHL.QUITTUNG_UEBERGEBEN' : 'BEFEHL.QUITTUNG_AUSGEFUEHRT')); ?></td></tr>
<?php } ?>
</table></div>
<div class="sm-small"><?php echo fe_e(sprintf(fer_t('BEFEHL.QUITTUNG_H'), $fe_eb_bl['lebenszeichen'])); ?></div>
<form action="index.php" method="post" style="margin:8px 0 6px;">
  <?php echo fer_fmt(); ?>
  <input data-role="none" type="hidden" name="activetab" value="tab-loxone">
  <input data-role="none" type="hidden" name="vorlage_befehle" value="1">
  <button data-role="none" class="sm-btn sm-b-technik" type="submit"><?php echo fe_e(fer_t('BEFEHL.K_VORLAGE')); ?></button>
</form>
<div class="sm-hilfe"><?php echo fe_e(fer_t('BEFEHL.VORLAGE_H')); ?></div>
<?php } ?>
</div>

<div class="sm-step"><b><?php echo fer_t('TEXT.SCHRITT_3_KACHELN_FR_DIE_APP'); ?></b><br>
<?php /* 1.2.26 (Entwurf Welle 18 ff, Entscheidung 14): die Kacheln sind die Status der drei Seiten. */ ?>
<?php echo fe_e(fer_t('BAUSTEIN.KACHELN')); ?>
</div>

<div class="sm-step"><b><?php echo fer_t('TEXT.SCHRITT_4_KOMPLETTE_BAUSTEIN_LISTE'); ?></b><br>
<?php /* Welle Bild 18 (1.2.26; Hausherr 11.10.2026: Vollausstattung, laientauglich; Entwurf Welle 18 ff,
   Entscheidungen 1, 4, 14, 16): drei Seiten aus dem LoxBerry-Plugins Musterprojekt (fer_bausteinliste()). Je Seite:
   Ueberschrift, Kasten "So uebernehmen Sie diese Seite", Tabelle, Hinweise, Bild, Link - alle immer sichtbar. Jede
   Zelle und jeder Satz ist reiner Text und wird maskiert; nur MUSTERPROJEKT traegt den Link. Bis 1.2.25 stand hier
   eine Tabelle mit 80 Zeilen samt zwoelf Schwellwertschaltern an 0/1-Feldern ($fe_bs). Seit 1.2.27 (Gruppe 1) tragen
   die Tabellen die Namen des MQTT-Gateways. */
$fe_bl = fer_bausteinliste();
$fe_bl_thema = trim((string) $fe_cfg['mqtt_topic']) !== '' ? trim((string) $fe_cfg['mqtt_topic']) : 'ferien'; ?>
<div class="sm-hilfe"><?php echo fe_e(sprintf(fer_t('BAUSTEIN.VORTEXT'), $fe_bl_thema)); ?></div>
</div>
<?php foreach ($fe_bl as $fe_bs) { ?>
<h4 class="sm-h4"><?php echo fe_e($fe_bs['kopf']); ?></h4>
<div class="sm-hinweis"><b><?php echo fe_e(fer_t('BAUSTEIN.SCHRITTE_TITEL')); ?></b>
<ol class="sm-schritte">
<?php foreach ($fe_bs['schritte'] as $fe_bx) { ?>
<li><?php echo fe_e($fe_bx); ?></li>
<?php } ?>
</ol></div>
<div class="sm-breit"><table class="sm-tbl">
<tr><th>#</th><th><?php echo fer_t('BAUSTEIN.T_TYP'); ?></th><th><?php echo fer_t('BAUSTEIN.T_NAME'); ?></th>
    <th><?php echo fer_t('BAUSTEIN.T_PARAM'); ?></th><th><?php echo fer_t('BAUSTEIN.T_VERB'); ?></th></tr>
<?php foreach ($fe_bs['zeilen'] as $fe_bz) { ?>
<tr><td><?php echo (int) $fe_bz[0]; ?></td><td><?php echo fe_e($fe_bz[1]); ?></td><td><?php echo fe_e($fe_bz[2]); ?></td>
    <td><?php echo fe_e($fe_bz[3]); ?></td><td><?php echo fe_e($fe_bz[4]); ?></td></tr>
<?php } ?>
</table></div>
<div class="sm-warnung"><b><?php echo fe_e(fer_t('BAUSTEIN.HINWEISE_TITEL')); ?></b>
<ul class="sm-schritte">
<?php foreach ($fe_bs['hinweise'] as $fe_bx) { ?>
<li><?php echo fe_e($fe_bx); ?></li>
<?php } ?>
</ul></div>
<figure class="sm-bild">
<img src="<?php echo fe_e($fe_bs['bild']); ?>" alt="<?php echo fe_e(fer_t('BAUSTEIN.BILD_ALT')); ?>" loading="lazy">
<figcaption><?php echo fe_e(sprintf(fer_t('BAUSTEIN.BILD_UNTERSCHRIFT'), $fe_bs['seite'])); ?></figcaption>
</figure>
<div class="sm-hilfe"><?php echo fer_t('BAUSTEIN.MUSTERPROJEKT'); ?></div>
<?php } ?>
<div class="sm-step"><b><?php echo fer_t('TEXT.PRAXIS_ERFAHRUNGEN_ZUM_BENACHRICHT'); ?></b> <?php echo fer_t('TEXT.ER_SENDET_NUR_BEI_EINER_01_FLANKE_'); ?>
</div>

<?php /* Gruppe 19 (1.2.28): die Adressen des HTTP-Wegs nur mit dem Haken "HTTP-Weg fuer Loxone annehmen". */
$fe_ep_an = (int) $fe_cfg['endpunkt_ein'] === 1; ?>
<div class="sm-step"><b><?php echo fer_t('TEXT.SCHRITT_5_MQTT_ALTERNATIVE_JSON'); ?></b><br>
<?php if ($fe_ep_an) { ?>
<?php echo fer_t('TEXT.ALLE_WERTE_GIBT_ES_AUCH_BER_DAS_LO'); ?> <span class="sm-mono">http://<?= $fe_host ?>/plugins/<?= fe_e($fe_plugin) ?><?php echo fer_t('TEXT.FERIEN_PHP_JSON_1'); ?></span>
<?php } else { ?>
<span class="sm-small"><?php echo fe_e(fer_t('T12.EB_EP_ERST')); ?></span>
<?php } ?>
</div>

<h3 class="sm-h3" id="eb-http"><?php echo fe_e(fer_t('T12.EB_HTTP_TITEL')); ?></h3>
<div class="sm-hilfe"><?php echo fe_e(fer_t('T12.EB_HTTP_TEXT')); ?></div>
<?php /* Gruppe 19 (1.2.28, Entscheidung 2, Entwurf 3.2): der Haken mit eigenem kleinem Formular (Speichern orange). */ ?>
<form action="index.php" method="post" id="eb-endpunkt" style="margin:8px 0 10px;">
  <?php echo fer_fmt(); ?>
  <input data-role="none" type="hidden" name="endpunkt_save" value="1">
  <input data-role="none" type="hidden" name="activetab" value="tab-loxone">
  <label style="display:inline-flex;align-items:center;gap:6px;">
    <input data-role="none" type="checkbox" name="endpunkt_ein" value="1" <?= $fe_ep_an ? 'checked' : '' ?>> <?php echo fe_e(fer_t('T12.EB_EP_HAKEN')); ?>
  </label>
  <div class="sm-small"><?php echo fe_e(fer_t('T12.EB_EP_HINWEIS')); ?></div>
  <button data-role="none" class="sm-btn sm-b-aktion" type="submit"><?php echo fer_t('TEXT.SPEICHERN'); ?></button>
</form>
<?php if (!$fe_ep_an) { ?>
<div class="sm-alert sm-info" id="eb-ep-aus"><?php echo fe_e(fer_t('T12.EB_EP_ERST')); ?></div>
<?php } else { ?>

<div class="sm-step"><b><?php echo fer_t('TEXT.SCHRITT_1_VIRTUELLER_HTTP_EINGANG_'); ?></b> <?php echo fer_t('TEXT.ABFRAGE_ALLE_300_S'); ?>
<table class="sm-tbl">
<tr><th><?php echo fer_t('TEXT.EIGENSCHAFT'); ?></th><th><?php echo fer_t('TEXT.WERT'); ?></th></tr>
<tr><td>URL</td><td><span class="sm-mono">http://<?= $fe_host ?><?php echo fer_t('TEXT.PLUGINS'); ?><?= fe_e($fe_plugin) ?><?php echo fer_t('TEXT.FERIEN_PHP'); ?></span></td></tr>
<tr><td><?php echo fer_t('TEXT.ABFRAGEZYKLUS'); ?></td><td><?php echo fer_t('TEXT.300_SEKUNDEN'); ?></td></tr>
</table>
</div>

<div class="sm-step"><b><?php echo fer_t('TEXT.SCHRITT_2_BEFEHLSERKENNUNGEN'); ?></b> (<span class="sm-mono">\i...\i</span> <?php echo fer_t('TEXT.SUCHTEXT'); ?> <span class="sm-mono">\v</span> <?php echo fer_t('TEXT.ZAHL_DAHINTER'); ?>
<?php
/* Die Tabelle entsteht aus fer_felder() - derselben Quelle wie die
   Textzeile, die MQTT-Themen und die Importdatei.

   Bis 1.1.7 stand sie von Hand da, mit einem Sprachschluessel je Zeile. Das
   hat zwei Nachteile, und beide sind in diesem Plugin eingetreten: die
   Anleitung veraltet still, sobald ein Feld dazukommt, und die englische
   Sprachdatei kann etwas anderes behaupten als der Code tut - genau so sind
   im Reiter MQTT acht falsche Themennamen entstanden.

   Uebersetzt werden jetzt die SPALTENUEBERSCHRIFTEN. Die Befehlserkennung
   ist Technik und in jeder Sprache dieselbe. */
?>
<table class="sm-tbl" style="width:100%;">
<tr><th><?php echo fer_t('TEXT.BEFEHLSERKENNUNG'); ?></th><th><?php echo fer_t('T12.LX_EINHEIT'); ?></th><th><?php echo fer_t('TEXT.BEDEUTUNG'); ?></th></tr>
<?php foreach (fer_felder() as $fe_fn => $fe_fd) { ?>
<tr><td><span class="sm-mono"><?= fe_e(fer_check($fe_fn)) ?></span></td>
<td class="sm-small"><?= $fe_fd[3] !== '' ? fe_e($fe_fd[3]) : ($fe_fd[0] ? '' : '0/1') ?></td>
<td><?= fe_e($fe_fd[4]) ?><?= ($fe_fd[1] < 0) ? ' <span class="sm-small">' . fe_e(fer_t('T12.LX_MINUS1')) . '</span>' : '' ?></td></tr>
<?php } ?>
</table>
<div class="sm-small" style="margin-top:6px;"><?= sprintf(fe_e(fer_t('T12.LX_ANZAHL')), count(fer_felder())) ?></div>
</div>

<h2><?php echo fer_t('TEXT.H_VORLAGE'); ?></h2>
<div class="sm-hinweis"><?php echo fer_t('TEXT.H_VORLAGE_TEXT'); ?></div>
<form action="index.php" method="post" style="margin-bottom:14px;">
  <?php echo fer_fmt(); ?>
  <input data-role="none" type="hidden" name="activetab" value="tab-loxone">
  <input data-role="none" type="hidden" name="vorlage" value="1">
  <button data-role="none" class="sm-btn sm-b-technik" type="submit"><?php echo fer_t('TEXT.K_VORLAGE'); ?></button>
</form>
<?php /* 1.2.26 (Entwurf Welle 18 ff, Entscheidung 8): Ausgangsvorlage fuer Ansage und Test-Push. */ ?>
<form action="index.php" method="post" style="margin-bottom:6px;">
  <?php echo fer_fmt(); ?>
  <input data-role="none" type="hidden" name="activetab" value="tab-loxone">
  <input data-role="none" type="hidden" name="vorlage_vo" value="1">
  <button data-role="none" class="sm-btn sm-b-technik" type="submit"><?php echo fer_t('TEXT.K_VORLAGE_VO'); ?></button>
</form>
<div class="sm-hilfe" style="margin-bottom:14px;"><?php echo fe_e(fer_t('TEXT.H_VORLAGE_VO')); ?></div>

<div class="sm-step"><b><?php echo fer_t('TEXT.AKTIONSTOKEN'); ?></b><br>
<?php echo fer_t('TEXT.TOKEN_ERKLAERUNG'); ?>
<table class="sm-tbl">
<tr><th><?php echo fer_t('TEXT.EIGENSCHAFT'); ?></th><th><?php echo fer_t('TEXT.WERT'); ?></th></tr>
<tr><td><?php echo fer_t('TEXT.AKTUELLES_TOKEN'); ?></td><td><span class="sm-mono"><?= fe_e($fe_cfg['aktionstoken']) ?></span></td></tr>
<tr><td><span class="sm-mono">?say=1</span></td><td><span class="sm-mono">/plugins/<?= fe_e($fe_plugin) ?>/ferien.php?say=1&amp;token=<?= fe_e($fe_cfg['aktionstoken']) ?></span></td></tr>
<tr><td><span class="sm-mono">?ptest=1</span></td><td><span class="sm-mono">/plugins/<?= fe_e($fe_plugin) ?>/ferien.php?ptest=1&amp;token=<?= fe_e($fe_cfg['aktionstoken']) ?></span></td></tr>
<tr><td><span class="sm-mono">?selftest=1</span></td><td><span class="sm-mono">/plugins/<?= fe_e($fe_plugin) ?>/ferien.php?selftest=1&amp;token=<?= fe_e($fe_cfg['aktionstoken']) ?></span></td></tr>
</table>
<div class="sm-knopfreihe">
  <form method="post" action="index.php">
    <?php echo fer_fmt(); ?>
    <input data-role="none" type="hidden" name="activetab" value="tab-loxone">
    <?php /* Die Farbklassen greifen auf dem KNOPF, nicht auf der Reihe.
       Bis 1.1.7 stand sm-b-aktion am umgebenden div, und dieser eine Knopf
       war als einziger der Oberflaeche ein grauer Browserknopf ohne
       Mindestbreite - waehrend die Legende darueber eine Farbkennzeichnung
       versprach. */ ?>
    <button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="token_neu" value="1"><?php echo fer_t('TEXT.K_TOKEN_NEU'); ?></button>
  </form>
</div>
</div>
<?php } /* Ende: nur mit dem Haken "HTTP-Weg fuer Loxone annehmen" (Gruppe 19, 1.2.28) */ ?>
</div>

<!-- ================= Test ================= -->
<div class="sm-pane<?= fe_aktiv('tab-test') ?>" id="tab-test">
<h2><?php echo fer_t('REITER.TEST'); ?></h2>
<div class="sm-legende">
<span><i class="sm-punkt sm-b-lesen"></i> <?php echo fer_t('LEGENDE.LESEN'); ?></span>
<span><i class="sm-punkt sm-b-technik"></i> <?php echo fer_t('LEGENDE.TECHNIK'); ?></span>
<span><i class="sm-punkt sm-b-aktion"></i> <?php echo fer_t('LEGENDE.AKTION'); ?></span>
</div>

<?php
/* Die Selbstpruefung.
 *
 * Sie laeuft NUR, wenn dieser Reiter serverseitig der aktive ist - eine
 * Pruefung, die den eigenen Endpunkt aufruft, gehoert nicht in jeden
 * Seitenaufbau. Die Zeitschranke betraegt drei Sekunden, und die zweite
 * Frage an den Endpunkt wird nur gestellt, wenn die erste ueberhaupt eine
 * Antwort bekommen hat.
 *
 * Die Bilanz zaehlt einen Hinweis NICHT als bestanden. Ein "22 von 22" ist
 * ein bekannter Weg, jemanden zu beruhigen, waehrend nichts funktioniert.
 */
if ($fe_tab === 'tab-test' && function_exists('fer_selbsttest')) {
    $fe_basis = 'http://' . (isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'localhost')
              . '/plugins/' . $fe_plugin;
    $fe_pruef = fer_selbsttest($fe_basis, $fe_vor_heilung);
    list($fe_sb_ok, $fe_sb_satz) = schaubild_pruefzeile($fe_sb);
    $fe_pruef[] = array('frage' => fer_t('SCHAUBILD.PRUEFUNG'), 'ok' => $fe_sb_ok, 'hinweis' => $fe_sb_satz);
    $fe_bil = fer_selbsttest_bilanz($fe_pruef);
?>
<div class="sm-alert <?= $fe_bil['schlecht'] ? 'sm-warn' : 'sm-ok' ?>">
<b><?= sprintf(fe_e(fer_t('T12.ST_BILANZ')), (int) $fe_bil['gut'], (int) $fe_bil['gesamt']) ?></b>
<?php if ($fe_bil['offen']) { ?> <?= sprintf(fe_e(fer_t('T12.ST_OFFEN')), (int) $fe_bil['offen']) ?><?php } ?>
</div>
<table class="sm-tbl" style="width:100%;">
<tr><th style="width:34px;"></th><th><?php echo fer_t('T12.ST_FRAGE'); ?></th><th><?php echo fer_t('T12.ST_BEFUND'); ?></th></tr>
<?php foreach ($fe_pruef as $fe_z) { ?>
<tr><td style="text-align:center;font-weight:700;<?= $fe_z['ok'] === null ? 'color:#888;' : ($fe_z['ok'] ? 'color:#6dac20;' : 'color:#e0620d;') ?>"><?= $fe_z['ok'] === null ? '&ndash;' : ($fe_z['ok'] ? '&check;' : '&times;') ?></td>
<td><?= fe_e($fe_z['frage']) ?></td><td class="sm-small"><?= fe_e($fe_z['hinweis']) ?></td></tr>
<?php } ?>
</table>
<div class="sm-small" style="margin:6px 0 4px;"><?php echo fer_t('T12.ST_FUSSNOTE'); ?></div>
<?php } else { ?>
<div class="sm-alert sm-info"><?php echo fer_t('T12.ST_NICHT_GELAUFEN'); ?>&#32;
<a href="index.php?form=test"><?php echo fer_t('T12.ST_JETZT'); ?></a></div>
<?php } ?>

<?php /* Gruppe 1 (1.2.27, Befehlsbruecke; Entwurf gemeinsam 2.11): laeuft sie, was hat sie angenommen und abgelehnt,
   der letzte Befehl. Gemessen wie der Waechter (Dienst, zustand.json, Abo); dieselbe Lage steht als Zeile in der
   Selbstpruefung oben. */
$fe_bbl = function_exists('fer_bruecke_lage') ? fer_bruecke_lage() : array(null, ''); ?>
<h3 class="sm-h3" id="befehlsbruecke"><?php echo fe_e(fer_t('BEFEHL.T_H')); ?></h3>
<div class="sm-small" id="befehlsbruecke-lage"><?php echo fe_e($fe_bbl[1]); ?></div>

<?php /* Ferien-b1/Ferien-1 (Verbesserungsbau 01.10.2026): wer liest dieses
   Plugin, auf welchem Weg, wann zuletzt, mit welchem Ergebnis. Eine Auskunft,
   keine Pruefzeile: sie zaehlt nicht in die Bilanz oben, und "noch kein Abruf
   vermerkt" ist kein Kreuz - ein Leser kann seltener fragen, als die Liste
   alt ist (sie beginnt nach einem Neustart leer). */
if (function_exists('fer_leser_liste')) { $fe_lsr = fer_leser_liste(); ?>
<h3 class="sm-h3" id="leser"><?php echo fer_t('LESER.H'); ?></h3>
<div class="sm-small"><?= fe_e(sprintf(fer_t('LESER.ERKL'), $fe_lsr['ordner'])) ?></div>
<?php if (!$fe_lsr['ordner_ok']) { ?><div class="sm-alert sm-warn"><?= fe_e(sprintf(fer_t('LESER.KEIN_ORDNER'), $fe_lsr['ordner'])) ?></div><?php } ?>
<table class="sm-tbl" style="width:100%;" id="leser-tabelle">
<tr><th><?php echo fer_t('LESER.SP_LESER'); ?></th><th><?php echo fer_t('LESER.SP_INST'); ?></th><th><?php echo fer_t('LESER.SP_WEG'); ?></th><th><?php echo fer_t('LESER.SP_ZULETZT'); ?></th><th><?php echo fer_t('LESER.SP_ERGEBNIS'); ?></th><th><?php echo fer_t('LESER.SP_ANZAHL'); ?></th><th><?php echo fer_t('LESER.SP_ERKANNT'); ?></th></tr>
<?php foreach ($fe_lsr['zeilen'] as $fe_lz) { $fe_le = $fe_lz['eintrag']; ?>
<tr><td><?= fe_e($fe_lz['titel'] === 'unbekannt' ? fer_t('LESER.UNBEKANNT') : $fe_lz['titel']) ?></td>
<td><?= fe_e($fe_lz['installiert'] === '' ? '-' : ($fe_lz['installiert'] === null ? fer_t('LESER.UNKLAR') : fer_t($fe_lz['installiert'] ? 'LESER.JA' : 'LESER.NEIN'))) ?></td>
<?php if ($fe_le === null) { ?><td colspan="5" class="sm-small"><?php echo fer_t('LESER.NOCH_NIE'); ?></td>
<?php } else { ?><td><?= fe_e(fe_leser_weg($fe_le['weg'])) ?></td><td><?= fe_e(fe_leser_zeit($fe_le['zeit'])) ?></td>
<td><?= fe_e(fe_leser_ergebnis($fe_le['ergebnis'])) ?></td><td><?= (int) $fe_le['anzahl'] ?></td>
<td class="sm-small"><?= fe_e(fe_leser_erkannt($fe_le['erkannt'], $fe_le['hinweis'])) ?></td><?php } ?></tr>
<?php } ?>
</table>
<div class="sm-small" style="margin:6px 0 4px;"><?php echo fer_t('LESER.HINWEIS_QUELLE'); ?></div>
<?php } ?>

<?php /* Ferien-a1 (Verbesserungsbau 01.10.2026): Probe gegen die Quelle
   (DE-BY). Grau: der Knopf aendert nichts an der Anlage - er fragt die Quelle
   und zeigt die Antwort; die Termindatei bleibt, wie sie ist. */ ?>
<h3 class="sm-h3" id="quellprobe"><?php echo fer_t('QPROBE.H'); ?></h3>
<div class="sm-small"><?php echo fer_t('QPROBE.ERKL'); ?></div>
<div class="sm-knopfreihe">
<form action="index.php" method="post">
  <?php echo fer_fmt(); ?>
    <input data-role="none" type="hidden" name="quellprobe" value="1">
    <input data-role="none" type="hidden" name="activetab" value="tab-test">
    <button data-role="none" class="sm-btn sm-b-technik" type="submit" style="margin-top:0;"><?php echo fer_t('QPROBE.KNOPF'); ?></button>
</form>
</div>
<?php $fe_qp = function_exists('fer_quellprobe_lesen') ? fer_quellprobe_lesen() : null;
if ($fe_qp === null) { ?>
<div class="sm-small" id="quellprobe-leer"><?php echo fer_t('QPROBE.NOCH_KEINE'); ?></div>
<?php } else { ?>
<div class="sm-small" id="quellprobe-stand"><b><?= fe_e(sprintf(fer_t('QPROBE.STAND'), date('d.m.Y H:i:s', $fe_qp['zeit']), $fe_qp['region'])) ?></b></div>
<table class="sm-tbl" style="width:100%;" id="quellprobe-teile">
<tr><th><?php echo fer_t('QPROBE.SP_TEIL'); ?></th><th>HTTP</th><th><?php echo fer_t('QPROBE.SP_DAUER'); ?></th><th><?php echo fer_t('QPROBE.SP_GROESSE'); ?></th><th><?php echo fer_t('QPROBE.SP_EINTRAEGE'); ?></th></tr>
<?php foreach ($fe_qp['teile'] as $fe_qt) { ?>
<tr><td class="sm-mono"><?= fe_e($fe_qt['endpunkt']) ?></td>
<td><?= $fe_qt['status'] > 0 ? (int) $fe_qt['status'] : fe_e(fer_t('QPROBE.KEINE_ANTWORT')) ?></td>
<td><?= (int) $fe_qt['ms'] ?> ms</td><td><?= (int) $fe_qt['bytes'] ?> B</td>
<td><?= $fe_qt['anzahl'] >= 0 ? (int) $fe_qt['anzahl'] : '-' ?></td></tr>
<?php } ?>
</table>
<?php foreach ($fe_qp['teile'] as $fe_qt) { $fe_qe = $fe_qt['eintraege']; ?>
<div class="sm-small" style="margin-top:10px;"><b class="sm-mono"><?= fe_e($fe_qt['endpunkt']) ?></b> <span class="sm-mono"><?= fe_e($fe_qt['url']) ?></span></div>
<?php if ($fe_qt['endpunkt'] === 'SchoolHolidays' && $fe_qe) {
    $fe_qf = 0;
    foreach ($fe_qe as $fe_qx) { if ($fe_qx['wt_bis'] === 5) { $fe_qf++; } } ?>
<div class="sm-small quellprobe-freitag"><?= fe_e(sprintf(fer_t('QPROBE.FREITAG'), $fe_qf, count($fe_qe))) ?></div>
<table class="sm-tbl"><tr><th><?php echo fer_t('QPROBE.SP_VON'); ?></th><th><?php echo fer_t('QPROBE.SP_BIS'); ?></th><th><?php echo fer_t('QPROBE.SP_WT'); ?></th><th><?php echo fer_t('QPROBE.SP_NAME'); ?></th></tr>
<?php foreach ($fe_qe as $fe_qx) { ?>
<tr><td><?= fe_e($fe_qx['von']) ?></td><td><?= fe_e($fe_qx['bis']) ?></td><td><?= $fe_qx['wt_bis'] >= 1 && $fe_qx['wt_bis'] <= 7 ? fe_e(fer_t('TAG.T' . $fe_qx['wt_bis'])) : '-' ?></td><td><?= fe_e($fe_qx['name']) ?></td></tr>
<?php } ?>
</table>
<?php } elseif ($fe_qt['endpunkt'] === 'PublicHolidays' && $fe_qe) {
    $fe_qo = array();
    foreach ($fe_qe as $fe_qx) { if ($fe_qx['bereich'] !== '' && $fe_qx['bereich'] !== 'National') { $fe_qo[] = $fe_qx; } }
    if ($fe_qo) { ?>
<table class="sm-tbl"><tr><th><?php echo fer_t('QPROBE.SP_VON'); ?></th><th><?php echo fer_t('QPROBE.SP_NAME'); ?></th><th><?php echo fer_t('QPROBE.SP_BEREICH'); ?></th><th><?php echo fer_t('QPROBE.SP_CODES'); ?></th></tr>
<?php foreach ($fe_qo as $fe_qx) { ?>
<tr><td><?= fe_e($fe_qx['von']) ?></td><td><?= fe_e($fe_qx['name']) ?></td><td><?= fe_e($fe_qx['bereich']) ?></td><td class="sm-mono"><?= fe_e($fe_qx['codes'] !== '' ? $fe_qx['codes'] : '-') ?></td></tr>
<?php } ?>
</table>
<?php } else { ?>
<div class="sm-small"><?php echo fer_t('QPROBE.ORTLICH_KEINE'); ?></div>
<?php } ?>
<?php } ?>
<div class="sm-small" style="margin-top:4px;"><?= fe_e(sprintf(fer_t('QPROBE.ROH'), strlen($fe_qt['roh']), (int) $fe_qt['bytes'])) ?></div>
<div class="sm-log quellprobe-roh"><?= fe_e($fe_qt['roh']) ?></div>
<?php } ?>
<?php } ?>

<?php /* Gruppe 19 (1.2.28, V1): die Haus-Themen haus/kalender - grau aus, gruen letzte Sitzung ok, gelb gescheitert. */
if (function_exists('fer_haus_testzeile')) { list($fe_hz_st, $fe_hz_txt) = fer_haus_testzeile($fe_cfg); ?>
<h3 class="sm-h3" id="haus-kalender"><?php echo fe_e(fer_t('MQTT.HAUS_T_TITEL')); ?></h3>
<div class="<?= $fe_hz_st === 1 ? 'sm-alert sm-ok' : ($fe_hz_st === 0 ? 'sm-alert sm-warn' : 'sm-small') ?>" id="haus-kalender-lage"><?php echo fe_e($fe_hz_txt); ?></div>
<?php } ?>

<?php /* Gruppe 19 (1.2.28, N2/E-E8): die lesenden Ansichten ueber die Oberflaeche (hinter der Anmeldung, unabhaengig
   vom Haken "HTTP-Weg fuer Loxone annehmen"); bis 1.2.27 Verweise auf ferien.php. */ ?>
<h3 class="sm-h3"><?php echo fer_t('TEXT.ANSEHEN'); ?></h3>
<div class="sm-knopfreihe">
<a class="sm-btn sm-b-lesen"  href="index.php?ansicht=zeile" target="_blank"><?php echo fer_t('TEXT.LOXONE_ZEILE_ABRUFEN'); ?></a>
<a class="sm-btn sm-b-lesen"  href="index.php?ansicht=json" target="_blank"><?php echo fer_t('TEXT.JSON_ANSICHT'); ?></a>
</div>

<h3 class="sm-h3"><?php echo fer_t('TEXT.TECHNISCHE_AUSKUNFT'); ?></h3>
<div class="sm-knopfreihe">
<a class="sm-btn sm-b-technik"  href="index.php?ansicht=debug" target="_blank"><?php echo fer_t('TEXT.DEBUG_ALLE_TERMINE'); ?></a>
</div>

<h3 class="sm-h3"><?php echo fer_t('TEXT.LST_ETWAS_AUS'); ?></h3>
<div class="sm-knopfreihe">
<?php /* Nr. 36 b, Stufe 2: Testansage per POST mit Formularmerkmal (ein fester Satz mit
   den gespeicherten Einstellungen, jede Ausgabeart); das Ergebnis steht danach oben als
   Meldung. Bis 1.2.22 ein Verweis auf ?say=1 mit dem Token (F5 sprach erneut). */ ?>
<form action="index.php" method="post" style="display:inline;">
  <?php echo fer_fmt(); ?>
    <input data-role="none" type="hidden" name="ansage_test" value="1">
    <input data-role="none" type="hidden" name="activetab" value="tab-test">
    <button data-role="none" class="sm-btn sm-b-aktion" type="submit" style="margin-top:0;"><?php echo fer_t('TEXT.TEST_ANSAGE'); ?></button>
<?php /* Welle Mehrfach-Ziele (Sprachmodul 1.2.1): je weiteres Ziel ein Knopf "Testansage an Ziel n (Geraet (Plugin))";
   ohne weitere Ziele nichts. */
if (fer_mit_zielen()) { echo ansage_testknoepfe_html($fe_tts, fer_ansage_k(), array('klasse' => 'sm-btn sm-b-aktion')); } ?>
</form>
<?= fer_ansage_lage_html() ?>
<?php /* Gruppe 19 (1.2.28, N2/E-E8): Test-Push und Neu abrufen als POST-Formulare (Formularmerkmal, POST - Umleitung -
   GET) statt Verweisen auf ferien.php mit dem Token. Neu abrufen fragt die Quelle und SCHREIBT termine.json - Reihe
   "Loest etwas aus" (C6/O8); danach steht oben der Verweis auf die Debug-Ansicht. */ ?>
<form action="index.php" method="post" style="display:inline;">
  <?php echo fer_fmt(); ?>
    <input data-role="none" type="hidden" name="testpush" value="1">
    <input data-role="none" type="hidden" name="activetab" value="tab-test">
    <button data-role="none" class="sm-btn sm-b-aktion" type="submit" style="margin-top:0;"><?php echo fer_t('TEXT.TEST_PUSHNACHRICHT'); ?></button>
</form>
<form action="index.php" method="post" style="display:inline;">
  <?php echo fer_fmt(); ?>
    <input data-role="none" type="hidden" name="fetchnow" value="1">
    <input data-role="none" type="hidden" name="activetab" value="tab-test">
    <button data-role="none" class="sm-btn sm-b-aktion" type="submit" style="margin-top:0;"><?php echo fer_t('TEXT.NEU_ABRUFEN_DEBUG'); ?></button>
</form>
</div>


</div>

<!-- ================= Brueckentage ================= -->
<div class="sm-pane<?= fe_aktiv('tab-bridge') ?>" id="tab-bridge">
<h2><?php echo fer_t('TEXT.BRCKENTAGE_DER_NCHSTEN_12_MONATE'); ?></h2>
<div class="sm-small" style="margin-bottom:8px;"><?php echo fer_t('TEXT.WERKTAGE_ZWISCHEN_FEIERTAG_UND_WOC'); ?></div>
<?php /* Welcher Modus gilt, und was er ergibt - als Zahl, nicht als
   Versprechen. Der klassische Modus findet in DE-BY ueber 900 Tage genau
   drei Brueckentage und uebersieht dabei die Zeit zwischen Weihnachten und
   Neujahr geschlossen (gemessen 18.08.2026). Das soll man sehen, bevor man
   sich wundert, warum die Liste so kurz ist. */ ?>
<div class="sm-alert sm-info">
<b><?= fe_e($fe_cfg['bridge_mode'] === 'erweitert' ? fer_t('T12.BM_ERWEITERT') : fer_t('T12.BM_KLASSISCH')) ?></b>
&mdash; <?= sprintf(fe_e(fer_t('T12.BR_GEFUNDEN')), count((array) $fe_st['brueckentage'])) ?>
<?php if ($fe_cfg['bridge_mode'] === 'erweitert') { ?>
<?= ' ' . sprintf(fe_e(fer_t('T12.BR_LUECKE_GILT')), (int) $fe_cfg['bridge_luecke']) ?>
<?php } else { ?>
<br><span class="sm-small"><?php echo fer_t('T12.BR_HINWEIS_ERWEITERT'); ?></span>
<?php } ?>
</div>
<?php if (!empty($fe_st['brueckentage'])) { ?>
<table class="sm-tbl"><tr><th><?php echo fer_t('TEXT.DATUM'); ?></th><th><?php echo fer_t('TEXT.WOCHENTAG'); ?></th><th><?php echo fer_t('TEXT.IN_TAGEN'); ?></th><th><?php echo fer_t('TEXT.ERGIBT'); ?></th></tr>
<?php foreach ((array) $fe_st['brueckentage'] as $fe_t) {
    $fe_ts = strtotime($fe_t);
    $fe_in = (int) floor(($fe_ts - strtotime(date('Y-m-d'))) / 86400);
    $fe_wt = (int) date('N', $fe_ts);
    $fe_erg = $fe_wt === 5 ? fer_t('TX.WE_DOSO') : ($fe_wt === 1 ? fer_t('TX.WE_SADI') : fer_t('TX.WE_VIER')); ?>
<tr><td><?= fe_e(fe_d($fe_t)) ?></td><td><?= fe_e(fe_wochentag($fe_ts)) ?></td>
<td><?= $fe_in <= 0 ? fer_t('TX.HEUTE') : $fe_in ?></td><td><?= $fe_erg ?></td></tr>
<?php } ?></table>
<div class="sm-small" style="margin-top:8px;"><?php echo fer_t('TEXT.EIN_BRUECKENTAG_IST_EIN_WERKTAG_DE'); ?></div>
<?php } else { ?>
<div class="sm-alert sm-info"><?php echo fer_t('TEXT.ZURZEIT_SIND_KEINE_BRCKENTAGE_BEKA'); ?> <b><?php echo fer_t('REITER.EINSTELLUNGEN'); ?></b><?php echo fer_t('TEXT.OB_BRCKENTAGE_ERKENNEN_AKTIVIERT_U'); ?> <b><?php echo fer_t('REITER.TEST'); ?></b> <?php echo fer_t('TEXT.DIE_DATEN_NEU_AB'); ?></div>
<?php } ?>
</div>

<!-- ================= <?php echo fer_t('TEXT.KOMMENDE_FERIEN'); ?> ================= -->
<div class="sm-pane<?= fe_aktiv('tab-vacation') ?>" id="tab-vacation">
<h2><?php echo fer_t('REITER.FERIEN'); ?></h2>
<?php if (function_exists('fer_data')) { $fe_d = fer_data(); $fe_heute = date('Y-m-d'); ?>
<div class="sm-small" style="margin-bottom:8px;"><?php echo fer_t('TEXT.SCHULFERIEN_DES_GEWHLTEN_BUNDESLAN'); ?></div>
<table class="sm-tbl"><tr><th><?php echo fer_t('TX.SP_VON'); ?></th><th><?php echo fer_t('TX.SP_BIS'); ?></th><th><?php echo fer_t('TX.SP_BEZEICHNUNG'); ?></th><th><?php echo fer_t('TEXT.TAGE'); ?></th><th><?php echo fer_t('TX.SP_STATUS'); ?></th></tr>
<?php $fe_n = 0; foreach ((array) $fe_d['ferien'] as $fe_e2) {
    if ($fe_e2['bis'] < $fe_heute || $fe_n++ > 14) { continue; }
    $fe_tage = (int) round((strtotime($fe_e2['bis']) - strtotime($fe_e2['von'])) / 86400) + 1;
    $fe_in = (int) floor((strtotime($fe_e2['von']) - strtotime($fe_heute)) / 86400); ?>
<tr><td><?= fe_e(fe_d($fe_e2['von'])) ?></td><td><?= fe_e(fe_d($fe_e2['bis'])) ?></td>
<td><?= fe_e($fe_e2['name']) ?><?= !empty($fe_e2['urlaub']) ? ' <span class="sm-small">' . fer_t('TEXT.URLAUB_ABWESEND_3') . '</span>' : (!empty($fe_e2['eigen']) ? ' <span class="sm-small">' . fer_t('TEXT.EIGENER_TERMIN') . '</span>' : '') ?><?= !empty($fe_e2['ics']) ? ' <span class="sm-small">' . fer_t('T12.AUS_KALENDER') . '</span>' : '' ?></td>
<td><?= $fe_tage ?></td>
<td><?= $fe_in <= 0 ? '<b>' . fer_t('TEXT.LUFT') . '</b>' : sprintf(fer_t($fe_in === 1 ? 'TX.IN_TAG' : 'TX.IN_TAGEN'), $fe_in) ?></td></tr>
<?php } ?></table>

<?php /* Die zweite Region steht in einer EIGENEN Tabelle, nicht gemischt in
   der ersten. Zwei Bundeslaender in einer Liste liest sich wie ein
   Bundesland mit doppelt so vielen Ferien - und genau das soll niemand
   glauben. */ ?>
<?php if (!empty($fe_d['ferien2'])) { ?>
<h2><?= sprintf(fe_e(fer_t('T12.FE2_H')), fe_e($fe_cfg['subdivision2'])) ?></h2>
<table class="sm-tbl"><tr><th><?php echo fer_t('TX.SP_VON'); ?></th><th><?php echo fer_t('TX.SP_BIS'); ?></th><th><?php echo fer_t('TX.SP_BEZEICHNUNG'); ?></th><th><?php echo fer_t('TEXT.TAGE'); ?></th><th><?php echo fer_t('TX.SP_STATUS'); ?></th></tr>
<?php $fe_n = 0; foreach ((array) $fe_d['ferien2'] as $fe_e2) {
    if ($fe_e2['bis'] < $fe_heute || $fe_n++ > 14) { continue; }
    $fe_tage = (int) round((strtotime($fe_e2['bis']) - strtotime($fe_e2['von'])) / 86400) + 1;
    $fe_in = (int) floor((strtotime($fe_e2['von']) - strtotime($fe_heute)) / 86400); ?>
<tr><td><?= fe_e(fe_d($fe_e2['von'])) ?></td><td><?= fe_e(fe_d($fe_e2['bis'])) ?></td>
<td><?= fe_e($fe_e2['name']) ?></td><td><?= $fe_tage ?></td>
<td><?= $fe_in <= 0 ? '<b>' . fer_t('TEXT.LUFT') . '</b>' : sprintf(fer_t($fe_in === 1 ? 'TX.IN_TAG' : 'TX.IN_TAGEN'), $fe_in) ?></td></tr>
<?php } ?></table>
<?php } elseif (trim((string) $fe_cfg['subdivision2']) !== '') { ?>
<div class="sm-alert sm-warn"><?= sprintf(fe_e(fer_t('T12.FE2_LEER')), fe_e($fe_cfg['subdivision2'])) ?></div>
<?php } ?>
<?php } else { ?>
<div class="sm-alert sm-info"><?php echo fer_t('TEXT.DIE_BIBLIOTHEK_DES_PLUGINS_WURDE_N'); ?></div>
<?php } ?>
</div>

<!-- ================= <?php echo fer_t('TEXT.KOMMENDE_FEIERTAGE'); ?> ================= -->
<div class="sm-pane<?= fe_aktiv('tab-holiday') ?>" id="tab-holiday">
<h2><?php echo fer_t('REITER.FEIERTAGE'); ?></h2>
<?php if (function_exists('fer_data')) { if (!isset($fe_d)) { $fe_d = fer_data(); } $fe_heute = date('Y-m-d'); ?>
<div class="sm-small" style="margin-bottom:8px;"><?php echo fer_t('TEXT.GESETZLICHE_FEIERTAGE_DES_GEWHLTEN'); ?></div>
<?php
/* Wie viele der kommenden Feiertage auf ein Wochenende fallen.
 *
 * Je Zeile stand das schon seit 1.1.0 - gezaehlt wurde es nie, und gerade
 * die Summe ist die Auskunft, die jemanden interessiert. Gezaehlt wird ueber
 * ALLE kommenden Feiertage, nicht nur die 18 angezeigten; sonst haengt die
 * Zahl an der Laenge der Tabelle. */
$fe_we_zahl = 0; $fe_ft_zahl = 0;
foreach ((array) $fe_d['feiertage'] as $fe_e2) {
    if ($fe_e2['bis'] < $fe_heute) { continue; }
    $fe_ft_zahl++;
    if ((int) date('N', strtotime($fe_e2['von'])) >= 6) { $fe_we_zahl++; }
}
?>
<div class="sm-alert sm-info"><?= sprintf(fe_e(fer_t('T12.FT_VERLOREN')), (int) $fe_we_zahl, (int) $fe_ft_zahl) ?></div>
<table class="sm-tbl" style="width:100%;"><tr><th><?php echo fer_t('TEXT.DATUM'); ?></th><th><?php echo fer_t('TEXT.WOCHENTAG'); ?></th><th><?php echo fer_t('TX.SP_BEZEICHNUNG'); ?></th><th><?php echo fer_t('TEXT.IN_TAGEN'); ?></th></tr>
<?php $fe_n = 0; foreach ((array) $fe_d['feiertage'] as $fe_e2) {
    if ($fe_e2['bis'] < $fe_heute || $fe_n++ > 17) { continue; }
    $fe_in = (int) floor((strtotime($fe_e2['von']) - strtotime($fe_heute)) / 86400);
    $fe_wt = (int) date('N', strtotime($fe_e2['von'])); ?>
<tr><td><?= fe_e(fe_d($fe_e2['von'])) ?></td>
<td><?= fe_e(fe_wochentag(strtotime($fe_e2['von']))) ?><?= ($fe_wt >= 6) ? ' <span class="sm-small">' . fer_t('TEXT.FLLT_AUFS_WOCHENENDE') . '</span>' : '' ?></td>
<td><?= fe_e($fe_e2['name']) ?><?= !empty($fe_e2['eigen']) ? ' <span class="sm-small">' . fer_t('TEXT.EIGENER_TERMIN') . '</span>' : '' ?><?= !empty($fe_e2['ortlich']) ? ' <span class="sm-small">' . fer_t('TEXT.NUR_RTLICH') . '</span>' : '' ?><?php
    /* Art und Halbtag - die beiden Angaben, die die Datenquelle seit jeher
       mitliefert und die das Plugin bis 1.1.7 weggeworfen hat. Fuer DE/AT
       steht hier nie etwas; sichtbar wird es beim Laenderwechsel. */
    if (isset($fe_e2['art']) && $fe_e2['art'] !== '' && $fe_e2['art'] !== 'Public') {
        echo ' <span class="sm-small">[' . fe_e($fe_e2['art']) . ']</span>';
    }
    if (!empty($fe_e2['halbtag'])) {
        echo ' <span class="sm-small">' . fe_e(fer_t('T12.FT_HALBTAG'))
           . (!empty($fe_e2['hinweis']) ? ': ' . fe_e($fe_e2['hinweis']) : '') . '</span>';
    } ?></td>
<td><?= $fe_in <= 0 ? '<b>' . fer_t('TX.HEUTE') . '</b>' : $fe_in ?></td></tr>
<?php } ?></table>
<?php } else { ?>
<div class="sm-alert sm-info"><?php echo fer_t('TEXT.DIE_BIBLIOTHEK_DES_PLUGINS_WURDE_N'); ?></div>
<?php } ?>
</div>

<!-- ================= <?php echo fer_t('TEXT.PROTOKOLL'); ?> ================= -->
<div class="sm-pane<?= fe_aktiv('tab-log') ?>" id="tab-log">
<h2><?php echo fer_t('REITER.LOG'); ?></h2>
<div class="sm-small" style="margin-bottom:8px;"><?php echo fer_t('TEXT.PROTOKOLLIERT_WERDEN_DATENABRUFE_Z'); ?><br><?php echo fer_t('TEXT.DATEI'); ?> <span class="sm-mono"><?= fe_e($fe_logfile) ?></span></div>
<?php if ($fe_loglines) { ?>
<div class="sm-log"><?= fe_e(implode("\n", $fe_loglines)) ?></div>
<?php } else { ?>
<div class="sm-alert sm-info"><?php echo fer_t('TEXT.NOCH_KEINE_PROTOKOLL_EINTRGE_VORHA'); ?></div>
<?php } ?>
<div class="sm-legende">
<span><i class="sm-punkt sm-b-aktion"></i> <?php echo fer_t('LEGENDE.AKTION'); ?></span>
</div>
<div class="sm-knopfreihe">
<form action="index.php" method="post">
  <?php echo fer_fmt(); ?>
    <input data-role="none" type="hidden" name="clearlog" value="1">
    <input data-role="none" type="hidden" name="activetab" value="tab-log">
    <?php /* Orange, nicht rot: Rot ist im Hausstandard nicht vorgesehen -
       es liest sich als Warnung vor einer Gefahr, und ein geleertes
       Protokoll ist keine. Die Farbe sagt hier nur: dieser Knopf
       veraendert etwas. */ ?>
    <button data-role="none" class="sm-btn sm-b-aktion" type="submit"><?php echo fer_t('TEXT.PROTOKOLL_LEEREN'); ?></button>
</form>
</div>
<?php /* I8 (1.2.16): die Fehlerausgabe des Cron (cron.err) - sobald etwas
   darin steht. */
$fe_cronerr = dirname($fe_logfile) . '/cron.err';
if (is_file($fe_cronerr) && @filesize($fe_cronerr) > 0) { ?>
<h3 class="sm-h3">cron.err</h3>
<div class="sm-log"><?= fe_e(implode("\n", array_slice(file($fe_cronerr, FILE_IGNORE_NEW_LINES) ?: array(), -100))) ?></div>
<?php } ?>
<?php /* O9 (1.2.16): Hinweis auf die Ramdisk und die Liste der LoxBerry-
   Logdateien (Regeln/04, Reiter Logdateien). */ ?>
<div class="sm-hinweis"><?php echo fer_t('MELD.LOG_RAMDISK'); ?></div>
<?php
if (class_exists('LBWeb', false) && method_exists('LBWeb', 'loglist_html')) {
    echo LBWeb::loglist_html();
}
?>
</div>


<h2><?= fer_t('TEXT.H_SICHERUNG') ?></h2>
<div class="sm-hinweis"><?= fer_t('TEXT.SICH_ERKLAERUNG') ?></div>
<div class="sm-warnung"><?= fer_t('TEXT.SICH_WARNUNG') ?></div>
<?php /* X-3 (Verbesserungsbau 01.10.2026): wuerde das eigene Zurueckspielen die
   Sicherung abweisen, steht es gelb am Knopf - mit den Namen der
   Einstellungen, nie mit den Werten. DIESELBE Pruefung wie beim
   Zurueckspielen; gesichert wird trotzdem vollstaendig. */
$fe_altw = function_exists('fer_rueckspiel_altwerte') ? fer_rueckspiel_altwerte() : array();
if ($fe_altw) { ?>
<div class="sm-warnung" id="sicherung-altwerte"><?= fe_e(sprintf(fer_t('SICHWARN.KNOPF'), implode(', ', $fe_altw))) ?></div>
<?php } ?>
<div class="sm-legende">
<span><i class="sm-punkt sm-b-lesen"></i> <?php echo fer_t('LEGENDE.LESEN'); ?></span>
<span><i class="sm-punkt sm-b-aktion"></i> <?php echo fer_t('LEGENDE.AKTION'); ?></span>
</div>
<div class="sm-knopfreihe">
  <!-- ZWEI GETRENNTE Formulare. Das Sichern schickt einen Download und ruft
       exit auf; das Zurueckspielen braucht enctype="multipart/form-data".
       Wer beides in ein Formular legt, bekommt entweder keinen Upload oder
       einen Download, der das Speichern verschluckt. -->
  <form action="index.php" method="post">
    <?php echo fer_fmt(); ?>
    <input data-role="none" type="hidden" name="activetab" value="tab-settings">
    <button data-role="none" class="sm-btn sm-b-lesen" type="submit" name="fer_sichern" value="1"><?= fer_t('TEXT.K_SICHERN') ?></button>
  </form>
  <form action="index.php" method="post" enctype="multipart/form-data">
    <?php echo fer_fmt(); ?>
    <input data-role="none" type="hidden" name="activetab" value="tab-settings">
    <input data-role="none" type="file" name="fer_sicherung" accept=".json">
    <?= sicherung_haken_zeile(fer_sicherung_beschreibung()) ?>
    <button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="fer_zurueck" value="1"><?= fer_t('TEXT.K_ZURUECK') ?></button>
  </form>
</div>
</div>
<script>
function feBruecke() {
    // Das Lueckenfeld hat nur im erweiterten Modus eine Wirkung. Ein
    // Eingabefeld, das nichts bewirkt, ist schlimmer als keines.
    var m = document.getElementById('bridge_mode');
    var f = document.getElementById('luecke_feld');
    if (m && f) { f.style.display = (m.value === 'erweitert') ? '' : 'none'; }
}
(function () {
    var tabs = document.querySelectorAll('.sm-tab');
    function activate(id) {
        tabs.forEach(function (t) { t.classList.toggle('sm-active', t.dataset.pane === id); });
        document.querySelectorAll('.sm-pane').forEach(function (p) { p.classList.toggle('sm-active', p.id === id); });
        // Damit ein Absenden im richtigen Reiter zurueckkommt.
        document.querySelectorAll('input[name="activetab"]').forEach(function (f) { f.value = id; });
    }
    tabs.forEach(function (t) {
        t.addEventListener('click', function (ev) {
            // Ohne JavaScript folgt der Browser dem href und der Server
            // liefert den richtigen Reiter. Mit JavaScript geht es schneller
            // ohne Neuladen - deshalb hier den Verweis abfangen.
            //
            // Ausnahme: Reiter mit data-reload. Deren Inhalt entsteht erst,
            // wenn der Server sie als aktiv kennt (Reiter Test - die
            // Selbstpruefung ruft den eigenen Endpunkt auf). Hier NICHT
            // abfangen, sonst zeigt der Reiter eine leere Seite.
            if (t.dataset.reload === '1') { return; }
            ev.preventDefault();
            activate(t.dataset.pane);
        });
    });
    activate(<?= json_encode($fe_tab) ?>);
    feBruecke();
})();
</script>
<script src="beschriftung.js?v=<?= (int) @filemtime(__DIR__ . '/beschriftung.js') ?>" defer></script>
<?php
if ($fe_frame) { LBWeb::lbfooter(); }
