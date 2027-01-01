# Queue de latence sous charge : ce que PHP-FPM montre (2027-01-01)

Suite de `profil-2026-11-27.md` (« Ce qui n'est pas établi » : la cause des requêtes lentes sous charge). Banc `infra/perf/run.sh` sur le serveur de production (copie jetable sous `/tmp`, supprimée ensuite avec les images `grafana/k6` et `adobe/s3mock`), code `a0beede`, 200 000 profils, 500 acteurs, application 4 processeurs, base 2, `DB_PERSISTENT=true`, sans dépôt d'image, aucun membre en production pendant les passages.

## Nouveaux instruments

- **Page d'état de PHP-FPM** lue chaque seconde pendant chaque palier (`fpm_sampler` dans `run.sh`, page activée **dans le banc seulement** par `infra/perf/fpm-status.conf` ; rien ne change dans l'image de production) : processus actifs, **file d'attente devant FPM**, « max children reached ». Résumé : `resume_fpm.py`.
- **Limitation du processeur** du conteneur avant et après chaque palier (`nr_throttled` du cgroup).
- **Comparaison alternée de deux réglages du pool** sur les mêmes données (`PERF_FPM_AB="<départ> <libres min> <libres max>"`, ordre A B A B, FPM rechargé entre deux paliers) : `resume_fpm_ab.py`, `comparaison-fpm.txt`.

## Premier passage : un seul réglage (celui de production), paliers de 60 s

| échelle | req/s | médiane | p95 | processus actifs (max sur 24) | file devant FPM (max) | % des secondes avec une file | « max children reached » | périodes limitées par le plafond de processeurs |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| 0,25 | 16 | 108 ms | 365 ms | 11 | 21 | 2 % | 0 | 22 sur 2 223 (1 %) |
| 0,5 | 29 | 92 ms | 300 ms | 20 | 38 | 4 % | 0 | 33 sur 2 331 (1,4 %) |

**Le pool n'est jamais saturé** (aucun relevé proche de 24 actifs, aucun « max children reached »), mais **la file d'attente devant FPM n'est pas vide** pendant 2 à 4 % des secondes, avec des pointes de 21 et 38 requêtes. Hypothèse tirée de là : FPM (`pm = dynamic`, 6 au départ, 4 à 10 libres) lance ses nouveaux processus trop lentement face à une rafale.

## Second passage : comparaison alternée A (production) et B (pool plus chaud : 12 au départ, 10 à 18 libres), paliers de 45 s, deux passages chacun

| échelle | variante | médiane | p95 | p95 de chaque passage | file max (médiane des passages) | % des secondes avec file |
| --- | --- | --- | --- | --- | --- | --- |
| 0,25 (16 req/s) | A | 99 ms | 260 ms | 254, 267 | 1 | 1,7 % |
| 0,25 | B | 95 ms | 236 ms | 264, 207 | 1 | 0,3 % |
| 0,5 (29 req/s) | A | 92 ms | 257 ms | 261, 253 | 8 | 2,8 % |
| 0,5 | B | 105 ms | 375 ms | 454, 296 | 19 | 3,6 % |

Relevés FPM du second passage : à 0,5, **un seul palier a saturé le pool** (B, deuxième : 24 actifs sur 24, « max children reached » = 1, file de 36) et c'est aussi celui où le plafond de processeurs a le plus limité l'application (50 périodes sur 1 770, 2,3 s). Les trois autres paliers à 0,5 : file de 2 à 10.

## Lecture

1. **Le pool plus chaud n'améliore rien** : égal à 16 req/s, plutôt moins bon à 29 req/s (p95 375 contre 257 ms). **Hypothèse « FPM lance ses processus trop lentement » : non confirmée. Aucun réglage de FPM n'est modifié.**
2. **Le bruit de la machine est plus grand que l'écart entre les réglages** : pour le même réglage, le p95 va de 207 à 264 ms à 16 req/s et de 296 à 454 ms à 29 req/s. Le même code (A) donne ici un p95 de 260 ms à 16 req/s, contre 612 à 652 ms le 2026-11-27 (`profil-2026-11-27.md`) : ces passages ne se comparent pas (machine partagée, ±50 %).
3. **Objectif « p95 sous 300 ms »** : sur les **six passages du réglage de production** (deux du premier banc, quatre du second), **cinq** sont sous 300 ms (16 et 29 req/s) ; le sixième, le premier à 16 req/s, est à 365 ms. Tenu en médiane, **non tenu de façon fiable** (le p95 du même code varie du simple au double d'un passage à l'autre).
4. **Cause de la queue : établie en partie seulement.** Ce qui est mesuré : la queue correspond à de courtes files devant FPM (2 à 4 % des secondes) et à une limitation du processeur par le plafond du conteneur (1 à 3 % des périodes) ; ce n'est **ni** un pool de processus trop petit **ni** un lancement trop lent de processus. Ce qui n'est pas établi : si la file est la cause ou la conséquence d'un ralentissement ponctuel (processeur partagé avec k6 et la base sur 6 cœurs, requête de découverte la plus coûteuse). Une mesure de plus n'aidera pas tant que la machine de banc varie de ±50 % : il faudrait un serveur de banc dédié.

## Suite

- Réglages de production **inchangés**.
- Si le p95 redevient un enjeu avec de vrais membres : mesurer sur une machine dédiée au banc, avec plus de passages ; pistes restantes de `profil-2026-11-27.md` (connexions Redis neuves à chaque requête, `set search_path` rejoué, amorçage du panneau d'administration, dates Carbon, requête de découverte).
