# Tâches 011 : Préparation du lancement

## Que l'équipe peut faire seule
- [x] T001 Revue de sécurité du code → `docs/reviews/code-security-1.md` (0 critique, 9 hauts, 9 moyens, 12 bas)
- [~] T002 Corriger les constats hauts : 7 corrigés, 2 atténués, 24 tests (`SecurityHardeningTest`, suite de 158 tests verte, CI verte) ; **relecture de contrôle à faire**
- [~] T003 `infra/docker-compose.prod.yml`, `infra/php/Dockerfile`, `infra/caddy/Caddyfile`, `infra/scripts/{backup,restore}.sh`, `docs/runbooks/restauration.md` : déployés en production ; sauvegarde restaurée à l'essai le 2026-11-25 (procès-verbal à signer)
- [x] T004 Contrat OpenAPI généré depuis le code (`docs/openapi.json`, 67 opérations, outil dedoc/scramble, vérifié à jour par la CI) + types TypeScript générés (`mobile/src/api/openapi.d.ts`, script `npm run api:types`). Les types manuscrits du client mobile ne sont pas encore remplacés (spec 010 T090)
- [~] T005 Parcours Maestro (inscription, match, message, blocage, signalement, suppression) : écrits le 2027-01-01 (`mobile/.maestro/`), jamais exécutés ; inscription complète et like réciproque non couverts (deux comptes, lien e-mail)
- [x] T006 Test de concurrence réelle pour les matchs et l'ouverture de conversation — fait le 2027-01-01 (`backend/tests/Concurrency/`, 5 scénarios, 12 tours chacun sauf le plafond) ; **défaut trouvé et corrigé** : interblocage PostgreSQL à l'ouverture simultanée d'une même paire (`for update` remplacé par `for no key update` dans `ConversationController::store`)
- [x] T007 Présence calculée côté serveur : **faite** (voir 004 T009) ; filtre de texte fr/en **fait** (`docs/runbooks/filtre-texte.md`, liste de départ à faire relire ; un prestataire de modération, ADR 005, pourra le compléter)
- [~] T008 Brouillons juridiques étiquetés « brouillon » dans `docs/legal/` (CGU, confidentialité, règles de la communauté, matrice marché × obligation) : **à faire valider par un juriste**
- [~] T009 Liste de contrôle des stores `docs/release/01-checklist-stores.md` : rédigée, à comparer aux politiques officielles le jour de la soumission

## Dépend du propriétaire ou d'un tiers
- [ ] T020 Accords écrits : budget, serveur, domaine
- [ ] T021 Entité juridique, comptes Apple Developer et Google Play, 12 testeurs Google
- [ ] T022 Clés et comptes : RevenueCat, FCM, R2, Google / Apple OAuth, LiveKit
- [ ] T023 Validation juridique de la matrice et des textes
- [ ] T024 Budget et recrutement de la modération humaine
- [ ] T025 Recherche d'antériorité professionnelle du nom, domaines
- [ ] T026 Prototype D0 sur iPhone et Android réels
- [ ] T027 Déploiement réel, sauvegarde restaurée, supervision (G5)
- [ ] T028 Soumission aux stores et décision de lancement (G6, G7)
