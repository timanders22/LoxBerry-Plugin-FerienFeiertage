#!/bin/bash
# Ferien und Feiertage - preupgrade (laeuft als Benutzer loxberry)
# command <TEMPFOLDER> <NAME> <FOLDER> <VERSION> <BASEFOLDER>
#
# BERICHTIGT IN 1.2.16 (I10): hier stand, $ARGV1 sei der Ordner, in den
# LoxBerry das neue Archiv entpackt. $1 ist aber eine zehnstellige
# Zufallskennung, kein Pfad (Regeln/06, "$1 an die Upgrade-Skripte ist kein
# Pfad"). Die Sicherung liegt deshalb NEBEN dem Datenordner, nicht darin:
# der Installer ruft &purge_installation auch im Upgrade-Zweig
# (plugininstall.pl :874/:886) und loescht config/plugins/<x>/,
# data/plugins/<x>/, bin/, templates/ und beide webfrontend-Ordner. Der
# Punkt im Namen ist der ganze Unterschied: "rm -rf .../<x>/" trifft den
# Nachbarn "<x>.upgrade_sicherung" nicht.
# [upgrade_daten] Argumente des Installers festhalten - unten sichert der gemeinsame Baustein
# [upgrade_daten] upgrade_daten.sh (neben diesem Skript) den ganzen Datenordner.
UPGD_ORDNER="$3"; UPGD_WURZEL="$5"
[ -f "$(dirname "$0")/upgrade_daten.sh" ] || { echo "<FAIL> Der Baustein upgrade_daten.sh fehlt neben $(basename "$0") - das Paket ist unvollstaendig, nichts angefasst."; exit 2; }
# [upgrade_daten] Einstellungen und Dienstmerker festhalten; nach einem abgebrochenen Update zuerst dessen Stand herstellen.
. "$(dirname "$0")/upgrade_daten.sh" && upgrade_daten_anfang "$UPGD_ORDNER" "$UPGD_WURZEL" "$(dirname "$0")"

ARGV3=$3; ARGV5=$5
PFOLDER="${ARGV3:-ferien}"; BASE="${ARGV5:-$LBHOMEDIR}"
# I7 (1.2.16): alles, was diese Skripte anlegen, ist nur fuer loxberry lesbar.
umask 077
# Wurzelsuche wie in den uebrigen Hakenskripten (fail-closed): ohne
# config/plugins, data/plugins UND config/system/general.json wird nichts
# angefasst (Regeln/06).
if [ -z "$BASE" ] || [ ! -d "$BASE/config/plugins" ] || [ ! -d "$BASE/data/plugins" ] \
   || [ ! -f "$BASE/config/system/general.json" ]; then
    echo "<WARNING> Kein LoxBerry-Wurzelverzeichnis erkannt ('$BASE') - dieses Skript tut nichts."
    exit 2
