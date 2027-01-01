# Déclarations et fiche pour les stores : brouillon préparé depuis le code

**Statut** : brouillon de l'équipe technique du 2027-01-01, établi en lisant `docs/schema/001_initial.sql`, `mobile/app.json`, `mobile/package.json`, `mobile/src/config/features.ts` et `docs/legal/`. **Rien n'est soumis.** Ces réponses engagent le propriétaire devant Apple et Google : chacune doit être relue, et comparée aux formulaires et politiques **en vigueur le jour de la soumission** (leurs intitulés changent). Suite de `01-checklist-stores.md` (condition n° 13 de `docs/reviews/cto-1.md`).

Les lignes marquées **À DÉCIDER** attendent le propriétaire ou un juriste.

## 1. Ce que la première version contient, donc ce que la fiche peut promettre

| présent dans l'application | absent ou fermé : ne pas le promettre (fiche, captures, textes d'autorisation) |
| --- | --- |
| compte par e-mail et mot de passe ; profil (nom d'affichage, genre, pays d'origine et de résidence, ville, bio, intention, photos) ; préférences de recherche | **appels audio et vidéo** : `CALLS_ENABLED = false`, aucun moteur média dans l'application. **Décision du propriétaire le 2027-01-01 : financer le prototype sur appareils réels, le lancement attend son résultat** (§ 10 bis, condition n° 14) ; tant qu'il n'a pas réussi, ne pas les promettre |
| découverte, « j'aime », matchs, conversations : texte et images | **messages vocaux et vidéo** : fermés par défaut (`MEDIA_CHAT_AV_ENABLED`, `EXPO_PUBLIC_CHAT_AV_ENABLED`) jusqu'à l'essai avec de vrais fichiers |
| badge « vérifié » par selfie ; signalement, blocage ; suppression du compte (application et web) ; export des données | **connexion avec Google ou Apple** : aucun bouton, aucun paquet (seule la re-confirmation existe pour un compte qui en a déjà un) ; la ligne « proposé en même temps que Google » de `01-checklist-stores.md` ne s'applique donc pas |
| notifications push ; verrouillage par Face ID ou empreinte ; français et anglais | **géolocalisation** : aucune, la ville est saisie à la main ; **analytique, publicité, suivi entre applications** : aucun ; **suivi d'erreurs** dans l'application : aucun |
| Premium (abonnement) et crédits « Conversation » : achats intégrés par RevenueCat (clés non renseignées à ce jour) | modération humaine des messages : **personne n'est désigné** (condition n° 10) : ne pas l'annoncer |

## 2. Inventaire des données

| donnée | champ | visible des autres membres | traitée par | conservation (code actuel) |
| --- | --- | --- | --- | --- |
| e-mail, mot de passe haché | `users.email`, `password` | non | hébergeur, Resend (e-mails du compte) | jusqu'à l'anonymisation, 30 jours après la demande de suppression |
| date de naissance (18 ans minimum, contrôlé par le serveur et la base) | `users.birthdate` | l'âge seulement | hébergeur | réduite à l'année à l'anonymisation |
| nom d'affichage, genre, pays d'origine et de résidence, ville, bio, intention | `profiles` | oui (selon les réglages de confidentialité) | hébergeur | idem |
| genre recherché, tranche d'âge, pays, intentions | `preferences` | non | hébergeur | idem |
| photos de profil et d'envoi | `media`, stockage R2 | oui, après examen | Cloudflare (stockage), hébergeur | supprimées à l'anonymisation |
| selfie de vérification | `verification_requests`, R2 | non | Cloudflare, hébergeur | supprimé dès la décision |
| messages (texte, images) | `messages` | le correspondant | hébergeur, stockage | effacés à l'anonymisation de l'expéditeur |
| signalements, blocages, sanctions, notes de risque | `reports`, `blocks`, `sanctions`, `risk_events` | non | hébergeur | signalements 1 an ; notes de risque effacées à la suppression sauf compte sanctionné |
| jeton de notification, plateforme, version de l'application, empreinte d'appareil | `devices` | non | hébergeur, Apple et Google (acheminement des notifications) | jusqu'à déconnexion ou suppression |
| achats et abonnements | `purchases`, `subscriptions`, `credit_*` | non | RevenueCat, Apple, Google | durée comptable à fixer (juriste) |
| consentements (CGU, confidentialité, données sensibles) | `user_consents` | non | hébergeur | conservés sans adresse IP à la suppression |
| demandes au support | `support_tickets` | non | hébergeur | à fixer |
| journaux du serveur | fichiers `laravel-AAAA-MM-JJ.log` et journaux Docker | non | hébergeur | **14 jours** de fichiers (`LOG_DAILY_DAYS`) et 5 fichiers de 10 Mo par conteneur ; masquage des e-mails et jetons (`RedactSensitiveData`) |

