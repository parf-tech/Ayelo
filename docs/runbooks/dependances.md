# Dépendances : avis de sécurité et contrôles de la CI

Une CI verte aujourd'hui peut devenir rouge demain sans qu'aucune ligne ait changé : un avis de sécurité publié sur un paquet déjà installé fait échouer l'audit. C'est arrivé le 2026-11-25 (5 paquets) et le 2026-12-31 (31 paquets du serveur, une critique et 5 « high » du mobile).

## Les contrôles

| côté | contrôle | où | bloque à partir de |
| --- | --- | --- | --- |
| serveur | `composer audit` | job `pest` de `.github/workflows/backend.yml` | tout avis, sauf `config.audit.ignore` de `backend/composer.json` (identifiant et raison) |
| mobile | `npm run audit:gate` (`mobile/scripts/auditGate.js`) | job `checks` de `.github/workflows/mobile.yml` | `high`, sauf exceptions nommées |

## Quand la CI devient rouge sur un avis

1. **Serveur** : `composer audit --locked` liste les paquets. Mettre à jour ceux-là et leurs dépendances, sans changer de version majeure : `composer update <paquets> --with-all-dependencies`. Filament est épinglé exactement dans `composer.json` : changer la version à la main. Lancer toute la suite Pest, Larastan, et comparer `docs/openapi.json` à `php artisan scramble:export`.
2. **Mobile** : `npm audit fix --package-lock-only` (correctifs de même version majeure), puis `npm ci` et tout le contrôle (jetons, types, lint, Jest avec couverture, `expo export`). Un paquet peut être rétrogradé par l'outil : lire le diff du fichier de verrouillage.
3. Un avis **sans correctif** (ou dont le correctif change de version majeure) s'accepte seulement dans `mobile/audit-exceptions.json` : identifiant de l'avis, raison (le chemin de code concerné est-il utilisé ?), **date de révision** (deux mois au plus). À la date, le contrôle échoue tant que l'exception n'est pas réexaminée ou retirée. Un nouvel avis sur le même paquet n'est jamais accepté.
4. Déployer le serveur dès que le correctif est fusionné : la production fait tourner ce que `composer.lock` décrit.

## Exceptions en vigueur (revue due le 2027-02-28)

| avis | paquet | pourquoi c'est accepté |
| --- | --- | --- |
| PKSA-ksz1-8djv-qfc9 (GHSA-2fvc-2hc6-3v92), serveur | openspout/openspout 4.33.2 | temps quadratique à la LECTURE d'un fichier XLSX ; l'application n'importe aucun fichier (Filament n'emploie openspout que pour écrire des exports) ; filament/actions exige `^4.23` et aucune 4.x corrigée n'existe encore (la 5.21 l'est). Publié le 2026-12-31 |
| GHSA-42h4-gpjh-8xhf | domutils (via react-native-svg > css-select) | charge excessive sur un document très imbriqué ; ne concerne que `SvgCss` et `SvgXml`, que l'application n'utilise pas (formes de base de ses icônes seulement) |
| GHSA-67qx-9g9r-35qr | domutils | `getFeed()` (flux RSS), jamais appelé |

À la révision : pour openspout, une 4.x corrigée ou un Filament qui accepte la 5.x ; pour domutils, chercher une version de `react-native-svg` qui dépend de `css-select` 6 ou 7 (et donc de `domutils` 4.1.2 ou plus) ; sinon refaire le raisonnement ci-dessus.

## Dependabot

Dependabot ouvre des PR de versions majeures (PHP 8.6, PostgreSQL 18 et 19, Caddy, Filament 5, TypeScript 7, ESLint 10...). Elles ne se fusionnent pas sans essai : chacune touche l'image de production, le schéma ou les outils. Les PR de groupes « minor-patch » se traitent comme une mise à jour de sécurité (suite complète, puis déploiement).
