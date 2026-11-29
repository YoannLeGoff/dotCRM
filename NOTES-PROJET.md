# dotCRM : notes de projet

*Rédigé le 28/11/2026. Mis à jour le 28/11/2026 : la v1 (contacts, listes, import/export CSV) est codée, mais pas encore testée faute de PHP en local. Interface légère et responsive en place.*

## Objectif

Un CRM simple, hébergé sur un espace PHP, qui stocke ses données en NoSQL. L'envoi de campagnes email viendra dans une version ultérieure.

## Constats sur l'environnement

| Élément | État |
|---|---|
| Dépôt git | GitHub `YoannLeGoff/glowingCRM` |
| PHP sur le Mac | Pas installé |
| Composer | Pas installé |
| Homebrew / Docker | Pas installés |

Ce que ça implique : on ne peut pas tester en local tant que PHP n'est pas installé. Deux solutions : installer Homebrew puis `brew install php` (le serveur de test se lance avec `php -S localhost:8000`), ou tester directement sur l'hébergement.

## Décisions prises

### Hébergement : mutualisé (type OVH, o2switch)
- PHP 8, sans accès root, Apache avec `.htaccess`.
- Pas d'extension MongoDB en général, et Composer n'est pas toujours disponible.
- Le CRM doit donc tourner **sans dépendances** : du PHP pur, déposé par FTP.

### Stockage : NoSQL en fichiers JSON
Options étudiées :

| Option | Pour | Contre | Choix |
|---|---|---|---|
| **Fichiers JSON** | Marche partout, aucune installation, facile à sauvegarder (copier le dossier) | Moins rapide au-delà de quelques dizaines de milliers de contacts, recherches simples seulement | ✅ Retenu |
| MongoDB Atlas | Vraie base NoSQL, offre gratuite | Demande l'extension `mongodb` et Composer, rarement présents en mutualisé | ❌ |
| SQLite | Inclus dans PHP, robuste, recherches puissantes | Ce n'est pas du NoSQL | ❌ (solution de repli possible) |

Précautions pour les fichiers JSON :
- Verrouiller le fichier (`flock`) pendant les écritures, pour éviter de perdre des données si deux requêtes arrivent en même temps.
- Écriture atomique : écrire dans un fichier temporaire puis le renommer, pour ne jamais laisser un fichier à moitié écrit.
- Dossier `data/` inaccessible depuis le web (`.htaccess` avec `Require all denied`), ou placé hors de la racine web si l'hébergeur le permet.
- Ajouter des sauvegardes régulières du dossier `data/`.

### Périmètre de la version 1 : contacts + tags/listes
- Ajouter, modifier, supprimer et rechercher des contacts.
- Classer les contacts par listes et par tags.
- Import et export CSV.

**Plus tard :** création et envoi de campagnes email, statistiques (ouvertures, clics), suivi commercial (notes, statut prospect/client).

### Interface
- Très légère, inspirée de faltazi.com et ekovore.com : fond blanc, gris, filets fins, titres fins, logo « CRM » condensé en capitales.
- Responsive : téléphone, tablette, ordinateur.
- Maquette de référence : https://claude.ai/artifact/ShkmjJ5ghGXBsZuem58ZoH
- Règles détaillées dans `claude.md`.

## Architecture (codée)

```
glowingCRM/
├── index.php            # point d'entrée unique (routeur ?page=...)
├── setup.php            # 1er lancement : crée l'admin et config.php
├── config.php           # généré, jamais versionné (mot de passe hashé)
├── .htaccess
├── src/
│   ├── JsonStore.php    # mini base NoSQL : lecture, écriture verrouillée, recherche
│   ├── Auth.php         # session, connexion, jeton CSRF
│   ├── CsvImport.php    # import CSV en une seule écriture
│   └── helpers.php      # échappement HTML, redirections, validation
├── views/               # gabarits HTML (contacts, listes, import, connexion)
├── assets/              # CSS / JS
└── data/                # données JSON (protégé)
    ├── .htaccess        # Require all denied
    ├── contacts.json
    └── lists.json
```

### Modèle de données

**Contact**
```json
{
  "id": "c_6f1a...",
  "email": "jean@exemple.fr",
  "first_name": "Jean",
  "last_name": "Dupont",
  "phone": "",
  "company": "",
  "tags": ["salon-2026"],
  "list_ids": ["l_3b2c..."],
  "created_at": "2026-11-28T18:00:00+01:00",
  "updated_at": "2026-11-28T18:00:00+01:00"
}
```

**Liste**
```json
{ "id": "l_3b2c...", "name": "Newsletter", "description": "" }
```

### Sécurité, même pour un CRM simple
- Un compte administrateur, avec un mot de passe stocké via `password_hash()`.
- Jeton CSRF sur tous les formulaires.
- Échappement systématique des données affichées (`htmlspecialchars`).
- Emails validés avec `filter_var(..., FILTER_VALIDATE_EMAIL)`, et pas de doublons d'email.
- Toute future clé d'API uniquement dans `config.php`, jamais dans le code versionné ni dans le navigateur.

## Prochaines étapes
1. ~~`git init`~~ : fait, dépôt GitHub `YoannLeGoff/glowingCRM`.
2. Installer PHP en local (`brew install php`, puis `php -S localhost:8000`) ou tester sur l'hébergement.
3. ~~Construire la v1~~ : fait (`JsonStore`, setup, connexion, contacts, listes, import/export CSV).
4. ~~Interface légère et responsive~~ : faite, à vérifier sur téléphone une fois PHP installé.
5. Tester la v1 de bout en bout, puis déposer sur l'hébergement par FTP.
6. Mettre en place une sauvegarde régulière du dossier `data/`.
7. Version 2 : campagnes email.
