#!/usr/bin/env bash
# Essai de bout en bout de la restauration à un instant donné (PITR), avec le VRAI PostgreSQL (image épinglée du compose) :
#   1. une base A archive ses segments WAL par infra/scripts/wal-archive.sh (archive_command) ;
#   2. sauvegarde de base (pg_basebackup), puis trois lots de lignes séparés par deux instants connus (T1, T2) ;
#   3. A est arrêtée ; infra/scripts/pitr-restore.sh prépare deux dossiers de données, l'un « jusqu'à T1 », l'autre « latest » ;
#   4. deux bases jetables (B, C) démarrent sur ces dossiers : B doit contenir le lot 1 et le lot 2 (avant T1) mais PAS le lot 3 ;
#      C doit tout contenir. Un instant sans fuseau et un dossier non vide doivent être refusés.
# Exige Docker. Sans Docker : « SKIP », sortie 0 (poste de développement). Aucun conteneur, volume ou réseau hors de ceux que ce script crée
# (préfixe pitr-e2e-<pid>) ; tout est supprimé à la fin, y compris en cas d'échec.
set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SCRIPTS="$(cd "$HERE/.." && pwd)"
COMPOSE="$SCRIPTS/../docker-compose.prod.yml"

if ! command -v docker >/dev/null 2>&1 || ! docker info >/dev/null 2>&1; then
  echo "SKIP : Docker indisponible, essai PITR non exécuté"
  exit 0
fi

# Même image que la production (épinglée par empreinte) : on essaie ce qui tournera vraiment.
IMAGE="$(grep -m1 -E '^[[:space:]]+image: postgres:16@sha256:' "$COMPOSE" | sed -E 's/^[[:space:]]+image: //')"
[ -n "$IMAGE" ] || { echo "image PostgreSQL introuvable dans $COMPOSE" >&2; exit 1; }

P="pitr-e2e-$$"
WORK="$(mktemp -d)"
FAILS=0
cleanup() {
  docker rm -f "$P-a" "$P-b" "$P-c" >/dev/null 2>&1 || true
  docker volume rm -f "$P-adata" "$P-wal" "$P-bdata" "$P-cdata" >/dev/null 2>&1 || true
  rm -rf -- "$WORK"
}
trap cleanup EXIT

check() { # check <description> <attendu> <obtenu>
  if [ "$2" = "$3" ]; then echo "  ok   : $1"; else echo "  ECHEC: $1 (attendu « $2 », obtenu « $3 »)"; FAILS=$((FAILS + 1)); fi
}
refused() { # refused <description> <commande...> : la commande doit échouer
  local description="$1"; shift
  if "$@" >/dev/null 2>&1; then echo "  ECHEC: $description (la commande a réussi)"; FAILS=$((FAILS + 1)); else echo "  ok   : $description"; fi
}
sql() { docker exec -e PGPASSWORD=essai "$1" psql -U postgres -d app -h 127.0.0.1 -At -v ON_ERROR_STOP=1 -c "$2"; }
wait_ready() { # wait_ready <conteneur> : attend un serveur qui écoute en TCP (le serveur temporaire d'initdb n'écoute pas)
  local i
  for _ in $(seq 1 90); do
    if docker exec "$1" pg_isready -h 127.0.0.1 -U postgres >/dev/null 2>&1; then return 0; fi
    sleep 1
  done
  docker logs --tail 40 "$1" >&2 || true
  echo "le conteneur $1 n'est jamais prêt" >&2
  exit 1
}

echo "== PITR de bout en bout ($IMAGE)"
docker volume create "$P-adata" >/dev/null
docker volume create "$P-wal" >/dev/null
docker volume create "$P-bdata" >/dev/null
docker volume create "$P-cdata" >/dev/null
# Le volume d'archive appartient au processus PostgreSQL (uid 999) : comme le fera le service d'initialisation du compose.
docker run --rm --user 0 --entrypoint chown -v "$P-wal:/wal" "$IMAGE" 999:999 /wal

echo "-- base A : archivage WAL actif"
docker run -d --name "$P-a" -e POSTGRES_PASSWORD=essai -e POSTGRES_DB=app \
  -v "$P-adata:/var/lib/postgresql/data" -v "$P-wal:/wal" -v "$SCRIPTS/wal-archive.sh:/usr/local/bin/wal-archive.sh:ro" \
  "$IMAGE" -c wal_level=replica -c archive_mode=on -c "archive_command=bash /usr/local/bin/wal-archive.sh %p %f" -c archive_timeout=10 >/dev/null
wait_ready "$P-a"

sql "$P-a" "create table t (n int primary key, lot int not null)" >/dev/null
sql "$P-a" "insert into t select g, 1 from generate_series(1, 100) g" >/dev/null

echo "-- sauvegarde de base (pg_basebackup, tar + gzip, WAL inclus)"
docker exec -e PGPASSWORD=essai "$P-a" pg_basebackup -U postgres -h 127.0.0.1 -D - -F tar -X fetch -c fast | gzip > "$WORK/base.tar.gz"
[ -s "$WORK/base.tar.gz" ] || { echo "la sauvegarde de base est vide" >&2; exit 1; }

