#!/bin/bash
# Sauvegarde quotidienne de la base SQLite (lancée chaque nuit par cron, installée par deploy.sh).
# Copie cohérente même si l'application tourne (VACUUM INTO), conservée 30 jours
# dans var/backups/quotidien/.
set -euo pipefail

APPDIR="$(cd "$(dirname "$0")" && pwd)"
PHPBIN="${PHPBIN:-php}"
DBPATH="$APPDIR/var/data/bougerolle.db"
DESTDIR="$APPDIR/var/backups/quotidien"
GARDER_JOURS="${GARDER_JOURS:-30}"
WEBUSER="${WEBUSER:-www-data}"

[ -f "$DBPATH" ] || { echo "Base introuvable : $DBPATH" >&2; exit 1; }
mkdir -p "$DESTDIR"

FICHIER="$DESTDIR/bougerolle-$(date +%Y%m%d-%H%M%S).db"
"$PHPBIN" -r '
    $db = new PDO("sqlite:" . $argv[1]);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->exec("VACUUM INTO " . $db->quote($argv[2]));
    $ok = (new PDO("sqlite:" . $argv[2]))->query("PRAGMA integrity_check")->fetchColumn();
    if ($ok !== "ok") { fwrite(STDERR, "Copie corrompue : $ok\n"); exit(1); }
' "$DBPATH" "$FICHIER"

chmod 640 "$FICHIER"
id "$WEBUSER" >/dev/null 2>&1 && chown "$WEBUSER":"$WEBUSER" "$DESTDIR" "$FICHIER" || true

find "$DESTDIR" -name 'bougerolle-*.db' -mtime +"$GARDER_JOURS" -delete

echo "$(date '+%F %T') sauvegarde OK : $FICHIER ($(du -h "$FICHIER" | cut -f1))"
