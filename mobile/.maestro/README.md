# Parcours Maestro (bout en bout sur émulateur)

**Statut (2027-01-01) : écrits, JAMAIS exécutés.** Aucun émulateur ni simulateur sur le poste de développement. Ce qui est vérifié : le YAML est valide et chaque identifiant de test (`id:`) existe dans le code (`mobile/__tests__/maestroFlows.test.ts`, en CI). Ce qui ne l'est pas : que les parcours passent, l'enchaînement, les délais, les libellés (deux assertions lisent un texte affiché).

Gate G4 de `docs/13-TEST-STRATEGY.md` : **non franchi** tant qu'ils n'ont pas tourné sur un appareil.

| fichier | parcours (`docs/13-TEST-STRATEGY.md`) | remarque |
| --- | --- | --- |
| `01-inscription-age.yaml` | 1 (début) | contrôle d'âge : date impossible, mineur refusé, date valable. L'inscription complète exige le lien reçu par e-mail : hors de portée de Maestro seul |
| `02-decouverte-message.yaml` | 2 (fin) | la pile s'affiche, premier message dans la conversation de démonstration. Le like réciproque exige deux comptes connectés ensemble : non couvert |
| `03-message-hors-ligne.yaml` | 3 | mode avion (Android), un seul exemplaire du message après reconnexion |
| `04-blocage.yaml` | 4 | **destructif** : change le jeu de démonstration |
| `05-signalement.yaml` | 5 | ajoute une ligne à la file de modération |
| `06-suppression-compte.yaml` | 8 | **destructif**, compte jetable seulement |
| `_connexion.yaml` | sous-parcours | connexion par `EMAIL` et `PASSWORD` |

Non écrits : 6 et 7 (achats Premium et restauration : exigent les comptes de test des stores et RevenueCat), 9 (appels : hors de la première version tant que le prototype D0 n'a pas réussi).

## Lancer

Prérequis : [Maestro](https://maestro.mobile.dev) (CLI, Java 17), un émulateur Android (ou un simulateur iOS) avec l'application de développement installée (`com.hco.ayelo`), et le backend local avec le jeu de démonstration (`scripts/dev-preview.ps1`, membre `apercu@example.test`, son mot de passe est dans `%TEMP%\ayelo-preview\preview-password.txt`). Sur Android, l'application joint le serveur local par `http://10.0.2.2:8000` (`EXPO_PUBLIC_API_URL` à la construction).

```bash
cd mobile
# série par défaut (1, 2, 3, 5) : les parcours « destructif » sont exclus
maestro test -e EMAIL=apercu@example.test -e PASSWORD="$(cat "$TEMP/ayelo-preview/preview-password.txt")" -e PEER=Karim .maestro
# un parcours destructif, explicitement
maestro test -e EMAIL=... -e PASSWORD=... .maestro/04-blocage.yaml
maestro test -e DELETE_EMAIL=jetable@example.test -e DELETE_PASSWORD=... .maestro/06-suppression-compte.yaml
```

Aucun mot de passe ni adresse réelle dans les fichiers : tout passe par `-e`.

## Quand un parcours casse

Un `id:` renommé dans le code est repéré par `maestroFlows.test.ts`. Un libellé changé (assertions `assertVisible: "…"`) ne l'est pas : relancer le parcours. Captures et journaux : `maestro test --format junit --output rapport.xml`, dossier `~/.maestro/tests/`.
