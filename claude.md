# dotCRM (glowingCRM)

CRM simple en PHP 8 pur pour un hébergement mutualisé (Apache + .htaccess), sans Composer ni extension.
Voir NOTES-PROJET.md pour les décisions et le modèle de données.

## Règles
- Aucune dépendance : pas de Composer, pas d'extension hors PHP standard (mbstring, json, curl).
- Données dans `data/*.json` via `JsonStore` uniquement. Traitements en masse : `JsonStore::mutate()` (une seule écriture).
- Tout formulaire POST porte le jeton CSRF (`Auth::csrf()` / `Auth::verify_csrf()`).
- Toute donnée affichée passe par `h()`. Toute cellule exportée en CSV passe par `csv_safe()`.
- Emails : `normalize_email()` + `validate_email()`, unicité par email.
- `config.php` (généré par setup.php) et `data/` ne sont jamais versionnés.
- Interface et messages en français, avec les accents.
- Le produit s'appelle « dotCRM ». Aucun outil d'emailing tiers n'est cité dans le code ni dans l'interface tant que l'intégration n'est pas décidée.
- Toute évolution d'interface se valide d'abord dans la maquette, puis s'intègre au code.

## Interface
- Style léger inspiré de faltazi.com et ekovore.com. Maquette de référence (écrans, logo, palette) : https://claude.ai/artifact/ShkmjJ5ghGXBsZuem58ZoH
- Tout le style est dans `assets/app.css`, avec les variables de `:root` (pas de couleurs en dur ailleurs).
- Fond blanc, texte gris, filets fins `#ececec` à la place des cartes et des ombres.
- Thème clair / sombre : choix par utilisateur (`theme` : auto / light / dark dans users.json, Mon compte › Affichage et menu de la pastille) -> `data-theme` sur `<html>` ; « auto » suit `prefers-color-scheme`. Le bloc « Thème sombre » en fin d'`app.css` redéfinit les mêmes variables : toute nouvelle couleur passe par une variable définie dans les deux thèmes (contraste du texte ≥ 4,5:1 dans les deux).
- Logo : SVG sur mesure, `logo_svg()` dans `src/helpers.php` (lettres en `currentColor`, bille rose dans la fente du C). Ne pas le remplacer par du texte.
- Menu : l'élément actif est souligné d'un trait rose de 2 px collé au bas de l'élément.
- Titres fins (graisse 300). Libellés, en-têtes de tableau et boutons en capitales condensées.
- Champs sur fond gris clair sans bordure ; bordure foncée au focus.
- Pas de framework CSS ni de police externe ; peu de JavaScript (formulaires repliables avec `<details>`).
- Contraste du texte d'au moins 4,5:1 (le gris le plus clair pour du texte est `--muted`, `#767676`).

