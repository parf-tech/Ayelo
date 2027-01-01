#!/usr/bin/env bash
# archive_command de PostgreSQL : copie un segment WAL terminé vers WAL_ARCHIVE_DIR (volume partagé), de façon atomique et durable.
#   postgresql.conf : archive_mode = on ; archive_command = 'bash /usr/local/bin/wal-archive.sh %p %f'
#   (« bash » devant : les scripts du dépôt sont enregistrés sans bit d'exécution, comme deploy.sh ; sans lui, « Permission denied » et aucun segment archivé)
# Contrat de PostgreSQL : code 0 seulement si le segment est archivé pour de bon (sinon il le garde et réessaie). Donc :
#   - copie dans un fichier temporaire du même dossier, vidage sur disque, puis renommage (jamais de segment à moitié écrit) ;
#   - un segment déjà archivé avec le MÊME contenu est un succès (PostgreSQL peut rejouer la commande) ;
#   - un segment de même nom mais de contenu DIFFÉRENT est un échec : on n'écrase jamais l'archive.
# Le chiffrement et l'envoi vers le bucket sont un autre maillon (le conteneur de sauvegarde lit ce dossier) : ici, rien ne sort du serveur.
#
# STATUT : écrit le 2027-01-01 ; essayé par infra/scripts/tests/pitr_e2e_test.sh (restauration à un instant donné), PAS activé en production.
set -euo pipefail

[ "$#" -eq 2 ] || { echo "usage : $0 <chemin du segment (%p)> <nom du segment (%f)>" >&2; exit 2; }
src="$1"
name="$2"
dir="${WAL_ARCHIVE_DIR:-/wal}"

# Noms produits par PostgreSQL : segments (24 hexadécimaux), .history, .partial, .backup. Rien d'autre, jamais de « / ».
case "$name" in
  '' | *[!0-9A-Za-z._]* | .*) echo "nom de segment refusé : $name" >&2; exit 2 ;;
esac
[ -f "$src" ] || { echo "segment introuvable : $src" >&2; exit 1; }
[ -d "$dir" ] && [ -w "$dir" ] || { echo "dossier d'archive absent ou non inscriptible : $dir" >&2; exit 1; }

dest="$dir/$name"
if [ -e "$dest" ]; then
  if cmp -s -- "$src" "$dest"; then exit 0; fi
  echo "segment $name déjà archivé avec un autre contenu : refus d'écraser" >&2
  exit 1
fi

tmp="$dir/.$name.tmp.$$"
trap 'rm -f -- "$tmp"' EXIT
cp -- "$src" "$tmp"
sync -- "$tmp"
mv -- "$tmp" "$dest"
sync -- "$dir"