Aucun numéro de téléphone n'est demandé par l'application (la colonne `users.phone` existe côté serveur, sans écran).

## 3. Apple : « App Privacy » (étiquettes)

**Suivi (« Data Used to Track You ») : aucun.** Pas de publicité, pas de courtier de données, pas d'identifiant publicitaire, donc pas de fenêtre de suivi (ATT).

Toutes les données ci-dessous sont **liées à l'identité du membre** et collectées pour **le fonctionnement de l'application** (« App Functionality »), sauf indication.

| catégorie Apple | collectée | détail et remarque |
| --- | --- | --- |
| Contact Info : Email Address | oui | compte |
| Contact Info : Name | oui | nom d'affichage (pseudonyme possible) : déclarer par prudence |
| Contact Info : Phone Number | non | aucun écran |
| Sensitive Info | **oui** | genre et genre recherché (orientation sexuelle déductible), pays d'origine (origine déductible) ; consentement explicite recueilli (`sensitive_data`) ; **À DÉCIDER avec le juriste**, à déclarer sans minimiser |
| Location : Coarse Location | **À DÉCIDER** | ville et pays saisis à la main, jamais relevés sur l'appareil ; Apple vise la position de l'appareil : défendable comme « non collectée », mais la déclarer est la réponse prudente |
| User Content : Photos or Videos | oui | photos de profil et d'envoi, selfie de vérification |
| User Content : Emails or Text Messages | oui | messages entre membres |
| User Content : Audio Data | non à la première version | oui dès l'ouverture des messages vocaux |
| User Content : Customer Support | oui | demandes d'aide |
| User Content : Other User Content | oui | bio, signalements |
| Identifiers : User ID | oui | identifiant de compte |
| Identifiers : Device ID | oui | empreinte d'appareil et jeton de notification |
| Purchases : Purchase History | oui | abonnements et crédits (RevenueCat) |
| Usage Data : Product Interaction | oui | « j'aime », présence (dernière connexion) ; pas d'analytique |
| Diagnostics | non | aucune collecte de plantages tant que le suivi d'erreurs mobile est fermé (`EXPO_PUBLIC_SENTRY_DSN` vide, installé le 2027-01-01). **À passer à oui (Crash Data, non lié à l'identité, pas de suivi) avant d'ouvrir ce suivi** : `docs/runbooks/observabilite.md` |
| Financial Info, Health, Contacts, Browsing et Search History | non | paiement géré par les stores |

## 4. Google Play : « Sécurité des données »

- Données collectées : **oui**. Partagées avec des tiers : **non** (RevenueCat, Cloudflare, Resend, Apple et Google agissent pour notre compte ; Google ne compte pas ces transferts comme un partage).
- Chiffrées en transit : **oui** (HTTPS imposé par Caddy, certificats automatiques : `docs/runbooks/deploiement.md`). Suppression demandable : **oui**, dans l'application et par l'adresse `https://ayelo.fr/account/delete`.
- Politique de confidentialité : `https://ayelo.fr/legal/privacy` (version provisoire : voir § 7).

| catégorie Google | collectée | facultative | finalité |
| --- | --- | --- | --- |
| Informations personnelles : adresse e-mail, nom, identifiants utilisateur | oui | non | fonctionnement, gestion du compte |
| Informations personnelles : orientation sexuelle ou autres informations sensibles | oui | non (la recherche en dépend) | fonctionnement ; consentement explicite |
| Photos et vidéos | oui | non | fonctionnement |
| Messages : messages dans l'application | oui | non | fonctionnement |
| Fichiers audio | non à la première version | | |
| Infos et performances de l'application | non tant que le suivi d'erreurs mobile est fermé ; **oui (journaux de plantage, facultative : non) avant de l'ouvrir** | | diagnostic (`docs/runbooks/observabilite.md`) |
| Activité dans l'application : interactions | oui | non | fonctionnement |
| Infos financières : historique des achats | oui | non | fonctionnement |
| Appareil ou autres identifiants | oui | non | fonctionnement, sécurité |
| Position | **À DÉCIDER** | | même remarque que pour Apple |

**Kit RevenueCat** : il collecte aussi des données sur l'appareil (achats, identifiant d'utilisateur, identifiants d'appareil). Relire sa documentation de confidentialité le jour de la soumission et reporter ses catégories dans les deux formulaires.

## 5. Classement d'âge et public visé