fi
case "$PFOLDER" in
    ''|*/*|*..*) echo "<WARNING> Unzulaessiger Ordnername '$PFOLDER' - dieses Skript tut nichts."; exit 2 ;;
esac

# ---------------------------------------------------------------------------
# ZUERST die Marke "Aktualisierung laeuft" (I1, Entscheidung 1) - vor jeder
# Sicherung. Nur mit ihr spielt postinstall.sh zurueck; preinstall.sh legt
# ohne sie liegengebliebene Bestaende beiseite. Kein Altersvergleich: eine
# vergessene Marke gilt (Entscheidung 8, Frage 17). postinstall.sh raeumt sie
# ueber einen trap ab.
MARKE="$BASE/data/plugins/$PFOLDER.upgrade_laeuft"
# Seit 1.2.27 traegt die Marke die Zeit (Unix-Sekunden): die Befehlsbruecke (bin/befehlsbruecke.sh, gemeinsame
# Stammfassung) startet nur, wenn keine Marke juenger als 3600 s liegt - eine leere Marke galt ihr nicht.
# Gruppe 19 (1.2.28, FE6, Entscheidung 1 "nur Marke"; wortgleich Abfahrts-Assistent 1.6.31): laesst sich die Marke
# nicht anlegen, hielte postinstall.sh das Update fuer eine Neuinstallation, und preinstall.sh legte die Einstellungen
# beiseite. Deshalb Abbruch mit rc 2, VOR purge_installation (plugininstall.pl :882-890 -> &fail); bis 1.2.27 nur
# eine Warnung und rc 0. In geschweiften Klammern: sonst schreibt die Schale ihre eigene Meldung ("Is a directory",
# "cannot create ...") am 2>/dev/null vorbei ins Protokoll (N8).
{ date +%s > "$MARKE"; } 2>/dev/null
if ! grep -qx '[0-9][0-9]*' "$MARKE" 2>/dev/null; then
    echo "<FAIL> Die Marke $MARKE liess sich nicht anlegen."
    echo "<FAIL> Ohne sie hielte die Installation dieses Update fuer eine Neuinstallation und legte"
    echo "<FAIL> die Einstellungen beiseite. Die Aktualisierung wird abgebrochen; die bisherige"
    echo "<FAIL> Fassung bleibt unveraendert installiert."
    exit 2
fi
# ---------- Update-Schutz (05.11.2026, Bauart Govee 0.9.34) ----------
# plugininstall.pl bricht nur bei Rueckgabewert >1 vor purge_installation ab. Die Kopie entsteht als <Ziel>.neu.<pid>, traegt 0600,
# BEVOR Inhalt hineinkommt, wird mit cmp verglichen und erst dann per mv an ihren Platz gestellt: eine heile Sicherung bleibt heil.
ZS_FEHL=""
zs_hinlegen() {   # $1 Quelle, $2 Ziel
    [ -d "$2" ] && return 1
    zs_neu="$2.neu.$$"
    rm -f "$zs_neu" 2>/dev/null
    if { : > "$zs_neu"; } 2>/dev/null && chmod 600 "$zs_neu" 2>/dev/null \
       && cp "$1" "$zs_neu" 2>/dev/null && cmp -s "$1" "$zs_neu" \
       && mv -f "$zs_neu" "$2" 2>/dev/null; then
        return 0
    fi
    rm -f "$zs_neu" 2>/dev/null
    return 1
}
zs_schluss() {   # Fehlschlag gesammelt: Marke weg, Abbruch vor purge_installation
    [ -n "$ZS_FEHL" ] || return 0
    echo "<FAIL> Nicht gesichert:$ZS_FEHL - die Aktualisierung wird abgebrochen, damit der Purge die Originale nicht loescht."
    echo "<FAIL> Die bisherige Fassung bleibt installiert. Bitte Platz und Rechte unter config/plugins und data/plugins pruefen."
    rm -f "$MARKE" 2>/dev/null
    rm -rf "${NEU:?}" 2>/dev/null
    exit 2
}

# Gruppe 1 (1.2.27): die Befehlsbruecke vor dem Austausch der Dateien anhalten. Die Marke liegt schon - der Waechter
# im Minutentakt startet sie bis postinstall.sh nicht neu. Bis 1.2.26 gab es keine Bruecke (dann fehlt die Datei).
BBSH="$BASE/bin/plugins/$PFOLDER/befehlsbruecke.sh"
if [ -f "$BBSH" ]; then
    echo "<INFO> Befehlsbruecke: $(timeout 40 bash "$BBSH" stop 2>&1 | head -n 1)"
fi

SICHER="$BASE/data/plugins/$PFOLDER.upgrade_sicherung"
NEU="$SICHER.neu"

# Traegt die Datei das Aktionstoken? Dieselbe Frage wie fer_config_hat_inhalt()
# in ferien_lib.php. Entschieden wird nach INHALT, nicht nach Form oder Groesse:
# eine abgeschnittene ferien.json ist weder leer noch "{}".
# Rueckgabe: 0 ja, 1 nein, 2 nicht pruefbar (kein php im Pfad).
fer_traegt_token() {
    [ -s "$1" ] || return 1
    command -v php >/dev/null 2>&1 || return 2
    php -r '$d = json_decode((string) @file_get_contents($argv[1]), true);
        exit(is_array($d) && isset($d["aktionstoken"]) && is_string($d["aktionstoken"])
             && trim($d["aktionstoken"]) !== "" ? 0 : 1);' -- "$1" 2>/dev/null
    case $? in 0) return 0 ;; 1) return 1 ;; *) return 2 ;; esac
}

# I2 (1.2.16): die Sicherung wird JEDES MAL neu gebaut - erst als .neu, dann
# umbenannt. Bis 1.2.15 kamen neue Dateien in einen vorhandenen Ordner, und
# eine termine.json aus einem frueheren, abgebrochenen Vorgang blieb darin
# liegen und wurde beim naechsten Update eingespielt (gemessen: Ferien einer
# fremden Region, Installer-Pruefer F2c). Entscheidung 1: bei einem Upgrade
# wird nie ein Bestand aus einem frueheren Vorgang eingespielt.
rm -rf "${NEU:?}" 2>/dev/null
if ! mkdir -p "$NEU" 2>/dev/null; then
    echo "<FAIL> Die Update-Sicherung liess sich nicht anlegen (Platz? Rechte?): $NEU - die Aktualisierung wird abgebrochen."
    rm -f "$MARKE" 2>/dev/null
    exit 2
fi
chmod 0700 "$NEU" 2>/dev/null

CF="$BASE/config/plugins/$PFOLDER/ferien.json"
if [ -f "$CF" ]; then
    if cp -p "$CF" "$NEU/ferien.json" 2>/dev/null && cmp -s "$CF" "$NEU/ferien.json"; then
        chmod 0600 "$NEU/ferien.json" 2>/dev/null
        fer_traegt_token "$CF"
        case $? in
            0) echo "<OK> Konfiguration gesichert." ;;
            1) echo "<WARNING> Die Konfiguration traegt kein Aktionstoken (unlesbar oder abgeschnitten): $CF"
               echo "<WARNING> Gesichert ist sie trotzdem; postinstall.sh holt das Token aus der Zweitschrift, wenn es eine gibt." ;;
            *) echo "<OK> Konfiguration gesichert (Inhalt ohne php nicht pruefbar)." ;;
        esac
    else
        rm -f "$NEU/ferien.json" 2>/dev/null
        echo "<WARNING> Die Konfiguration liess sich NICHT sichern (Platz? Rechte?): $CF"
        ZS_FEHL="$ZS_FEHL ferien.json"
    fi
else
    echo "<INFO> Keine Konfiguration vorhanden - nichts zu sichern."
fi

# Termine und Kalender-Zwischenspeicher. BERICHTIGT IN 1.2.16 (I10): hier
# stand, die Termine "werden vom Update nicht angefasst". Der Installer
# raeumt data/plugins/<ordner>/ beim Update ab (Installer-Pruefer F6: nach
# purge fehlte termine.json). I4: kalender.json geht mit - sonst fielen
# URLAUB und URLAUBHEIM nach jedem Update auf 0, bis der Kalender wieder
# antwortet.
for F in termine.json kalender.json; do
    Q="$BASE/data/plugins/$PFOLDER/$F"
    [ -f "$Q" ] || continue
    if cp -p "$Q" "$NEU/$F" 2>/dev/null && cmp -s "$Q" "$NEU/$F"; then
        chmod 0600 "$NEU/$F" 2>/dev/null
    else
        rm -f "$NEU/$F" 2>/dev/null
        echo "<WARNING> $F liess sich NICHT sichern: $Q"
        ZS_FEHL="$ZS_FEHL $F"
    fi
done
# I3 (1.2.16): ferien.log wird NICHT gesichert. log/plugins/<ordner> raeumt der
# Installer beim Update gar nicht ab (nur bei "all", plugininstall.pl :1643);
# das Zurueckkopieren ueberschrieb die Zeilen aus der Luecke, darunter die
# Meldung, dass aus der Zweitschrift geheilt wurde (Regeln/06).

# Die neue Sicherung an ihren Platz - die alte faellt dabei.
zs_schluss
rm -rf "${SICHER:?}" 2>/dev/null
if ! mv "$NEU" "$SICHER" 2>/dev/null; then
    echo "<WARNING> Die Update-Sicherung liess sich nicht an ihren Platz bringen: $SICHER"
    ZS_FEHL="$ZS_FEHL Update-Sicherung"
    zs_schluss
fi
# befehle/ ueberlebt das Update bewusst nicht: die Befehlsbruecke legt den Ordner samt Optionsdatei beim
# Start neu an (Regeln/06, Entscheidung des Hausherrn 15.11.2026). Alles andere im Datenordner traegt der
# Baustein unten ueber das Update.
UPGD_OHNE="befehle"
# [upgrade_daten] Gemeinsamer Baustein (Werkzeuge/gemeinsam/upgrade_daten.sh): den ganzen Datenordner
# [upgrade_daten] neben den Ordner sichern; misslingt das, bricht die Aktualisierung mit Rueckgabe 2 ab.
if [ -f "$(dirname "$0")/upgrade_daten.sh" ] && . "$(dirname "$0")/upgrade_daten.sh"; then
    upgrade_daten_sichern "$UPGD_ORDNER" "$UPGD_WURZEL" || exit 2
else
    echo "<FAIL> Der Baustein upgrade_daten.sh fehlt neben $(basename "$0") - die Aktualisierung wird abgebrochen,"
    echo "<FAIL> die bisherige Fassung bleibt installiert."
    exit 2
fi
exit 0
