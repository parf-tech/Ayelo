# Archivage WAL et restauration à un instant donné (PITR)

**Statut (2027-01-01) : le mécanisme est prouvé sur le serveur, il n'est PAS activé en production.** Tant qu'il ne l'est pas, la sauvegarde reste la sauvegarde logique quotidienne (`backup.sh` : au pire 24 h de données perdues).

## Ce qui est fait et essayé

| élément | fichier | essai |
| --- | --- | --- |
| Commande d'archivage (copie atomique d'un segment terminé, refus d'écraser un segment différent) | `infra/scripts/wal-archive.sh` | `tests/pitr_e2e_test.sh` |
| Préparation d'un dossier de données qui rejoue l'archive jusqu'à un instant (ou jusqu'au dernier segment) | `infra/scripts/pitr-restore.sh` | idem |
| Essai de bout en bout avec l'image PostgreSQL **épinglée du compose** : archivage, sauvegarde de base (`pg_basebackup`), trois lots de données séparés par un instant connu, arrêt, reprise jusqu'à cet instant (le lot postérieur est absent), reprise jusqu'au bout (tout est là), base promue et inscriptible, garde-fous du script | `infra/scripts/tests/pitr_e2e_test.sh` | exécuté le 2027-01-01 sur le serveur, dans des conteneurs et volumes jetables `pitr-e2e-*` (supprimés) : **10 contrôles conformes** (un premier passage avait échoué sur une assertion de l'essai lui-même, corrigée, pas sur la restauration) ; ajouté au job `infra` de la CI, première exécution à venir |

L'essai a aussi montré qu'il faut une sauvegarde de base **avec les segments** (`-X fetch`) et que le volume d'archive doit appartenir au processus PostgreSQL (uid 999 dans l'image officielle).

## Ce qui n'est PAS fait (à faire avant d'activer)

1. **Branchement dans `docker-compose.prod.yml`** : PostgreSQL avec `archive_mode=on` et `archive_command=bash /usr/local/bin/wal-archive.sh %p %f`, le script monté en lecture seule, un volume `wal-archive` dont un service d'initialisation donne la propriété à l'uid 999 (`postgres` ne démarre pas tant qu'il n'a pas fini). **Changer `archive_mode` exige un redémarrage de PostgreSQL** (une coupure de quelques secondes) ; modifier la commande du service `postgres` recrée aussi le conteneur : c'est pourquoi rien n'est branché tant que l'activation n'est pas décidée.
2. **Envoi chiffré vers le bucket** : un service qui lit le volume `wal-archive`, chiffre chaque segment avec la clé publique GPG des sauvegardes (`sauvegardes-chiffrement.md`), l'envoie vers R2 sous un préfixe `wal/`, **vérifie** l'objet puis seulement alors supprime le segment local. Tant que rien ne sort du serveur, l'archive est sur le même disque que la base : elle ne protège ni d'une perte du disque ni d'une perte du serveur.
3. **Sauvegarde de base périodique** (hebdomadaire) chiffrée et envoyée de la même façon, avec rétention (garder 4 bases, supprimer les segments antérieures à la plus ancienne).
4. **Surveillance** : alerte si le plus ancien segment non envoyé a plus de 15 minutes, si `pg_stat_archiver.failed_count` monte, ou si le volume d'archive dépasse 70 % (un envoi arrêté **remplit le disque** : c'est le risque principal de l'archivage).
5. **Exercice de restauration à un instant donné sur les vraies données** avec procès-verbal (comme `restauration.md`), une fois 1 à 4 en place.

## Restaurer à un instant donné (avec l'archive en main)

Sur une machine jetable, jamais sur la base en service :

```bash
# sauvegarde de base (base.tar.gz), dossier de segments (wal/) et instant voulu, AVEC fuseau
bash infra/scripts/pitr-restore.sh base.tar.gz wal/ donnees/ "2027-01-01 14:07:23+00"     # ou « latest »
chown -R 999:999 donnees/
docker run -d --name reprise -e POSTGRES_PASSWORD=... -v "$PWD/donnees:/var/lib/postgresql/data" -v "$PWD/wal:/wal:ro" postgres:16@sha256:...   # image du compose
# la reprise rejoue l'archive, puis PROMEUT la base : attendre pg_is_in_recovery() = false, puis contrôler les tables clés
```

Le script refuse un instant sans fuseau, un dossier de données non vide et un chemin d'archive douteux ; il ne supprime rien. Choisir l'instant **juste avant** l'incident (erreur humaine, suppression, bogue) en lisant les journaux.

## Lancer l'essai

```bash
bash infra/scripts/tests/pitr_e2e_test.sh     # exige Docker ; sans Docker : « SKIP », sortie 0 ; environ 1 minute 30
```