- **Public visé : 18 ans et plus seulement.** Application de rencontres ; pas de programme « famille » (Google) ni de catégorie enfants (Apple).
- Contrôle : date de naissance exigée avant la création du compte, minimum 18 ans vérifié par le serveur et par une contrainte de la base ; un refus est mémorisé (`AgeGate`). Le selfie de vérification est facultatif et ne prouve pas l'âge.
- Réponses aux questionnaires (Apple, puis IARC pour Google) à donner **fidèlement** : contenu généré par les membres avec messagerie : oui ; rencontres : oui ; achats intégrés : oui ; thèmes sexuels ou nudité : aucun contenu fourni par l'application, mais échanges libres entre adultes, **modérés par signalement, blocage et filtre de texte, sans équipe de modération à ce jour** ; violence, jeux d'argent, drogues, médical : non. **Attendu : le classement le plus élevé proposé.** Ne pas chercher à l'abaisser.
- Les contrôles parentaux ne s'appliquent pas : aucun service aux mineurs (`docs/legal/`).

## 6. Autorisations demandées et textes

| autorisation | texte actuel (`mobile/app.json`) | usage réel | décision |
| --- | --- | --- | --- |
| Appareil photo (iOS `NSCameraUsageDescription`, Android `CAMERA`) | « … le selfie de vérification de votre profil » | selfie de vérification ; prise de photo pour le profil et les messages | exact, garder |
| Photothèque (`NSPhotoLibraryUsageDescription`) | « … ajouter à votre profil » | profil et images de messages | préciser « et à vos conversations » |
| **Micro** (`NSMicrophoneUsageDescription`, Android `RECORD_AUDIO`) | « … appels audio et vidéo … messages vocaux » | **aucun usage à la première version** : appels absents, messages vocaux fermés | **Décision du 2027-01-01 : ne pas y toucher maintenant**, les appels étant attendus au lancement. À rouvrir si la première version part sans appels : un texte qui promet des appels inexistants est refusé par les deux stores |
| Notifications (`POST_NOTIFICATIONS`, plugin `expo-notifications`) | texte système | nouveaux messages, matchs | exact, demander au bon moment (après le premier match) |
| Face ID (`expo-local-authentication`, `expo-secure-store`) | « … verrouiller l'application et confirmer les actions sensibles » | verrouillage facultatif | exact |

Permissions Android bloquées : lecture et écriture du stockage, affichage par-dessus les autres applications. Aucune autorisation de localisation, de contacts ni de suivi.

## 7. Adresses demandées par les stores

