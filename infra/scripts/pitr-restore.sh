#!/usr/bin/env bash
# Prépare un dossier de données PostgreSQL qui rejoue l'archive WAL jusqu'à un instant donné (restauration à un instant donné, PITR) :
# sauvegarde de base (pg_basebackup, format tar) + segments archivés par wal-archive.sh.
#
# Usage : pitr-restore.sh <base.tar.gz | base.tar> <dossier des segments WAL> <dossier de données à remplir> <instant | latest>
#   instant : « AAAA-MM-JJ HH:MM:SS[.µs]+00 » (fuseau obligatoire : un instant sans fuseau est refusé) ; latest : jusqu'au dernier segment.
# Le dossier de données doit être absent ou vide ; il est mis en 0700. Le propriétaire doit ensuite être celui du processus PostgreSQL
# (uid 999 dans l'image officielle) : `chown -R 999:999`. Le chemin des segments VU PAR POSTGRESQL au moment de la reprise est PITR_WAL_PATH
# (défaut : /wal, le point de montage attendu dans le conteneur de reprise).
# La reprise se termine par une PROMOTION : la base devient inscriptible à l'instant choisi. Aucune base existante n'est touchée.
# Pour l'utiliser sur la production : docs/runbooks/restauration.md, section « Restauration à un instant donné ».
#
# STATUT : écrit le 2027-01-01 ; essayé par infra/scripts/tests/pitr_e2e_test.sh, PAS activé en production.
set -euo pipefail

log() { printf '%s pitr-restore: %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$*"; }
fail() { log "ERREUR: $*" >&2; exit 1; }

[ "$#" -eq 4 ] || fail "usage : $0 <base.tar[.gz]> <dossier WAL> <dossier de données> <instant|latest>"
base="$1"; wal="$2"; data="$3"; target="$4"
wal_in_container="${PITR_WAL_PATH:-/wal}"

[ -f "$base" ] || fail "sauvegarde de base introuvable : $base"
[ -d "$wal" ] || fail "dossier des segments introuvable : $wal"
case "$wal_in_container" in
  /* ) ;;
  *) fail "PITR_WAL_PATH doit être un chemin absolu" ;;
esac
case "$wal_in_container" in
  *[!A-Za-z0-9/_.-]*) fail "PITR_WAL_PATH : caractères interdits (lettres, chiffres, / _ . - seulement)" ;;
esac

if [ "$target" != latest ]; then
  [[ "$target" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}[\ T][0-9]{2}:[0-9]{2}:[0-9]{2}(\.[0-9]{1,6})?(Z|[+-][0-9]{2}(:?[0-9]{2})?)$ ]] \
    || fail "instant invalide : « $target » (attendu : AAAA-MM-JJ HH:MM:SS+00, fuseau compris, ou « latest »)"
fi

if [ -e "$data" ] && [ -n "$(ls -A -- "$data" 2>/dev/null)" ]; then
  fail "le dossier de données n'est pas vide : $data (ce script ne remplace jamais des données)"
fi
mkdir -p -- "$data"
chmod 0700 -- "$data"

case "$base" in
  *.gz) tar -xzf "$base" -C "$data" ;;
  *) tar -xf "$base" -C "$data" ;;
esac
[ -f "$data/PG_VERSION" ] || fail "la sauvegarde de base ne contient pas PG_VERSION : archive invalide"
[ -f "$data/backup_label" ] || fail "la sauvegarde de base ne contient pas backup_label : ce n'est pas une sauvegarde pg_basebackup"

# Les segments que la sauvegarde embarque déjà (-X fetch) sont dans pg_wal ; les suivants viennent de l'archive.
{
  echo "# Reprise à un instant donné (pitr-restore.sh, $(date -u +%Y-%m-%dT%H:%M:%SZ))"
  echo "restore_command = 'cp ${wal_in_container}/%f %p'"
  if [ "$target" != latest ]; then
    echo "recovery_target_time = '${target}'"
    echo "recovery_target_inclusive = on"
  fi
  echo "recovery_target_action = 'promote'"
} >> "$data/postgresql.auto.conf"
touch "$data/recovery.signal"
chmod 0600 "$data/postgresql.auto.conf"

log "dossier prêt : $data (cible : $target, segments lus dans ${wal_in_container} au démarrage)"