sql "$P-a" "insert into t select g, 2 from generate_series(101, 200) g" >/dev/null
sql "$P-a" "select pg_switch_wal()" >/dev/null
sleep 2
T1="$(sql "$P-a" "select to_char(clock_timestamp() at time zone 'UTC', 'YYYY-MM-DD HH24:MI:SS.US') || '+00'")"
sleep 3
sql "$P-a" "insert into t select g, 3 from generate_series(201, 300) g" >/dev/null
# Dernier segment à archiver : celui en cours avant la bascule. On attend que l'archiveur l'ait pris (noms hexadécimaux, même ligne de temps).
LAST="$(sql "$P-a" "select pg_walfile_name(pg_current_wal_insert_lsn())")"
sql "$P-a" "select pg_switch_wal()" >/dev/null
state=""
for _ in $(seq 1 60); do
  state="$(sql "$P-a" "select (last_archived_wal >= '$LAST') || '|' || failed_count from pg_stat_archiver")"
  [ "$state" = "true|0" ] && break
  sleep 1
done
check "le dernier segment est archivé, sans aucun échec d'archivage" "true|0" "$state"
check "le volume d'archive contient des segments" "oui" "$(docker run --rm --entrypoint sh -v "$P-wal:/wal:ro" "$IMAGE" -c 'ls /wal | grep -qE "^[0-9A-F]{24}$" && echo oui || echo non')"
docker stop -t 30 "$P-a" >/dev/null

restore() { # restore <volume> <instant|latest>
  docker run --rm --user 0 --entrypoint bash \
    -v "$SCRIPTS:/scripts:ro" -v "$WORK:/in:ro" -v "$P-wal:/wal:ro" -v "$1:/restore" "$IMAGE" \
    -c "bash /scripts/pitr-restore.sh /in/base.tar.gz /wal /restore \"$2\" && chown -R 999:999 /restore"
}

echo "-- garde-fous du script de restauration"
refused "un instant sans fuseau est refusé" docker run --rm --user 0 --entrypoint bash -v "$SCRIPTS:/scripts:ro" -v "$WORK:/in:ro" -v "$P-wal:/wal:ro" -v "$P-bdata:/restore" "$IMAGE" \
  -c "bash /scripts/pitr-restore.sh /in/base.tar.gz /wal /restore '2027-01-01 12:00:00'"
refused "un texte quelconque est refusé" docker run --rm --user 0 --entrypoint bash -v "$SCRIPTS:/scripts:ro" -v "$WORK:/in:ro" -v "$P-wal:/wal:ro" -v "$P-bdata:/restore" "$IMAGE" \
  -c "bash /scripts/pitr-restore.sh /in/base.tar.gz /wal /restore \"x'; drop table t; --\""

echo "-- reprise jusqu'à T1 = $T1"
restore "$P-bdata" "$T1"
# Un dossier déjà rempli n'est jamais écrasé.
refused "un dossier de données non vide est refusé" docker run --rm --user 0 --entrypoint bash -v "$SCRIPTS:/scripts:ro" -v "$WORK:/in:ro" -v "$P-wal:/wal:ro" -v "$P-bdata:/restore" "$IMAGE" \
  -c "bash /scripts/pitr-restore.sh /in/base.tar.gz /wal /restore latest"
docker run -d --name "$P-b" -e POSTGRES_PASSWORD=essai -v "$P-bdata:/var/lib/postgresql/data" -v "$P-wal:/wal:ro" "$IMAGE" >/dev/null
wait_ready "$P-b"
for _ in $(seq 1 60); do
  [ "$(sql "$P-b" "select pg_is_in_recovery()")" = f ] && break
  sleep 1
done
check "B : la reprise est terminée (promue)" "f" "$(sql "$P-b" "select pg_is_in_recovery()")"
check "B : lots 1 et 2 présents (200 lignes)" "200|200" "$(sql "$P-b" "select count(*) || '|' || coalesce(max(n), 0) from t")"
check "B : lot 3 absent (postérieur à T1)" "0" "$(sql "$P-b" "select count(*) from t where lot = 3")"
check "B : inscriptible après la promotion" "1" "$(sql "$P-b" "with ajout as (insert into t values (9999, 9) returning 1) select count(*) from ajout")"

echo "-- reprise jusqu'au dernier segment (latest)"
restore "$P-cdata" latest
docker run -d --name "$P-c" -e POSTGRES_PASSWORD=essai -v "$P-cdata:/var/lib/postgresql/data" -v "$P-wal:/wal:ro" "$IMAGE" >/dev/null
wait_ready "$P-c"
for _ in $(seq 1 60); do
  [ "$(sql "$P-c" "select pg_is_in_recovery()")" = f ] && break
  sleep 1
done
check "C : les trois lots sont présents (300 lignes)" "300|300" "$(sql "$P-c" "select count(*) || '|' || coalesce(max(n), 0) from t")"

echo
if [ "$FAILS" -eq 0 ]; then echo "PITR : tout est conforme"; else echo "PITR : $FAILS échec(s)"; exit 1; fi