| champ | adresse |
| --- | --- |
| politique de confidentialité | `https://ayelo.fr/legal/privacy` |
| conditions d'utilisation | `https://ayelo.fr/legal/terms` |
| règles de la communauté | `https://ayelo.fr/legal/community` |
| assistance (adresse web et e-mail) | `https://ayelo.fr/support`, `contact@ayelo.fr` |
| suppression du compte (Google Play l'exige) | `https://ayelo.fr/account/delete` |
| site | `https://ayelo.fr/` |

**Bloquant avant soumission** : les pages légales portent le bandeau « Version provisoire, à valider par un juriste » et des marqueurs `[À COMPLÉTER : ...]` (société, adresse, e-mails, hébergeur : `docs/runbooks/site-public.md`). Les stores refusent une fiche dont la politique est incomplète. Côté application : renseigner `EXPO_PUBLIC_TERMS_URL`, `EXPO_PUBLIC_PRIVACY_URL`, `EXPO_PUBLIC_COMMUNITY_RULES_URL` et `EXPO_PUBLIC_SUPPORT_EMAIL` dans l'environnement EAS « production » (`npm run check:env -- --strict` refuse le build sinon).

## 8. Fiche : brouillons

**Nom** : « Ayelo », **sous réserve de la condition n° 16** (recherche d'antériorité). Catégorie : Rencontres (Apple : Style de vie ; Google : Rencontres).

Français
- Sous-titre (30 caractères au plus) : `Des rencontres sincères`
- Description courte Google (80 au plus) : `Rencontres entre adultes : profils, messages, signalement et blocage.`
- Mots-clés Apple (100 au plus) : `rencontre,amour,célibataire,mariage,amitié,relation sérieuse,profil vérifié`
- Description :
  > Ayelo est une application de rencontres réservée aux adultes (18 ans et plus). Choisissez ce que vous cherchez (mariage, relation durable, flirt, amitié ou simplement faire connaissance), indiquez vos pays d'origine et de résidence, et découvrez des profils qui vous correspondent.
  >
  > • Créez un profil avec vos photos et votre présentation.
  > • Réglez vos critères : genre recherché, âge, pays, intention.
  > • Échangez par messages et par photos une fois le contact établi.
  > • Un badge « vérifié » signale les profils confirmés par selfie.
  > • Vous gardez la main : signalez, bloquez, masquez votre profil, supprimez votre compte à tout moment depuis l'application, et exportez vos données.
  >
  > Ayelo est gratuit. Des achats facultatifs sont proposés : un abonnement Premium et des crédits « Conversation » pour écrire à une personne avec qui vous n'avez pas de match. L'abonnement se renouvelle automatiquement à la fin de chaque période, au même tarif, tant que vous ne l'annulez pas dans les réglages de votre compte App Store ou Google Play au moins 24 heures avant le renouvellement. Vous pouvez restaurer vos achats depuis l'application.
  >
  > Conditions d'utilisation : https://ayelo.fr/legal/terms · Confidentialité : https://ayelo.fr/legal/privacy

English
- Subtitle (30 max): `Meet people who mean it`
- Short description (80 max): `Adult dating: profiles, messages, reporting and blocking.`
- Keywords (100 max): `dating,love,singles,marriage,friendship,serious relationship,verified profile`
- Description: même texte en anglais, même liste, même paragraphe sur l'abonnement (« The subscription renews automatically at the end of each period at the same price unless you cancel it in your App Store or Google Play account settings at least 24 hours before renewal »).

À **ne pas** écrire : « modérée par une équipe », « sécurisé à 100 % », « appels », « messages vocaux », « vidéo », « connexion avec Google ou Apple », toute comparaison avec une autre application, tout chiffre d'utilisateurs. Captures d'écran : seulement de l'application elle-même, avec des profils fictifs (jamais de visages de vraies personnes sans accord écrit).

## 9. Notes pour la revue (champ « App Review Information » et équivalent Google)

- Un **compte de démonstration** avec profil rempli, vérifié, et quelques profils fictifs visibles en découverte, **sans aucune donnée réelle**. La production n'a aucun membre : **À DÉCIDER** comment les créer (comptes de démonstration marqués, retirés après la revue).
- Expliquer : application réservée aux 18 ans et plus ; signalement et blocage à partir du profil et de la conversation ; filtre de texte (insultes, propos haineux, menaces) ; photos placées en file d'examen avant affichage (**À DÉCIDER avant la soumission** : personne n'est désigné pour les examiner, condition n° 10) ; suppression du compte dans Réglages ; restauration des achats sur l'écran Premium ; contact `contact@ayelo.fr`.
- Achats : produits `premium_1m`, `premium_3m`, `premium_12m`, `conversation_1`, `conversation_5`, `conversation_10` à créer dans les deux consoles et à tester en bac à sable (TestFlight, test interne) avant la revue.

## 10 bis. Si les appels entrent dans la première version (décision du 2027-01-01)

Le prototype D0 (`specs/008-calls/tasks.md`, T004) doit d'abord réussir sur iPhone et Android réels : appel entrant application fermée (CallKit, ConnectionService), reprise après coupure, réseau dégradé. Ce qui change alors dans les déclarations, **à confirmer pendant le prototype** (les noms exacts viennent des bibliothèques retenues et des consoles) :

- **Autorisations** : micro et caméra deviennent exacts (texte actuel du micro conservé) ; Android : autorisations d'appel et de service au premier plan (téléphonie, micro, caméra), et probablement l'affichage plein écran d'un appel entrant, **soumis à une déclaration propre dans la console Google Play**.
- **iOS** : capacités d'arrière-plan « voix sur IP » et « audio », à justifier auprès de la revue ; notifications VoIP (PushKit) et leur certificat.
- **Étiquettes Apple et sécurité des données Google** : les flux audio et vidéo d'un appel transitent par LiveKit Cloud et ne sont **pas enregistrés** ; à déclarer comme données collectées en transit selon les définitions des formulaires du jour (Audio Data, vidéo), sans stockage. Le fournisseur devient un sous-traitant de plus (transferts hors UE, région non choisie : juriste).
- **Fiche** : ne mentionner les appels qu'après le prototype réussi et la revue interne ; durée maximale 20 minutes, appels entre matchs seulement (décision E2 de `docs/DECISIONS-PROPRIETAIRE.md`).
- **Prérequis du prototype** : compte LiveKit Cloud, compte Apple Developer (signature sur iPhone réel, notifications VoIP), compte EAS et build de développement, projet Firebase (notifications Android), un iPhone et un Android réels. Ils recoupent les comptes de la condition n° 13.

## 10. Ce qui reste, dans l'ordre

1. **Propriétaire** : entité juridique ; compte Apple Developer (99 $/an ; numéro D-U-N-S si société) ; compte Google Play ; statut de professionnel au titre du DSA ; coordonnées bancaires et fiscales pour les achats ; condition n° 16 (nom).
2. **Juriste** : pages légales complétées (société, adresse, hébergeur) ; réponses du § 3 et du § 4 sur les données sensibles et la ville ; durées de conservation ; mention du score de risque et du filtre automatique.
3. **Technique, après vos décisions** : micro (§ 6), textes d'autorisation, `EXPO_PUBLIC_*` de production, clés RevenueCat, comptes de démonstration, captures d'écran.
4. **Essais** : build sur iPhone et Android réels (condition n° 6) ; test fermé de 12 testeurs pendant 14 jours consécutifs (compte Google personnel neuf) ; TestFlight.