## Palette : trois familles, aucun double usage
Une couleur n'appartient qu'à une famille ; aucune teinte voisine (moins de 25° d'écart) d'une autre famille.
- **Marque** (`--brand-grey`, `--ink`, `--text`, `--muted`, `--line`, `--field`, `--accent`) : gris purs et rose fluo `#e5007d`. Le rose sert au logo et à l'action en cours (page active, survol, focus, case cochée), jamais à un état ni à une catégorie.
- **États** (`--error*`, `--warning*`, `--success*`, `--info*`, `--note*`) : trois tons par état (plein / `-text` / `-bg`). Toujours une icône et un texte : classes `.alert-…` (message en ligne), `.alert-… .banner` (bandeau), `.badge-…` (étiquette). Le texte et les icônes utilisent le ton `-text` ; l'ambre plein ne porte jamais de texte.
- **Catégories** (`--cat-*`, classes `.cat-0` à `.cat-9`) : listes et tags uniquement, en pastille ou anneau, jamais en aplat. La classe vient de `category_class($cle)` (stable : id de la liste, libellé du tag).

## Responsive (obligatoire)
- Chaque écran doit fonctionner sur téléphone (dès 360 px), tablette et ordinateur.
- Points de rupture dans `app.css` : 900 px (le menu latéral passe en barre du haut, grilles sur 2 colonnes) et 600 px (une colonne, menu sous le logo).
- Tableaux principaux (contacts, listes, comptes) : `<table class="cards">`, chaque ligne devient une fiche sous 600 px ; un `data-label` sur les cellules qui ont besoin d'un intitulé. Tableaux secondaires (clés, journaux, utilisateurs) : défilement horizontal dans `.table-card`. Jamais de débordement de page.
- Zones tactiles d'au moins 44 px sur écran tactile. Les actions affichées au survol restent visibles sans souris (`@media (hover: none)`).
- Tester chaque nouvel écran à 375 px de large avant de le considérer comme fini.

## Tester en local
`brew install php` puis `php -S localhost:8000` à la racine (le .htaccess n'est pas lu par ce serveur).

## Jeu de données de test
`/Applications/XAMPP/xamppfiles/bin/php tools/seed.php` (options `--reset`, `--purge`). Contacts tagués `jeu-de-test`, listes suffixées `(test)`, domaines `.test` : ne jamais synchroniser ces données vers un outil d'emailing.

## Architecture (v1.1)
- `src/Crm.php` : règles métier des comptes, contacts et listes. **Toute** écriture passe par là (web, API, MCP) ; erreurs = `CrmError` (code stable + statut HTTP).
- Modèle : un contact a au plus un compte (`account_id`, organisation dans `data/accounts.json`), plusieurs listes (`list_ids`) et des tags. Pas de champ « company » (converti automatiquement par `Crm::migrateCompaniesToAccounts()`).
- Utilisateurs (`src/Users.php`, `data/users.json`) : rôles admin / user, base commune ; `created_by` / `updated_by` sur chaque fiche.
- Accès API (`src/ApiAccess.php`) : clés par utilisateur (`crm_…`, seule l'empreinte SHA-256 est stockée), droits `read` / `write`, quotas heure/jour (défauts dans config.php, surcharge par utilisateur), journal `data/api_logs/AAAA-MM.jsonl`.
- `api.php/v1/...` : API REST (doc : GET /api.php/v1). `mcp.php` : serveur MCP sans état (JSON-RPC sur POST), outils dans `src/McpTools.php`.
- Tout nouvel outil MCP ou endpoint doit vérifier les droits (`ApiAccess::requireScope`) et passer par `Crm`.

## Interface
- Menu principal : Contacts, Comptes, Vues, Campagnes, ⚙ (Paramètres, icône seule, calée à droite, rose quand active, sans soulignement ; sur téléphone, sous la pastille) -> onglets Tags, Listes, Utilisateurs (admin), API, Journal (admin) (`settings_tabs()` dans views/layout.php).
- Import CSV : utilitaire des pages Contacts et Comptes (bouton « Importer CSV » à côté de « + Nouveau »), panneau `<dialog class="drawer">` (`import_dialog()` dans index.php). Doublon : compléter (défaut) / remplacer / ignorer. Comptes : `import_accounts_csv()` -> `Crm::importAccounts()`. Modèles : `?page=import_template&type=contacts|accounts`.
- Filtre tags des contacts et des vues : deux champs « étiquettes » Avec les tags / Sans les tags (`tag_picker()` dans index.php, JS dans layout.php ; paramètres `tin[]`, `tout[]`, `tm=any`) ; côté métier `tags`, `exclude_tags`, `tag_mode` de `Crm::searchContacts()` (aussi API REST et MCP).
- Campagnes (`src/Campaigns.php`, `data/campaigns.json`) : objet distinct des vues ; membres figés (contact_id, date, auteur, provenance) ajoutés à la demande via « Ajouter à une campagne » depuis une ou plusieurs vues, une recherche de contacts ou une fiche ; statuts brouillon / en cours / terminée (plus d'ajout) ; historique des provenances ; export `?page=export&campaign=ID`. Ajouts et retraits visibles dans le fil d'activité du contact.
- Fil d'activité des contacts et comptes (`activity_panel()` dans index.php) : entrées saisies (`Crm::addNote()`, types commentaire / appel / email / rendez-vous, `data/notes.json`, jamais modifiées) + actions lues dans le journal d'audit et traduites en phrases (`activity_sentences()` : création, listes, tags, compte…). Colonne CSV « commentaire » -> entrée du fil. API : `GET|POST /contacts/{id}/notes`, `/accounts/{id}/notes` ; MCP : `add_note`.
- Vues (`src/Views.php`, `data/views.json`) : recherche croisée contacts + comptes enregistrée (critères contact + compte : `account_mode`, `account_q`, `account_cities`, `account_has_website`, `account_has_phone`), colonnes, partagée ou personnelle ; modifiable par son auteur ou un admin ; export CSV `?page=export&view=ID`.
- Pastille en haut à droite (initiales) : Mon compte (profil, mot de passe, clés API personnelles), déconnexion.
- Couleurs des listes et des tags : palette fixe de 10 teintes (`Crm::COLORS`, classes `cat-0`…`cat-9`), null = automatique d'après le nom. Couleurs des tags dans `data/tags.json`.
- Mobile (≤ 900 px) : les panneaux d'édition (`.sheet`) s'ouvrent en plein écran par-dessus la liste.

## Journal d'audit et impersonation
- `src/Audit.php` : chaque écriture (Crm, Users, ApiAccess, save_config, import CSV, connexions) appelle `Audit::record()` ; fichiers `data/audit/AAAA-MM.jsonl` en ajout seul. Le contexte (auteur, canal web/rest/mcp/import/cli, admin en impersonation, clé) est fixé par le point d'entrée avec `Audit::setContext()`.
- Jamais de secret dans le journal (`password`, `password_hash`, `hash` -> « ••• »).
- Historique affiché dans les fiches contact, compte, liste et utilisateur ; journal complet dans ⚙ › Journal (admin).
- Impersonation : `Auth::start_impersonation()` / `stop_impersonation()` ; un admin agit en tant qu'un **utilisateur actif non admin**, bandeau permanent, actions journalisées au nom de l'utilisateur avec `impersonator_id`, profil / mot de passe / clés API de l'utilisateur non modifiables pendant ce temps.
