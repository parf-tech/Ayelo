# Filtre de texte (fr / en) : messages, biographie, nom d'affichage

Exigence FR-I-10 et règle des stores sur les contenus générés par les membres (Apple 1.2, Google UGC). Code : `App\Services\TextFilter`, listes : `backend/config/text_filter.php`, essais : `backend/tests/Feature/TextFilterTest.php`.

## Ce qu'il fait

| cas | action | où |
| --- | --- | --- |
| insultes, propos haineux, menaces (liste fr / en) | **refus** : 422 `content_not_allowed`, rien n'est enregistré, diffusé ni notifié ; le membre reformule | message texte, biographie, nom d'affichage |
| âge de moins de 18 ans évoqué (« j'ai 16 ans ») | **note** de risque forte (20), sans bloquer | idem |
| sollicitation sexuelle tarifée (« escort », « massage sensuel »...) | note (10) | idem |
| coordonnées hors application (téléphone, WhatsApp, Telegram, e-mail) | note faible (3) | idem |
| lien externe | note faible (2) | idem |
| demande d'argent | conseil affiché + note (5), comportement inchangé (`MessageSafety`) | messages |

Une note = une ligne dans `risk_events` (signal, poids, surface : `message`, `bio` ou `display_name`) et une hausse de `users.risk_score` (plafonné à 100). **Jamais le texte.** Au plus une note par signal, par membre et par jour. Elles se lisent dans la fiche du membre, côté administration : **aucune alerte, aucun traitement automatique, personne ne les relit aujourd'hui** (condition n° 10 des conditions de lancement : modération humaine non décidée).

Contournements gérés : majuscules, accents, lettres répétées (« connaaard »), lettres séparées (« c.o.n.n.a.r.d »), chiffres et symboles à la place des lettres (« sal0pe »). Les mots ne sont reconnus qu'entiers (« computer » ne contient pas « pute »). Un message déjà enregistré n'est jamais retouché.

## Modifier la liste

Éditer `backend/config/text_filter.php`, puis déployer (`infra/scripts/deploy.sh`). Les termes s'écrivent en minuscules, sans accent ; un espace vaut « un ou plusieurs espaces ». **Éviter les mots courants dans une autre langue** : « retard » est une insulte en anglais mais un mot ordinaire en français, il n'est donc pas dans la liste. Un refus à tort bloque un membre : ajouter chaque terme avec un cas dans `TextFilterTest`.

Un membre refusé à tort : retirer le terme de la liste et déployer. Il n'existe pas de liste blanche par membre.

## Limites

- La liste de départ a été écrite **sans relecture de modérateur** : elle ne couvre ni l'argot local, ni les langues africaines, ni tous les contournements (lettres remplacées par `*`, mots collés, homoglyphes). À compléter avec les signalements réels et à **faire relire avant l'ouverture au public**.
- Elle ne comprend pas le sens : une insulte reformulée passe, une citation d'insulte est refusée.
- Les notes de risque ne déclenchent rien ; elles ne servent qu'à la relecture humaine.
- Pas de filtre sur les images (modération humaine, ADR 005), ni sur le texte des signalements et du support.
- Application mobile : un message refusé disparaît de la conversation, son texte revient dans le champ de saisie avec l'explication ; la biographie et le nom refusés affichent la même explication.

## À faire valider

Par un juriste : la politique de confidentialité (`docs/legal/02-politique-confidentialite.md`) ne mentionne ni le filtrage automatique des textes, ni le score de risque (déjà alimenté par les signalements et les remboursements). Durée de conservation des notes : effacées à la suppression du compte, **sauf si le compte a été sanctionné** (`AccountDeletion`).

## Retour arrière

Vider les listes `blocked` et `signals` de `config/text_filter.php` puis déployer : plus aucun refus ni note.
