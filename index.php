<?php

declare(strict_types=1);

require_once __DIR__ . '/src/bootstrap.php';
require_once __DIR__ . '/src/Auth.php';
require_once __DIR__ . '/src/CsvImport.php';
require_once __DIR__ . '/views/layout.php';

Auth::start();

if (!is_configured()) {
    redirect('setup.php');
}
Users::migrateLegacyAdmin();
crm()->migrateCompaniesToAccounts();

$crm = crm();
$page = (string) ($_GET['page'] ?? 'contacts');
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';

/** Exécute une action de formulaire : vérifie le jeton CSRF, affiche l'erreur métier éventuelle. */
function form_action(callable $action): void
{
    if (!Auth::verify_csrf()) {
        flash('error', 'Session expirée, recommencez.');
        return;
    }
    try {
        $action();
    } catch (CrmError $e) {
        flash('error', $e->getMessage());
    }
}

function post(string $key): string
{
    return trim((string) ($_POST[$key] ?? ''));
}

function format_date(?string $date): string
{
    return $date ? date('d/m/Y H:i', strtotime($date)) : '—';
}

function pagination(array $result, array $query): string
{
    if ($result['pages'] <= 1) {
        return '';
    }
    $link = fn(int $page) => '?' . h(http_build_query(['page' => $query['page']] + $query + ['p' => $page]));
    $html = '<nav class="pagination" aria-label="Pagination">';
    if ($result['page'] > 1) {
        $html .= '<a href="' . $link($result['page'] - 1) . '">← Précédent</a>';
    }
    $html .= '<span>Page ' . $result['page'] . ' / ' . $result['pages'] . '</span>';
    if ($result['page'] < $result['pages']) {
        $html .= '<a href="' . $link($result['page'] + 1) . '">Suivant →</a>';
    }
    return $html . '</nav>';
}

/** Choix de couleur (pastilles radio) pour une liste ou un tag ; « Auto » = teinte déduite du nom. */
function color_picker(string $name, ?int $current, string $autoKey): string
{
    $html = '<div class="color-picker" role="radiogroup" aria-label="Couleur">';
    $html .= '<label class="swatch swatch-auto" title="Automatique (d\'après le nom)"><input type="radio" name="' . h($name) . '" value=""' . ($current === null ? ' checked' : '') . '>'
        . '<span class="cat-dot ' . category_class($autoKey) . '"></span>Auto</label>';
    foreach (Crm::COLORS as $value => $label) {
        $html .= '<label class="swatch" title="' . h($label) . '"><input type="radio" name="' . h($name) . '" value="' . $value . '"' . ($current === $value ? ' checked' : '') . ' aria-label="' . h($label) . '">'
            . '<span class="cat-dot cat-' . $value . '"></span></label>';
    }
    return $html . '</div>';
}

/** Instructions pour brancher Claude (MCP) ; $secret = clé réelle ou texte à remplacer. */
function claude_setup(string $secret): void
{
    $mcpUrl = base_url() . '/mcp.php';
    $apiUrl = base_url() . '/api.php/v1';
    ?>
        <section class="panel" id="claude">
            <h2>Brancher Claude</h2>
            <p><strong>Serveur MCP :</strong> <code><?= h($mcpUrl) ?></code><br><strong>API REST :</strong> <code><?= h($apiUrl) ?></code> (<a href="<?= h($apiUrl) ?>" target="_blank">documentation</a>)</p>
            <h3>Claude Code</h3>
            <pre class="code">claude mcp add --transport http crm <?= h($mcpUrl) ?> --header "Authorization: Bearer <?= h($secret) ?>"</pre>
            <h3>Claude Desktop</h3>
            <p class="muted">Dans Réglages › Développeur › Modifier la configuration (nécessite Node.js) :</p>
            <pre class="code"><?= h(json_encode(['mcpServers' => ['crm' => [
                'command' => 'npx',
                'args' => array_merge(['-y', 'mcp-remote', $mcpUrl, '--header', 'Authorization:${CRM_AUTH}'], str_starts_with($mcpUrl, 'http://') ? ['--allow-http'] : []),
                'env' => ['CRM_AUTH' => 'Bearer ' . $secret],
            ]]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) ?></pre>
            <?php if (str_starts_with($mcpUrl, 'http://') && !in_array(parse_url($mcpUrl, PHP_URL_HOST), ['localhost', '127.0.0.1'], true)): ?><p class="alert alert-error banner">Le CRM n'est pas en HTTPS : la clé circulerait en clair. Activez HTTPS avant de l'utiliser à distance.</p><?php endif ?>
        </section>
    <?php
}

/** Valeur lisible pour le journal d'audit (identifiants remplacés par des noms). */
/** Filtres de recherche de contacts lus dans une requête (page Contacts, ou formulaire « Ajouter à une campagne »). */
function contact_filters_from(array $source): array
{
    $tagList = fn(string $key): array => array_values(array_unique(array_filter(array_map(fn($tag) => trim((string) $tag), is_array($source[$key] ?? null) ? $source[$key] : []), fn($tag) => $tag !== '')));
    $with = $tagList('tin');
    return [
        'q' => trim((string) ($source['q'] ?? '')), 'list_id' => trim((string) ($source['list'] ?? '')), 'account_id' => trim((string) ($source['account'] ?? '')),
        'tags' => $with, 'exclude_tags' => array_values(array_diff($tagList('tout'), $with)), 'tag_mode' => ($source['tm'] ?? '') === 'any' ? 'any' : 'all',
    ];
}

/**
 * Panneau « Ajouter à une campagne » : choix d'une campagne ouverte ou création d'une nouvelle.
 * $hidden : champs décrivant la source (vue, recherche, contact).
 */
function campaign_add_dialog(string $title, string $summary, array $hidden): void
{
    $campaigns = Campaigns::open();
    ?>
    <dialog class="drawer" id="campaign-dialog" aria-labelledby="campaign-dialog-title">
        <div class="drawer-head">
            <h2 id="campaign-dialog-title" tabindex="-1" autofocus><?= h($title) ?></h2>
            <button class="drawer-close" type="button" onclick="this.closest('dialog').close()" aria-label="Fermer">×</button>
        </div>
        <p><?= h($summary) ?> Les contacts déjà présents dans la campagne ne sont pas ajoutés deux fois. La campagne garde la sélection du moment : si la source change ensuite, la campagne ne bouge pas.</p>
        <form method="post" action="?page=campaigns" class="stack">
            <input type="hidden" name="csrf" value="<?= h(Auth::csrf()) ?>">
            <?php foreach ($hidden as $name => $value): foreach ((array) $value as $item): ?><input type="hidden" name="<?= h($name) . (is_array($value) ? '[]' : '') ?>" value="<?= h((string) $item) ?>"><?php endforeach; endforeach ?>
            <fieldset><legend>Campagne</legend>
                <?php foreach ($campaigns as $i => $campaign): ?>
                    <label class="choice"><input type="radio" name="campaign_id" value="<?= h($campaign['id']) ?>" <?= $i === 0 ? 'checked' : '' ?>><span><?= h($campaign['name']) ?><small><?= h(Campaigns::STATUSES[$campaign['status']]) ?> · <?= count($campaign['members']) ?> contact(s)</small></span></label>
                <?php endforeach ?>
                <label class="choice"><input type="radio" name="campaign_id" value="new" <?= $campaigns ? '' : 'checked' ?>><span>Nouvelle campagne</span></label>
                <label>Nom de la nouvelle campagne<input name="new_name" maxlength="120" placeholder="ex. Invitations salon 2026"></label>
            </fieldset>
            <div class="form-actions"><button class="button" type="submit">Ajouter à la campagne</button></div>
        </form>
    </dialog>
    <?php
}

/** Panneau « Importer CSV » (contacts ou comptes), ouvert par openDialog('import-dialog'). */
function import_dialog(string $type, array $lists = []): void
{
    $isAccounts = $type === 'accounts';
    $columns = $isAccounts
        ? ['Nom *' => 'nom, name, compte, organisation, société', 'Site web' => 'site, website, url', 'Téléphone' => 'téléphone, phone, tel', 'Ville' => 'ville, city', 'Description' => 'description', 'Commentaire' => 'commentaire, notes (ajouté au fil d\'activité)']
        : ['Email *' => 'email, e-mail, courriel', 'Prénom' => 'prénom, first_name', 'Nom' => 'nom, last_name', 'Téléphone' => 'téléphone, phone, tel', 'Compte' => 'compte, société, organisation (créé s\'il n\'existe pas)', 'Tags' => 'tags (séparés par des virgules)', 'Listes' => 'listes (créées si besoin)', 'Commentaire' => 'commentaire, notes (ajouté au fil d\'activité)'];
    ?>
    <dialog class="drawer" id="import-dialog" aria-labelledby="import-title"<?= isset($_GET['import']) ? ' data-open' : '' ?>>
        <div class="drawer-head">
            <h2 id="import-title" tabindex="-1" autofocus>Importer des <?= $isAccounts ? 'comptes' : 'contacts' ?></h2>
            <button class="drawer-close" type="button" onclick="this.closest('dialog').close()" aria-label="Fermer">×</button>
        </div>
        <p>Un fichier CSV, une ligne par <?= $isAccounts ? 'compte' : 'contact' ?>, la première ligne donnant les noms des colonnes. Séparateur (point-virgule, virgule ou tabulation) détecté automatiquement.</p>
        <form method="post" action="?page=import" enctype="multipart/form-data" class="stack">
            <input type="hidden" name="csrf" value="<?= h(Auth::csrf()) ?>">
            <input type="hidden" name="type" value="<?= $isAccounts ? 'accounts' : 'contacts' ?>">
            <label class="file-drop"><?= upload_svg() ?><strong>Choisir un fichier CSV</strong><span class="muted">5 Mo maximum</span><input type="file" name="csv" accept=".csv,text/csv" required></label>
            <div>
                <p class="label-like">Colonnes reconnues</p>
                <table class="mapping"><tbody>
                    <?php foreach ($columns as $field => $aliases): ?><tr><th scope="row"><?= h($field) ?></th><td><?= h($aliases) ?></td></tr><?php endforeach ?>
                </tbody></table>
            </div>
            <?php if (!$isAccounts): ?>
                <fieldset><legend>Pour tous les contacts du fichier</legend>
                    <div class="stack">
                        <label>Ajouter à la liste<select name="list_id"><option value="">Aucune liste</option><?php foreach ($lists as $list): ?><option value="<?= h($list['id']) ?>"><?= h($list['name']) ?></option><?php endforeach ?></select></label>
                        <label>Ajouter les tags <span class="hint">(séparés par des virgules)</span><input name="tags" placeholder="ex. salon-2026"></label>
                    </div>
                </fieldset>
            <?php endif ?>
            <fieldset><legend><?= $isAccounts ? 'Si un compte du même nom existe déjà' : 'Si l\'email existe déjà' ?></legend>
                <label class="choice"><input type="radio" name="mode" value="fill" checked><span>Compléter<small>Remplit seulement les champs vides<?= $isAccounts ? '' : ' ; ajoute tags et listes' ?>.</small></span></label>
                <label class="choice"><input type="radio" name="mode" value="replace"><span>Remplacer<small>Écrase avec les valeurs du fichier (une cellule vide ne efface rien).</small></span></label>
                <label class="choice"><input type="radio" name="mode" value="skip"><span>Ignorer la ligne</span></label>
            </fieldset>
            <div class="form-actions"><button class="button" type="submit">Importer</button><a class="muted" href="?page=import_template&amp;type=<?= $isAccounts ? 'accounts' : 'contacts' ?>">Télécharger un modèle CSV</a></div>
        </form>
    </dialog>
    <?php
}

/**
 * Champ « étiquettes » : une liste déroulante de tags ; chaque tag choisi devient une étiquette (avec ×)
 * portant un champ caché $name. Un tag ne peut pas être à la fois dans « Avec » et « Sans » (voir tagPicker en JS).
 * $autoSubmit : relance la recherche à chaque ajout ou retrait (filtre de la page Contacts).
 */
function tag_picker(string $name, array $selected, array $tags, array $tagColors, string $label, string $kind, bool $autoSubmit = false): void
{
    $id = 'tp-' . $kind . '-' . substr(md5($name), 0, 6);
    ?>
    <div class="tag-picker tag-picker-<?= $kind ?>" data-name="<?= h($name) ?>" data-kind="<?= $kind ?>"<?= $autoSubmit ? ' data-autosubmit' : '' ?>>
        <label class="label-like" for="<?= $id ?>"><?= h($label) ?></label>
        <div class="tag-picker-box">
            <span class="tag-picker-chips">
                <?php foreach ($selected as $tag): $tag = (string) $tag; ?>
                    <span class="chip<?= $kind === 'out' ? ' chip-out' : '' ?>" data-tag="<?= h($tag) ?>"><span class="tag <?= category_class($tag, $tagColors[$tag] ?? null) ?>"><?= h($tag) ?></span><input type="hidden" name="<?= h($name) ?>" value="<?= h($tag) ?>"><button type="button" aria-label="Retirer <?= h($tag) ?>">×</button></span>
                <?php endforeach ?>
            </span>
            <select id="<?= $id ?>" aria-label="<?= h($label) ?> : ajouter un tag">
                <option value=""><?= $selected ? '+ ajouter' : ($kind === 'out' ? 'Exclure un tag…' : 'Choisir un tag…') ?></option>
                <?php foreach ($tags as $tag => $count): $tag = (string) $tag; ?><option value="<?= h($tag) ?>" data-class="<?= category_class($tag, $tagColors[$tag] ?? null) ?>"><?= h($tag) ?> (<?= (int) $count ?>)</option><?php endforeach ?>
            </select>
        </div>
    </div>
    <?php
}

/** Résumé lisible des critères d'une vue (pastilles HTML si $html, sinon texte). */
function view_criteria_text(array $criteria, bool $html = false): string
{
    $criteria += Views::emptyCriteria();
    static $lists = null, $tagColors = null;
    $lists ??= array_column(crm()->allLists(), 'name', 'id');
    $tagColors ??= crm()->tagColors();
    $chip = fn(string $text, string $class = '') => $html ? '<span class="chip' . ($class !== '' ? ' ' . $class : '') . '">' . $text . '</span>' : strip_tags($text);
    $tag = fn(string $name) => $html ? '<span class="tag ' . category_class($name, $tagColors[$name] ?? null) . '">' . h($name) . '</span>' : $name;
    $contact = [];
    if ($criteria['q'] !== '') {
        $contact[] = $chip('Texte : « ' . h($criteria['q']) . ' »');
    }
    if ($criteria['list_id'] !== '') {
        $contact[] = $chip('Liste : ' . h($lists[$criteria['list_id']] ?? 'liste supprimée'));
    }
    $with = array_map('strval', array_keys($criteria['tags'], 'in', true));
    $without = array_map('strval', array_keys($criteria['tags'], 'out', true));
    foreach ($with as $name) {
        $contact[] = $chip($tag($name));
    }
    if (count($with) > 1) {
        $contact[] = $html ? '<span class="muted">(' . ($criteria['tag_mode'] === 'any' ? 'au moins un' : 'tous') . ')</span>' : '(' . ($criteria['tag_mode'] === 'any' ? 'au moins un' : 'tous') . ')';
    }
    foreach ($without as $name) {
        $contact[] = $chip(($html ? '' : 'sans ') . $tag($name), 'chip-out');
    }
    $account = [];
    if ($criteria['account_mode'] === 'with') {
        $account[] = $chip('Avec un compte');
    } elseif ($criteria['account_mode'] === 'without') {
        $account[] = $chip('Sans compte');
    }
    if ($criteria['account_q'] !== '') {
        $account[] = $chip('Nom contient « ' . h($criteria['account_q']) . ' »');
    }
    if ($criteria['account_cities']) {
        $account[] = $chip('Ville : ' . h(implode(', ', $criteria['account_cities'])));
    }
    if ($criteria['account_has_website']) {
        $account[] = $chip('Site web renseigné');
    }
    if ($criteria['account_has_phone']) {
        $account[] = $chip('Téléphone renseigné');
    }
    if (!$html) {
        $parts = array_filter(['Contact : ' . implode(', ', $contact) => $contact, 'Compte : ' . implode(', ', $account) => $account]);
        return $parts ? implode(' · ', array_keys($parts)) : 'Tous les contacts';
    }
    $out = '';
    if ($contact) {
        $out .= '<b>Contact</b>' . implode('', $contact);
    }
    if ($account) {
        $out .= ($contact ? '<span class="criteria-sep" aria-hidden="true"></span>' : '') . '<b>Compte</b>' . implode('', $account);
    }
    return $out !== '' ? $out : '<span class="muted">Aucun critère : tous les contacts.</span>';
}

function audit_value(string $field, mixed $value): string
{
    static $lists = null, $accounts = null, $users = null;
    $lists ??= array_column(crm()->allLists(), 'name', 'id');
    $accounts ??= crm()->accountNames();
    $users ??= array_map(fn($user) => Users::label($user), array_column(Users::all(), null, 'id'));
    if ($value === null || $value === '' || $value === []) {
        return '—';
    }
    $text = match ($field) {
        'list_ids' => implode(', ', array_map(fn($id) => $lists[$id] ?? 'liste supprimée', (array) $value)),
        'account_id' => $accounts[$value] ?? 'compte supprimé',
        'user_id', 'owner_id' => $users[$value] ?? 'utilisateur supprimé',
        'columns' => implode(', ', array_map(fn($column) => Views::COLUMNS[$column] ?? (string) $column, (array) $value)),
        'criteria' => view_criteria_text((array) $value),
        'color' => Crm::COLORS[$value] ?? (string) $value,
        'role' => Users::ROLES[$value] ?? (string) $value,
        'scope' => ApiAccess::SCOPES[$value] ?? (string) $value,
        default => is_bool($value) ? ($value ? 'Oui' : 'Non') : (is_array($value) ? implode(', ', array_map('strval', $value)) : (string) $value),
    };
    return mb_strlen($text) > 140 ? mb_substr($text, 0, 140) . '…' : $text;
}

const AUDIT_FIELD_LABELS = [
    'email' => 'Email', 'first_name' => 'Prénom', 'last_name' => 'Nom', 'phone' => 'Téléphone', 'account_id' => 'Compte',
    'tags' => 'Tags', 'list_ids' => 'Listes', 'name' => 'Nom', 'website' => 'Site web', 'city' => 'Ville',
    'description' => 'Description', 'text' => 'Texte', 'color' => 'Couleur', 'role' => 'Rôle', 'active' => 'Actif',
    'theme' => 'Affichage', 'quota_per_hour' => 'Quota / heure', 'quota_per_day' => 'Quota / jour', 'password_hash' => 'Mot de passe',
    'scope' => 'Droits', 'user_id' => 'Utilisateur', 'api_quota_per_hour' => 'Quota par défaut / heure',
    'api_quota_per_day' => 'Quota par défaut / jour', 'revoked_at' => 'Révoquée le',
    'shared' => 'Partagée', 'columns' => 'Colonnes', 'criteria' => 'Critères', 'owner_id' => 'Auteur',
];

function audit_link(array $entry): ?string
{
    $id = urlencode((string) ($entry['entity_id'] ?? ''));
    return match ($entry['entity']) {
        'contact' => store('contacts')->find((string) $entry['entity_id']) ? "?page=contacts&edit={$id}#contact-form" : null,
        'account' => store('accounts')->find((string) $entry['entity_id']) ? "?page=accounts&view={$id}" : null,
        'list' => store('lists')->find((string) $entry['entity_id']) ? "?page=lists&edit={$id}" : null,
        'user', 'session' => Auth::is_admin() && Users::find((string) $entry['entity_id']) ? "?page=users&edit={$id}" : null,
        'tag' => '?page=tags',
        'note' => (function () use ($entry): ?string {
            [$type, $targetId] = array_pad(explode(':', (string) $entry['detail'], 2), 2, '');
            $targetId = urlencode($targetId);
            return match ($type) { 'contact' => "?page=contacts&edit={$targetId}#activity", 'account' => "?page=accounts&view={$targetId}#activity", default => null };
        })(),
        'campaign' => store('campaigns')->find((string) $entry['entity_id']) ? "?page=campaigns&id={$id}" : null,
        'view' => store('views')->find((string) $entry['entity_id']) ? "?page=views&id={$id}" : null,
        default => null,
    };
}

/** Chronologie d'événements d'audit. $withEntity : afficher sur quoi porte chaque événement (journal global). */
/** Phrases lisibles pour une modification enregistrée dans le journal (fil d'activité). */
function activity_sentences(array $entry, string $entity): array
{
    static $lists = null, $accounts = null, $contacts = null;
    $lists ??= array_column(crm()->allLists(), 'name', 'id');
    $accounts ??= crm()->accountNames();
    $listName = fn($id) => '« ' . ($lists[$id] ?? 'liste supprimée') . ' »';
    $changes = (array) $entry['changes'];
    $noun = $entity === 'contact' ? 'Contact' : 'Compte';
    if ($entry['action'] === 'create') {
        $sentences = [$noun . ' créé' . ($entry['channel'] === 'import' ? ' (import CSV)' : '')];
        foreach ((array) ($changes['list_ids'][1] ?? []) as $id) {
            $sentences[] = 'Ajouté à la liste ' . $listName($id);
        }
        return $sentences;
    }
    if ($entry['action'] === 'delete') {
        return [$noun . ' supprimé'];
    }
    $sentences = [];
    $fields = [];
    foreach ($changes as $field => [$old, $new]) {
        switch ($field) {
            case 'list_ids':
                foreach (array_diff((array) $new, (array) $old) as $id) {
                    $sentences[] = 'Ajouté à la liste ' . $listName($id);
                }
                foreach (array_diff((array) $old, (array) $new) as $id) {
                    $sentences[] = 'Retiré de la liste ' . $listName($id);
                }
                break;
            case 'tags':
                if ($added = array_diff((array) $new, (array) $old)) {
                    $sentences[] = (count($added) > 1 ? 'Tags ajoutés : ' : 'Tag ajouté : ') . implode(', ', $added);
                }
                if ($removed = array_diff((array) $old, (array) $new)) {
                    $sentences[] = (count($removed) > 1 ? 'Tags retirés : ' : 'Tag retiré : ') . implode(', ', $removed);
                }
                break;
            case 'account_id':
                $sentences[] = $new ? 'Rattaché au compte « ' . ($accounts[$new] ?? 'compte supprimé') . ' »' : 'Détaché du compte « ' . ($accounts[$old] ?? 'supprimé') . ' »';
                break;
            default:
                $fields[] = (AUDIT_FIELD_LABELS[$field] ?? $field) . ' : ' . audit_value($field, $old) . ' → ' . audit_value($field, $new);
        }
    }
    if ($fields) {
        $sentences[] = 'Modifié — ' . implode(' · ', $fields);
    }
    if ($entry['detail'] !== '' && !$sentences) {
        $sentences[] = $entry['detail'];
    }
    return $sentences;
}

/**
 * Fil d'activité d'un contact ou d'un compte : formulaire d'ajout (commentaire, appel, email, rendez-vous)
 * puis, du plus récent au plus ancien, ces entrées et les actions tirées du journal (création, listes, tags…).
 */
function activity_panel(string $entity, string $entityId): void
{
    static $users = null;
    $users ??= array_map(fn($user) => Users::label($user), array_column(Users::all(), null, 'id'));
    $items = [];
    foreach (crm()->notesFor($entity, $entityId) as $note) {
        $items[] = ['at' => $note['created_at'], 'kind' => 'note', 'note' => $note];
    }
    $entries = Audit::find(['entity' => $entity, 'entity_id' => $entityId], 100);
    if ($entity === 'contact') {
        foreach (Campaigns::membershipsOf($entityId) as ['campaign' => $campaign, 'member' => $member]) {
            $items[] = ['at' => $member['added_at'], 'kind' => 'event', 'link' => '?page=campaigns&id=' . urlencode($campaign['id']),
                'entry' => ['actor_id' => $member['added_by'], 'impersonator_id' => null, 'channel' => 'web', 'at' => $member['added_at']],
                'sentences' => ['Ajouté à la campagne « ' . $campaign['name'] . ' »' . ($member['source'] !== '' ? ' depuis ' . $member['source'] : '')]];
        }
        foreach (Audit::find(['campaign_member' => $entityId], 50) as $entry) {
            $items[] = ['at' => $entry['at'], 'kind' => 'event', 'entry' => $entry, 'sentences' => ['Retiré de la campagne « ' . $entry['label'] . ' »'], 'link' => audit_link($entry)];
        }
    }
    if ($entity === 'account') {
        foreach (Audit::find(['account_link' => $entityId], 100) as $entry) {
            $joined = ($entry['changes']['account_id'][1] ?? null) === $entityId;
            $items[] = ['at' => $entry['at'], 'kind' => 'event', 'entry' => $entry,
                'sentences' => [($joined ? 'Contact rattaché : ' : 'Contact détaché : ') . $entry['label']], 'link' => audit_link($entry)];
        }
    }
    foreach ($entries as $entry) {
        if ($sentences = activity_sentences($entry, $entity)) {
            $items[] = ['at' => $entry['at'], 'kind' => 'event', 'entry' => $entry, 'sentences' => $sentences];
        }
    }
    usort($items, fn($a, $b) => strcmp($b['at'], $a['at']));
    ?>
    <section class="activity" id="activity">
        <h3>Activité</h3>
        <form method="post" action="?page=notes" class="activity-form">
            <input type="hidden" name="csrf" value="<?= h(Auth::csrf()) ?>">
            <input type="hidden" name="entity" value="<?= h($entity) ?>"><input type="hidden" name="entity_id" value="<?= h($entityId) ?>">
            <label class="sr-only" for="note-text-<?= h($entityId) ?>">Nouveau commentaire</label>
            <textarea id="note-text-<?= h($entityId) ?>" name="text" rows="3" maxlength="4000" required placeholder="Ajouter un commentaire, le compte rendu d'un appel…"></textarea>
            <div class="activity-form-actions">
                <label class="sr-only" for="note-type-<?= h($entityId) ?>">Type</label>
                <select id="note-type-<?= h($entityId) ?>" name="type"><?php foreach (Crm::NOTE_TYPES as $value => $label): ?><option value="<?= $value ?>"><?= h($label) ?></option><?php endforeach ?></select>
                <button class="button" type="submit">Ajouter</button>
            </div>
        </form>
        <?php if ($entity === 'contact' && ($openCampaigns = Campaigns::open())): ?>
            <form method="post" action="?page=campaigns" class="campaign-quick">
                <input type="hidden" name="csrf" value="<?= h(Auth::csrf()) ?>"><input type="hidden" name="action" value="add_contact"><input type="hidden" name="return" value="contact"><input type="hidden" name="contact_id" value="<?= h($entityId) ?>">
                <label class="sr-only" for="campaign-<?= h($entityId) ?>">Campagne</label>
                <select id="campaign-<?= h($entityId) ?>" name="campaign_id"><?php foreach ($openCampaigns as $campaign): ?><option value="<?= h($campaign['id']) ?>"><?= h($campaign['name']) ?></option><?php endforeach ?></select>
                <button class="button secondary" type="submit">Ajouter à la campagne</button>
            </form>
        <?php endif ?>
        <?php if (!$items): ?><p class="muted">Aucune activité pour l'instant.</p><?php endif ?>
        <ol class="activity-list">
            <?php foreach ($items as $item):
                if ($item['kind'] === 'note'): $note = $item['note']; ?>
                    <li class="activity-note activity-<?= h($note['type']) ?>">
                        <div class="activity-head"><span class="activity-type"><?= h(Crm::NOTE_TYPES[$note['type']] ?? $note['type']) ?></span> <span class="muted"><?= h($users[$note['author_id']] ?? 'Système') ?> · <?= format_date($note['created_at']) ?></span></div>
                        <p><?= nl2br(h($note['text'])) ?></p>
                    </li>
                <?php else: $entry = $item['entry'];
                    $actor = $entry['actor_id'] ? ($users[$entry['actor_id']] ?? 'utilisateur supprimé') : 'Système'; ?>
                    <li class="activity-event">
                        <?php foreach ($item['sentences'] as $sentence): ?><span class="activity-sentence"><?= isset($item['link']) && $item['link'] ? '<a href="' . h($item['link']) . '">' . h($sentence) . '</a>' : h($sentence) ?></span><?php endforeach ?>
                        <span class="muted"><?= h($actor) ?><?= $entry['impersonator_id'] ? ' (par ' . h($users[$entry['impersonator_id']] ?? '?') . ')' : '' ?> · <?= h(Audit::CHANNELS[$entry['channel']] ?? $entry['channel']) ?> · <?= format_date($entry['at']) ?></span>
                    </li>
                <?php endif ?>
            <?php endforeach ?>
        </ol>
    </section>
    <?php
}

function audit_timeline(array $entries, bool $withEntity = false): void
{
    static $users = null;
    $users ??= array_map(fn($user) => Users::label($user), array_column(Users::all(), null, 'id'));
    if (!$entries) {
        echo '<p class="muted">Aucun événement enregistré.</p>';
        return;
    }
    echo '<ol class="audit">';
    foreach ($entries as $entry) {
        $actor = $entry['actor_id'] ? ($users[$entry['actor_id']] ?? 'utilisateur supprimé') : 'Système';
        $by = $entry['impersonator_id'] ? ' <span class="impersonated">par ' . h($users[$entry['impersonator_id']] ?? '?') . ' (impersonation)</span>' : '';
        $channel = Audit::CHANNELS[$entry['channel']] ?? $entry['channel'];
        if ($entry['via']) {
            $channel .= ' · ' . $entry['via'];
        }
        echo '<li class="audit-' . h($entry['action']) . '"><div class="audit-head">';
        echo '<span class="audit-action">' . h(Audit::ACTIONS[$entry['action']] ?? $entry['action']) . '</span>';
        if ($withEntity) {
            $link = audit_link($entry);
            $label = h((Audit::ENTITIES[$entry['entity']] ?? $entry['entity']) . ' « ' . $entry['label'] . ' »');
            echo ' ' . ($link ? '<a href="' . h($link) . '">' . $label . '</a>' : $label);
        }
        echo '<span class="muted"> — ' . h($actor) . $by . ' · ' . h($channel) . ' · ' . format_date($entry['at']) . '</span></div>';
        $changes = (array) $entry['changes'];
        if ($changes) {
            echo '<dl class="audit-changes">';
            foreach ($changes as $field => [$old, $new]) {
                $label = AUDIT_FIELD_LABELS[$field] ?? $field;
                if ($entry['action'] === 'create') {
                    echo '<div><dt>' . h($label) . '</dt><dd>' . h(audit_value($field, $new)) . '</dd></div>';
                } elseif ($entry['action'] === 'delete') {
                    echo '<div><dt>' . h($label) . '</dt><dd><del>' . h(audit_value($field, $old)) . '</del></dd></div>';
                } else {
                    echo '<div><dt>' . h($label) . '</dt><dd><del>' . h(audit_value($field, $old)) . '</del> → <ins>' . h(audit_value($field, $new)) . '</ins></dd></div>';
                }
            }
            echo '</dl>';
        }
        if ($entry['detail'] !== '') {
            echo '<p class="audit-detail muted">' . h($entry['detail']) . '</p>';
        }
        echo '</li>';
    }
    echo '</ol>';
}

// ---------------------------------------------------------------- Connexion

if ($page === 'logout') {
    if ($isPost && Auth::verify_csrf()) {
        Auth::logout();
    }
    redirect('?page=login');
}

if ($page === 'login') {
    $error = null;
    $login = post('login');
    if ($isPost) {
        $user = Users::findByLogin($login);
        if (!Auth::verify_csrf()) {
            $error = 'Session expirée, recommencez.';
        } elseif (Users::verifyPassword($user, (string) ($_POST['password'] ?? ''))) {
            Auth::login($user);
            redirect('?page=contacts');
        } else {
            sleep(1); // freine les essais en rafale
            $error = $user && !$user['active'] ? 'Ce compte est désactivé.' : 'Identifiant ou mot de passe incorrect.';
        }
    }
    if (Auth::logged_in()) {
        redirect('?page=contacts');
    }
    ?>
    <!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Connexion - dotCRM</title><link rel="stylesheet" href="<?= asset_url('assets/app.css') ?>"></head>
    <body class="auth-page"><main class="auth-card"><div class="brand"><?= logo_svg() ?></div><h1>Connexion</h1>
    <?php $success = flash('success'); if ($success): ?><div class="alert alert-success"><?= h($success) ?></div><?php endif ?>
    <?php if ($error): ?><div class="alert alert-error"><?= h($error) ?></div><?php endif ?>
    <form method="post"><input type="hidden" name="csrf" value="<?= h(Auth::csrf()) ?>">
        <label>Email<input name="login" value="<?= h($login) ?>" required autofocus autocomplete="username"></label>
        <label>Mot de passe<input type="password" name="password" required autocomplete="current-password"></label>
        <button class="button" type="submit">Se connecter</button></form></main></body></html>
    <?php
    exit;
}

Auth::require_login();
$me = Auth::user();
$impersonator = Auth::impersonator();
Audit::setContext($me['id'], 'web', $impersonator['id'] ?? null);

// ---------------------------------------------------------------- Actions (POST)

if ($isPost) {
    $back = '?' . http_build_query(array_diff_key($_GET, ['edit' => 1]));
    if ($page === 'impersonate_stop') {
        if (Auth::verify_csrf()) {
            $target = $me;
            Auth::stop_impersonation();
            flash('success', 'Vous êtes revenu à votre compte (vous agissiez en tant que ' . Users::label($target) . ').');
        }
        redirect('?page=users');
    }
    switch ($page) {
        case 'contacts':
            form_action(function () use ($crm, $me): void {
                $id = post('id');
                if (post('action') === 'delete') {
                    $crm->deleteContact($id);
                    flash('success', 'Contact supprimé.');
                    return;
                }
                $data = [
                    'email' => post('email'), 'first_name' => post('first_name'), 'last_name' => post('last_name'),
                    'phone' => post('phone'), 'account_name' => post('account_name'), 'tags' => post('tags'),
                    'list_ids' => array_values(array_filter(array_map('strval', (array) ($_POST['list_ids'] ?? [])))),
                ];
                $id === '' ? $crm->createContact($data, $me['id']) : $crm->updateContact($id, $data, $me['id']);
                flash('success', 'Contact enregistré.');
            });
            redirect($back);

        case 'accounts':
            form_action(function () use ($crm, $me): void {
                $id = post('id');
                if (post('action') === 'delete') {
                    $crm->deleteAccount($id, $me['id']);
                    flash('success', 'Compte supprimé (ses contacts sont conservés).');
                    return;
                }
                $data = array_map(fn($field) => post($field), array_combine(Crm::ACCOUNT_FIELDS, Crm::ACCOUNT_FIELDS));
                $id === '' ? $crm->createAccount($data, $me['id']) : $crm->updateAccount($id, $data, $me['id']);
                flash('success', 'Compte enregistré.');
            });
            redirect('?page=accounts' . (post('id') !== '' && post('action') !== 'delete' ? '&view=' . urlencode(post('id')) : ''));

        case 'lists':
            form_action(function () use ($crm, $me): void {
                $id = post('id');
                if (post('action') === 'delete') {
                    $crm->deleteList($id, $me['id']);
                    flash('success', 'Liste supprimée.');
                    return;
                }
                $data = ['name' => post('name'), 'description' => post('description'), 'color' => post('color')];
                $id === '' ? $crm->createList($data, $me['id']) : $crm->updateList($id, $data, $me['id']);
                flash('success', 'Liste enregistrée.');
            });
            redirect('?page=lists');

        case 'import':
            $type = post('type') === 'accounts' ? 'accounts' : 'contacts';
            form_action(function () use ($me, $type): void {
                if (($_FILES['csv']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                    throw new CrmError('validation_error', 'Sélectionnez un fichier CSV valide.');
                }
                if (($_FILES['csv']['size'] ?? 0) > 5 * 1024 * 1024) {
                    throw new CrmError('validation_error', 'Le fichier dépasse 5 Mo.');
                }
                $file = $_FILES['csv']['tmp_name'];
                $result = Audit::withChannel('import', fn() => $type === 'accounts'
                    ? import_accounts_csv($file, post('mode'), $me['id'])
                    : import_contacts_csv($file, store('contacts'), store('lists'), $me['id'], ['mode' => post('mode'), 'list_id' => post('list_id'), 'tags' => post('tags')]));
                if (isset($result['error'])) {
                    flash('error', $result['error']);
                    return;
                }
                $noun = $type === 'accounts' ? 'compte(s)' : 'contact(s)';
                flash('success', "Import terminé : {$result['added']} {$noun} créé(s), {$result['updated']} mis à jour, {$result['skipped']} inchangé(s) ou ignoré(s) car déjà présents"
                    . ($result['ignored'] ? ", {$result['ignored']} ligne(s) rejetée(s) (" . ($type === 'accounts' ? 'nom manquant' : 'email invalide') . ')' : '') . '.');
            });
            redirect('?page=' . $type);

        case 'notes':
            $entity = post('entity') === 'account' ? 'account' : 'contact';
            form_action(function () use ($crm, $me, $entity): void {
                $crm->addNote($entity, post('entity_id'), post('type'), (string) ($_POST['text'] ?? ''), $me['id']);
                flash('success', (Crm::NOTE_TYPES[post('type')] ?? 'Entrée') . ' ajouté au fil d\'activité.');
            });
            redirect($entity === 'account' ? '?page=accounts&view=' . urlencode(post('entity_id')) . '#activity' : '?page=contacts&edit=' . urlencode(post('entity_id')) . '#activity');

        case 'campaigns':
            $target = null;
            form_action(function () use ($crm, $me, &$target): void {
                $action = post('action');
                $id = post('id');
                if ($action === 'save') {
                    $target = Campaigns::save($id !== '' ? $id : null, ['name' => post('name'), 'description' => (string) ($_POST['description'] ?? ''), 'status' => post('status')], $me)['id'];
                    flash('success', 'Campagne enregistrée.');
                    return;
                }
                if ($action === 'delete') {
                    Campaigns::delete($id, $me);
                    flash('success', 'Campagne supprimée (les contacts ne sont pas touchés).');
                    return;
                }
                if ($action === 'remove_member') {
                    Campaigns::removeContact($id, post('contact_id'), $me);
                    $target = $id;
                    flash('success', 'Contact retiré de la campagne.');
                    return;
                }
                // Ajout : depuis une vue, une recherche de contacts ou un contact
                $target = post('campaign_id') === 'new'
                    ? Campaigns::save(null, ['name' => post('new_name'), 'status' => 'active'], $me)['id']
                    : Campaigns::get(post('campaign_id'))['id'];
                switch ($action) {
                    case 'add_view':
                        $view = Views::get(post('view_id'), $me);
                        $ids = array_column($crm->searchContacts(Views::filters($view), false)['items'], 'id');
                        $source = ['type' => 'view', 'label' => 'la vue « ' . $view['name'] . ' »', 'view_id' => $view['id']];
                        break;
                    case 'add_search':
                        $ids = array_column($crm->searchContacts(contact_filters_from($_POST), false)['items'], 'id');
                        $source = ['type' => 'search', 'label' => 'une recherche de contacts'];
                        break;
                    case 'add_contact':
                        $ids = [$crm->getContact(post('contact_id'))['id']];
                        $source = ['type' => 'manual', 'label' => 'la fiche du contact'];
                        break;
                    default:
                        throw new CrmError('validation_error', 'Action inconnue.');
                }
                $result = Campaigns::addContacts($target, $ids, $source, $me);
                flash('success', "{$result['added']} contact(s) ajouté(s) à la campagne" . ($result['already'] ? ", {$result['already']} déjà présent(s)" : '') . '.');
            });
            if (post('action') === 'add_contact' && post('return') === 'contact') {
                redirect('?page=contacts&edit=' . urlencode(post('contact_id')) . '#activity');
            }
            redirect('?page=campaigns' . ($target ? '&id=' . urlencode($target) : ''));

        case 'views':
            $savedId = null;
            form_action(function () use ($me, &$savedId): void {
                $id = post('id');
                switch (post('action')) {
                    case 'delete':
                        Views::delete($id, $me);
                        flash('success', 'Vue supprimée.');
                        return;
                    case 'duplicate':
                        $source = Views::get($id, $me);
                        $savedId = Views::save(null, ['name' => mb_substr($source['name'], 0, 110) . ' (copie)', 'shared' => false] + $source, $me)['id'];
                        flash('success', 'Vue dupliquée (copie personnelle).');
                        return;
                }
                $criteria = (array) ($_POST['c'] ?? []);
                // Étiquettes « Avec » / « Sans » -> [tag => in|out] (un tag dans les deux reste « Avec »)
                $criteria['tags'] = array_merge(
                    array_fill_keys(array_map('strval', (array) ($criteria['tags_out'] ?? [])), 'out'),
                    array_fill_keys(array_map('strval', (array) ($criteria['tags_in'] ?? [])), 'in'));
                $view = Views::save($id !== '' ? $id : null, [
                    'name' => post('name'), 'shared' => post('shared') === '1',
                    'columns' => (array) ($_POST['columns'] ?? []), 'criteria' => $criteria,
                ], $me);
                $savedId = $view['id'];
                flash('success', 'Vue « ' . $view['name'] . ' » enregistrée.');
            });
            redirect('?page=views' . ($savedId ? '&id=' . urlencode($savedId) : ''));

        case 'tags':
            form_action(function () use ($crm): void {
                $crm->setTagColor(post('tag'), post('color'));
                flash('success', 'Couleur du tag « ' . post('tag') . ' » enregistrée.');
            });
            redirect('?page=tags');

        case 'api':
            Auth::require_admin();
            form_action(function (): void {
                switch (post('action')) {
                    case 'quotas':
                        save_config([
                            'api_quota_per_hour' => max(0, (int) post('api_quota_per_hour')),
                            'api_quota_per_day' => max(0, (int) post('api_quota_per_day')),
                        ]);
                        flash('success', 'Quotas par défaut enregistrés.');
                        break;
                    case 'revoke_key':
                        ApiAccess::revokeAnyKey(post('key_id'));
                        flash('success', 'Clé révoquée.');
                        break;
                }
            });
            redirect('?page=api');

        case 'me':
            form_action(function () use ($me): void {
                if (Auth::is_impersonating()) {
                    throw new CrmError('forbidden', 'En impersonation, le profil, le mot de passe et les clés API de l\'utilisateur ne peuvent pas être modifiés.');
                }
                switch (post('action')) {
                    case 'theme':
                        Users::update($me['id'], ['theme' => post('theme')]);
                        flash('success', 'Affichage : ' . mb_strtolower(Users::THEMES[post('theme')]) . '.');
                        break;
                    case 'profile':
                        Users::update($me['id'], ['name' => post('name'), 'email' => post('email')]);
                        flash('success', 'Profil enregistré.');
                        break;
                    case 'password':
                        if (!password_verify((string) ($_POST['current'] ?? ''), $me['password_hash'])) {
                            throw new CrmError('validation_error', 'Mot de passe actuel incorrect.');
                        }
                        if (($_POST['password'] ?? '') !== ($_POST['confirmation'] ?? '')) {
                            throw new CrmError('validation_error', 'Les deux mots de passe ne correspondent pas.');
                        }
                        Users::update($me['id'], ['password' => (string) $_POST['password']]);
                        session_regenerate_id(true);
                        flash('success', 'Mot de passe modifié.');
                        break;
                    case 'create_key':
                        [$key, $secret] = ApiAccess::createKey($me['id'], post('name'), post('scope'));
                        $_SESSION['new_api_key'] = ['id' => $key['id'], 'secret' => $secret];
                        flash('success', 'Clé créée. Copiez-la maintenant : elle ne sera plus affichée.');
                        break;
                    case 'revoke_key':
                        ApiAccess::revokeKey(post('key_id'), $me['id']);
                        flash('success', 'Clé révoquée : elle ne fonctionne plus.');
                        break;
                }
            });
            // Changement d'affichage depuis le menu de la pastille : on reste sur la page en cours
            $from = (string) ($_POST['return'] ?? '');
            redirect(post('action') === 'theme' && str_starts_with($from, '?') ? $from : '?page=me');

        case 'users':
            Auth::require_admin();
            if (post('action') === 'impersonate') {
                form_action(function (): void {
                    $target = Users::find(post('id')) ?? throw new CrmError('user_not_found', 'Utilisateur introuvable.');
                    Auth::start_impersonation($target);
                    flash('success', 'Vous agissez maintenant en tant que ' . Users::label($target) . '. Vos actions sont journalisées à son nom, avec votre nom en mention.');
                });
                redirect(isset($_SESSION['impersonator_id']) ? '?page=contacts' : '?page=users&edit=' . urlencode(post('id')));
            }
            form_action(function () use ($me): void {
                $id = post('id');
                switch (post('action')) {
                    case 'create':
                        Users::create(post('email'), post('name'), post('role'), (string) ($_POST['password'] ?? ''));
                        flash('success', 'Compte créé. Communiquez le mot de passe à la personne : elle pourra le changer dans « Mon compte ».');
                        break;
                    case 'update':
                        $changes = [
                            'name' => post('name'), 'email' => post('email'), 'role' => post('role'),
                            'active' => isset($_POST['active']),
                            'quota_per_hour' => post('quota_per_hour'), 'quota_per_day' => post('quota_per_day'),
                        ];
                        if (($_POST['password'] ?? '') !== '') {
                            $changes['password'] = (string) $_POST['password'];
                        }
                        Users::update($id, $changes);
                        if (!$changes['active']) {
                            ApiAccess::revokeAllKeys($id);
                        }
                        flash('success', 'Compte enregistré.' . (!$changes['active'] ? ' Ses clés API ont été révoquées.' : ''));
                        break;
                    case 'delete':
                        if ($id === $me['id']) {
                            throw new CrmError('validation_error', 'Vous ne pouvez pas supprimer votre propre compte.');
                        }
                        Users::delete($id);
                        flash('success', 'Compte supprimé.');
                        break;
                }
            });
            redirect('?page=users' . (post('action') === 'update' ? '&edit=' . urlencode(post('id')) : ''));
    }
    redirect('?page=contacts');
}

// ---------------------------------------------------------------- Export CSV

if ($page === 'import') {
    redirect('?page=contacts&import=1'); // ancienne page : l'import est maintenant un utilitaire de Contacts et Comptes
}

if ($page === 'import_template') {
    $type = ($_GET['type'] ?? '') === 'accounts' ? 'accounts' : 'contacts';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="modele-' . ($type === 'accounts' ? 'comptes' : 'contacts') . '.csv"');
    $output = fopen('php://output', 'w');
    fprintf($output, "\xEF\xBB\xBF");
    foreach (CSV_TEMPLATES[$type] as $line) {
        fputcsv($output, array_map('csv_safe', $line), ';');
    }
    exit;
}

if ($page === 'export') {
    $exportFilters = [];
    $exportName = 'contacts';
    $exportIds = null; // campagne : seulement ses membres
    if (($_GET['campaign'] ?? '') !== '') {
        try {
            $exportCampaign = Campaigns::get((string) $_GET['campaign']);
        } catch (CrmError $e) {
            flash('error', $e->getMessage());
            redirect('?page=campaigns');
        }
        $exportIds = array_flip(array_column($exportCampaign['members'], 'contact_id'));
        $exportName = 'campagne';
    }
    if (($_GET['view'] ?? '') !== '') {
        try {
            $exportView = Views::get((string) $_GET['view'], $me);
        } catch (CrmError $e) {
            flash('error', $e->getMessage());
            redirect('?page=views');
        }
        $exportFilters = Views::filters($exportView);
        $ascii = strtr(mb_strtolower($exportView['name']), ['à' => 'a', 'â' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ö' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c', 'œ' => 'oe', 'æ' => 'ae']);
        $exportName = 'vue-' . (trim((string) preg_replace('/[^a-z0-9]+/', '-', $ascii), '-') ?: 'export');
    }
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $exportName . '-' . date('Y-m-d') . '.csv"');
    $output = fopen('php://output', 'w');
    fprintf($output, "\xEF\xBB\xBF");
    fputcsv($output, ['email', 'first_name', 'last_name', 'phone', 'account', 'account_city', 'account_website', 'tags', 'lists'], ';');
    $listNames = array_column($crm->allLists(), 'name', 'id');
    $accountsById = array_column($crm->allAccounts(), null, 'id');
    foreach ($crm->searchContacts($exportFilters, false)['items'] as $row) {
        if ($exportIds !== null && !isset($exportIds[$row['id']])) {
            continue;
        }
        $account = $accountsById[$row['account_id'] ?? ''] ?? [];
        fputcsv($output, array_map('csv_safe', [
            $row['email'], $row['first_name'] ?? '', $row['last_name'] ?? '', $row['phone'] ?? '',
            $account['name'] ?? '', $account['city'] ?? '', $account['website'] ?? '',
            implode(',', $row['tags'] ?? []),
            implode(',', array_filter(array_map(fn($id) => $listNames[$id] ?? null, $row['list_ids'] ?? []))),
        ]), ';');
    }
    exit;
}

// ---------------------------------------------------------------- Pages

if ($page === 'settings') {
    redirect('?page=tags');
}

if ($page === 'contacts') {
    $query = ['page' => 'contacts', 'q' => trim((string) ($_GET['q'] ?? '')), 'list' => trim((string) ($_GET['list'] ?? '')),
        'account' => trim((string) ($_GET['account'] ?? ''))];
    // Filtre tags : tin[] = avec ces tags, tout[] = sans ces tags, tm = any pour « au moins un » ; ?tag=x reste accepté (liens des tags)
    $tagList = fn(string $key): array => array_values(array_unique(array_filter(array_map(fn($tag) => trim((string) $tag), is_array($_GET[$key] ?? null) ? $_GET[$key] : []), fn($tag) => $tag !== '')));
    $query['tin'] = $tagList('tin');
    if (is_string($_GET['tag'] ?? null) && trim($_GET['tag']) !== '') {
        $query['tin'] = array_values(array_unique([...$query['tin'], trim($_GET['tag'])]));
    }
    $query['tout'] = array_values(array_diff($tagList('tout'), $query['tin']));
    $query['tm'] = ($_GET['tm'] ?? '') === 'any' ? 'any' : '';
    $result = $crm->searchContacts(['q' => $query['q'], 'list_id' => $query['list'], 'account_id' => $query['account'],
        'tags' => $query['tin'], 'exclude_tags' => $query['tout'],
        'tag_mode' => $query['tm'] === 'any' ? 'any' : 'all', 'page' => (int) ($_GET['p'] ?? 1), 'per_page' => 50]);
    $editId = trim((string) ($_GET['edit'] ?? ''));
    $editContact = $editId !== '' ? store('contacts')->find($editId) : null;
    $allLists = $crm->allLists();
    $listNames = array_column($allLists, 'name', 'id');
    $listColors = array_column($allLists, 'color', 'id');
    $tagColors = $crm->tagColors();
    $accountNames = $crm->accountNames();
    $tags = $crm->tags();
    $query = array_filter($query, fn($value) => $value !== '' && $value !== []);

    render('Contacts', function () use ($result, $allLists, $listNames, $listColors, $tagColors, $accountNames, $tags, $query, $editContact): void {
        ?>
        <div class="page-header">
            <div><p class="eyebrow">Base de données</p><h1>Contacts <span class="count"><?= $result['total'] ?></span></h1></div>
            <div class="header-tools">
                <button class="button secondary" type="button" onclick="openDialog('import-dialog')"><?= upload_svg() ?>Importer CSV</button>
                <button class="button" type="button" onclick="openSheet('contact-form')">+ Nouveau contact</button>
            </div>
        </div>
        <?php import_dialog('contacts', $allLists) ?>
        <form class="filters" method="get">
            <input type="hidden" name="page" value="contacts">
            <input type="search" name="q" value="<?= h($query['q'] ?? '') ?>" placeholder="Rechercher…">
            <select name="list" aria-label="Filtrer par liste">
                <option value="">Toutes les listes</option>
                <?php foreach ($allLists as $list): ?><option value="<?= h($list['id']) ?>" <?= ($query['list'] ?? '') === $list['id'] ? 'selected' : '' ?>><?= h($list['name']) ?></option><?php endforeach ?>
            </select>
            <?php if (isset($query['account'])): ?><input type="hidden" name="account" value="<?= h($query['account']) ?>"><?php endif ?>
            <button class="button secondary" type="submit">Filtrer</button>
            <a class="button ghost" href="?page=export">Exporter</a>
            <div class="tag-filters">
                <?php tag_picker('tin[]', $query['tin'] ?? [], $tags, $tagColors, 'Avec les tags', 'in', true) ?>
                <?php if (count($query['tin'] ?? []) > 1): ?>
                    <label class="tag-mode">Contacts qui ont<select name="tm" onchange="this.form.requestSubmit()"><option value="">tous ces tags</option><option value="any" <?= ($query['tm'] ?? '') === 'any' ? 'selected' : '' ?>>au moins un de ces tags</option></select></label>
                <?php elseif (($query['tm'] ?? '') === 'any'): ?><input type="hidden" name="tm" value="any"><?php endif ?>
                <?php tag_picker('tout[]', $query['tout'] ?? [], $tags, $tagColors, 'Sans les tags', 'out', true) ?>
            </div>
        </form>
        <?php $filtered = array_intersect_key($query, array_flip(['q', 'list', 'account', 'tin', 'tout'])); ?>
        <div class="toolbar results-bar">
            <span class="muted"><?= $result['total'] ?> contact(s)<?= $filtered ? ' correspondent à la recherche' : '' ?></span>
            <?php if ($filtered && $result['total']): ?><button class="link-button" type="button" onclick="openDialog('campaign-dialog')">Ajouter ces <?= $result['total'] ?> contacts à une campagne</button><?php endif ?>
        </div>
        <?php if ($filtered && $result['total']) {
            campaign_add_dialog('Ajouter la recherche à une campagne', 'Les ' . $result['total'] . ' contact(s) de la recherche en cours seront ajoutés.',
                ['action' => 'add_search'] + array_intersect_key($query, array_flip(['q', 'list', 'account', 'tin', 'tout', 'tm'])));
        } ?>
        <?php if (isset($query['account'])): ?>
            <p class="muted">Compte : <strong><?= h($accountNames[$query['account']] ?? '?') ?></strong> · <a href="?<?= h(http_build_query(array_diff_key($query, ['account' => 1]))) ?>">retirer ce filtre</a></p>
        <?php endif ?>
        <div class="table-card">
            <table class="cards">
                <thead><tr><th>Contact</th><th>Compte</th><th>Tags</th><th>Listes</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($result['items'] as $row): ?>
                    <tr>
                        <td><strong><?= h($row['email']) ?></strong><br><span class="muted"><?= h(trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''))) ?: '-' ?></span></td>
                        <?php if (!empty($row['account_id']) && isset($accountNames[$row['account_id']])): ?><td data-label="Compte"><a href="?page=accounts&amp;view=<?= urlencode($row['account_id']) ?>"><?= h($accountNames[$row['account_id']]) ?></a></td><?php else: ?><td></td><?php endif ?>
                        <td><?php foreach ($row['tags'] ?? [] as $tag): ?><a class="tag <?= category_class($tag, $tagColors[$tag] ?? null) ?>" href="?page=contacts&amp;tag=<?= urlencode($tag) ?>"><?= h($tag) ?></a><?php endforeach ?></td>
                        <td><?php foreach ($row['list_ids'] ?? [] as $listId): ?><?php if (isset($listNames[$listId])): ?><span class="list-name <?= category_class($listId, $listColors[$listId] ?? null) ?>"><?= h($listNames[$listId]) ?></span><?php endif ?><?php endforeach ?></td>
                        <td class="actions"><a href="?<?= h(http_build_query($query + ['edit' => $row['id']])) ?>#contact-form">Modifier</a><form method="post" onsubmit="return confirm('Supprimer ce contact ?')"><input type="hidden" name="csrf" value="<?= h(Auth::csrf()) ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= h($row['id']) ?>"><button type="submit" class="danger-link">Supprimer</button></form></td>
                    </tr>
                <?php endforeach ?>
                <?php if (!$result['items']): ?><tr><td colspan="5" class="empty">Aucun contact trouvé.</td></tr><?php endif ?>
                </tbody>
            </table>
        </div>
        <?= pagination($result, $query + ['page' => 'contacts']) ?>
        <details class="panel sheet<?= $editContact ? ' is-open' : '' ?>" id="contact-form" <?= $editContact ? 'open' : '' ?>>
            <a class="sheet-close" href="?<?= h(http_build_query($query)) ?>" onclick="return closeSheet(this)" aria-label="Fermer">×</a>
            <summary><h2><?= $editContact ? 'Modifier le contact' : 'Nouveau contact' ?></h2></summary>
            <form method="post" class="form-grid">
                <input type="hidden" name="csrf" value="<?= h(Auth::csrf()) ?>">
                <input type="hidden" name="action" value="save">
                <input type="hidden" name="id" value="<?= h($editContact['id'] ?? '') ?>">
                <label>Email *<input type="email" name="email" required value="<?= h($editContact['email'] ?? '') ?>"></label>
                <label>Prénom<input name="first_name" value="<?= h($editContact['first_name'] ?? '') ?>"></label>
                <label>Nom<input name="last_name" value="<?= h($editContact['last_name'] ?? '') ?>"></label>
                <label>Téléphone<input name="phone" value="<?= h($editContact['phone'] ?? '') ?>"></label>
                <label>Compte <span class="muted">(créé s'il n'existe pas)</span><input name="account_name" list="account-names" autocomplete="off" value="<?= h($accountNames[$editContact['account_id'] ?? ''] ?? '') ?>"></label>
                <datalist id="account-names"><?php foreach ($accountNames as $name): ?><option value="<?= h($name) ?>"><?php endforeach ?></datalist>
                <label>Tags <span class="muted">(séparés par des virgules)</span><input name="tags" value="<?= h(implode(', ', $editContact['tags'] ?? [])) ?>"></label>
                <fieldset><legend>Listes</legend><div class="checkbox-grid"><?php foreach ($allLists as $list): ?><label class="checkbox"><input type="checkbox" name="list_ids[]" value="<?= h($list['id']) ?>" <?= $editContact && in_array($list['id'], $editContact['list_ids'] ?? [], true) ? 'checked' : '' ?>> <span class="list-name <?= category_class($list['id'], $list['color'] ?? null) ?>"><?= h($list['name']) ?></span></label><?php endforeach ?></div></fieldset>
                <div class="form-actions"><button class="button" type="submit">Enregistrer</button><?php if ($editContact): ?><a class="button ghost" href="?<?= h(http_build_query($query)) ?>">Annuler</a><?php endif ?></div>
            </form>
            <?php if ($editContact) { activity_panel('contact', $editContact['id']); } ?>
        </details>
        <?php
    }, 'contacts');
    exit;
}

if ($page === 'accounts') {
    $search = trim((string) ($_GET['q'] ?? ''));
    $viewId = trim((string) ($_GET['view'] ?? ''));
    $view = null;
    $viewContacts = [];
    if ($viewId !== '') {
        try {
            $view = $crm->getAccount($viewId);
            $viewContacts = $crm->searchContacts(['account_id' => $viewId], false)['items'];
        } catch (CrmError $e) {
            flash('error', $e->getMessage());
            redirect('?page=accounts');
        }
    }
    $accounts = $crm->allAccounts($search);
    $isNew = isset($_GET['new']);
    render('Comptes', function () use ($accounts, $search, $view, $viewContacts, $isNew): void {
        ?>
        <div class="page-header"><div><p class="eyebrow">Organisations</p><h1>Comptes <span class="count"><?= count($accounts) ?></span></h1></div><div class="header-tools"><button class="button secondary" type="button" onclick="openDialog('import-dialog')"><?= upload_svg() ?>Importer CSV</button><?php if ($view): ?><a class="button" href="?page=accounts&amp;new=1">+ Nouveau compte</a><?php else: ?><button class="button" type="button" onclick="openSheet('account-form')">+ Nouveau compte</button><?php endif ?></div></div>
        <?php import_dialog('accounts') ?>
        <div class="list-layout">
            <div>
                <form class="filters" method="get"><input type="hidden" name="page" value="accounts"><input type="search" name="q" value="<?= h($search) ?>" placeholder="Nom, ville, site…"><button class="button secondary" type="submit">Rechercher</button></form>
                <div class="table-card">
                    <table class="cards"><thead><tr><th>Compte</th><th>Ville</th><th>Contacts</th></tr></thead><tbody>
                    <?php foreach ($accounts as $account): ?>
                        <tr><td><a href="?page=accounts&amp;view=<?= urlencode($account['id']) ?>"><strong><?= h($account['name']) ?></strong></a><?php if (($account['website'] ?? '') !== ''): ?><br><span class="muted"><?= h($account['website']) ?></span><?php endif ?></td>
                            <td data-label="Ville"><?= h($account['city'] ?? '') ?: '-' ?></td>
                            <td data-label="Contacts"><a href="?page=contacts&amp;account=<?= urlencode($account['id']) ?>"><?= $account['contact_count'] ?></a></td></tr>
                    <?php endforeach ?>
                    <?php if (!$accounts): ?><tr><td colspan="3" class="empty">Aucun compte.</td></tr><?php endif ?>
                    </tbody></table>
                </div>
            </div>
            <section class="panel compact sheet<?= $view || $isNew ? ' is-open' : '' ?>" id="account-form">
                <a class="sheet-close" href="?<?= h(http_build_query(array_filter(['page' => 'accounts', 'q' => $search]))) ?>" onclick="return closeSheet(this)" aria-label="Fermer">×</a>
                <h2><?= $view ? h($view['name']) : 'Nouveau compte' ?></h2>
                <form method="post" class="stack">
                    <input type="hidden" name="csrf" value="<?= h(Auth::csrf()) ?>"><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= h($view['id'] ?? '') ?>">
                    <label>Nom *<input name="name" required value="<?= h($view['name'] ?? '') ?>"<?= $isNew ? ' autofocus' : '' ?>></label>
                    <label>Site web<input name="website" value="<?= h($view['website'] ?? '') ?>"></label>
                    <label>Téléphone<input name="phone" value="<?= h($view['phone'] ?? '') ?>"></label>
                    <label>Ville<input name="city" value="<?= h($view['city'] ?? '') ?>"></label>
                    <label>Description<textarea name="description" rows="3"><?= h($view['description'] ?? '') ?></textarea></label>
                    <div class="form-actions"><button class="button" type="submit">Enregistrer</button><?php if ($view): ?><a class="button ghost" href="?page=accounts">Nouveau</a><?php endif ?></div>
                </form>
                <?php if ($view): ?>
                    <h3>Contacts (<?= count($viewContacts) ?>)</h3>
                    <ul class="plain-list">
                        <?php foreach ($viewContacts as $contact): ?>
                            <li><a href="?page=contacts&amp;account=<?= urlencode($view['id']) ?>&amp;edit=<?= urlencode($contact['id']) ?>#contact-form"><?= h(trim(($contact['first_name'] ?? '') . ' ' . ($contact['last_name'] ?? '')) ?: $contact['email']) ?></a> <span class="muted"><?= h($contact['email']) ?></span></li>
                        <?php endforeach ?>
                        <?php if (!$viewContacts): ?><li class="muted">Aucun contact rattaché.</li><?php endif ?>
                    </ul>
                    <form method="post" onsubmit="return confirm('Supprimer ce compte ? Ses contacts seront conservés.')"><input type="hidden" name="csrf" value="<?= h(Auth::csrf()) ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= h($view['id']) ?>"><button type="submit" class="danger-link">Supprimer le compte</button></form>
                    <?php activity_panel('account', $view['id']) ?>
                <?php endif ?>
            </section>
        </div>
        <?php
    }, 'accounts');
    exit;
}

if ($page === 'lists') {
    $editId = trim((string) ($_GET['edit'] ?? ''));
    $allLists = $crm->allLists();
    $editList = null;
    foreach ($allLists as $list) {
        if ($list['id'] === $editId) {
            $editList = $list;
        }
    }
    render('Listes', function () use ($allLists, $editList): void {
        ?>
        <?php settings_tabs('lists') ?>
        <p class="toolbar"><span class="muted"><?= count($allLists) ?> liste(s)</span><button class="button mobile-only" type="button" onclick="openSheet('list-form', true)">+ Nouvelle liste</button></p>
        <div class="list-layout">
            <div class="table-card">
                <table class="cards"><thead><tr><th>Liste</th><th>Contacts</th><th></th></tr></thead><tbody>
                <?php foreach ($allLists as $list): ?>
                    <tr><td><span class="cat-dot <?= category_class($list['id'], $list['color'] ?? null) ?>" aria-hidden="true"></span><strong><?= h($list['name']) ?></strong><br><span class="muted"><?= h($list['description'] ?? '') ?></span></td><td data-label="Contacts"><a href="?page=contacts&amp;list=<?= urlencode($list['id']) ?>"><?= $list['contact_count'] ?></a></td><td class="actions"><a href="?page=lists&amp;edit=<?= urlencode($list['id']) ?>">Modifier</a><form method="post" onsubmit="return confirm('Supprimer cette liste ?')"><input type="hidden" name="csrf" value="<?= h(Auth::csrf()) ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= h($list['id']) ?>"><button type="submit" class="danger-link">Supprimer</button></form></td></tr>
                <?php endforeach ?>
                <?php if (!$allLists): ?><tr><td colspan="3" class="empty">Aucune liste créée.</td></tr><?php endif ?>
                </tbody></table>
            </div>
            <section class="panel compact sheet<?= $editList ? ' is-open' : '' ?>" id="list-form">
                <a class="sheet-close" href="?page=lists" onclick="return closeSheet(this)" aria-label="Fermer">×</a>
                <h2><?= $editList ? 'Modifier la liste' : 'Nouvelle liste' ?></h2>
                <form method="post" class="stack">
                    <input type="hidden" name="csrf" value="<?= h(Auth::csrf()) ?>"><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= h($editList['id'] ?? '') ?>">
                    <label>Nom *<input name="name" required value="<?= h($editList['name'] ?? '') ?>"></label>
                    <label>Description<textarea name="description" rows="4"><?= h($editList['description'] ?? '') ?></textarea></label>
                    <fieldset><legend>Couleur</legend><?= color_picker('color', $editList['color'] ?? null, $editList['id'] ?? 'nouvelle liste') ?></fieldset>
                    <div class="form-actions"><button class="button" type="submit">Enregistrer</button><?php if ($editList): ?><a class="button ghost" href="?page=lists">Annuler</a><?php endif ?></div>
                </form>
                <?php if ($editList): ?><section class="history"><h3>Historique</h3><?php audit_timeline(Audit::find(['entity' => 'list', 'entity_id' => $editList['id']], 20)) ?></section><?php endif ?>
            </section>
        </div>
        <?php
    }, 'settings');
    exit;
}

if ($page === 'views') {
    $views = Views::visibleTo($me);
    $currentId = trim((string) ($_GET['id'] ?? ''));
    $current = null;
    try {
        $current = $currentId !== '' ? Views::get($currentId, $me) : ($views[0] ?? null);
    } catch (CrmError $e) {
        flash('error', $e->getMessage());
        redirect('?page=views');
    }
    $editing = isset($_GET['new']) ? null : (isset($_GET['edit']) ? $current : false); // false = éditeur fermé
    if ($editing && !Views::canEdit($editing, $me)) {
        $editing = false;
    }
    $result = $current ? $crm->searchContacts(Views::filters($current) + ['page' => (int) ($_GET['p'] ?? 1), 'per_page' => 50]) : null;
    $allLists = $crm->allLists();
    $listNames = array_column($allLists, 'name', 'id');
    $listColors = array_column($allLists, 'color', 'id');
    $accountsById = array_column($crm->allAccounts(), null, 'id');
    $tagColors = $crm->tagColors();
    $tags = $crm->tags();
    $users = array_column(Users::all(), null, 'id');

    render('Vues', function () use ($me, $views, $current, $editing, $result, $allLists, $listNames, $listColors, $accountsById, $tagColors, $tags, $users, $crm): void {
        $accountCount = $current ? count(array_unique(array_filter(array_column($crm->searchContacts(Views::filters($current), false)['items'], 'account_id')))) : 0;
        ?>
        <div class="page-header">
            <div><p class="eyebrow">Recherche croisée contacts + comptes</p><h1>Vues</h1></div>
            <div class="header-tools"><a class="button" href="?page=views&amp;new=1<?= $current ? '&amp;id=' . urlencode($current['id']) : '' ?>">+ Nouvelle vue</a></div>
        </div>
        <div class="views-layout">
            <nav class="views-nav" aria-label="Vues enregistrées">
                <?php foreach (['Partagées' => true, 'Mes vues' => false] as $groupLabel => $shared):
                    $group = array_filter($views, fn($view) => $view['shared'] === $shared);
                    if (!$group) continue; ?>
                    <p class="label-like"><?= $groupLabel ?></p>
                    <ul>
                        <?php foreach ($group as $view): $isCurrent = $current && $view['id'] === $current['id']; ?>
                            <li><a class="<?= $isCurrent ? 'active' : '' ?>" href="?page=views&amp;id=<?= urlencode($view['id']) ?>"<?= $isCurrent ? ' aria-current="page"' : '' ?>>
                                <strong><?= h($view['name']) ?></strong>
                                <small class="muted"><?= $shared ? 'par ' . h(Users::label($users[$view['owner_id']] ?? null)) : 'Personnelle' ?></small>
                            </a></li>
                        <?php endforeach ?>
                    </ul>
                <?php endforeach ?>
                <?php if (!$views): ?><p class="muted">Aucune vue pour l'instant. Une vue enregistre une recherche croisée sur les contacts et leurs comptes.</p><?php endif ?>
            </nav>

            <section class="views-result">
                <?php if ($current): ?>
                    <h2><?= h($current['name']) ?> <span class="role"><?= $current['shared'] ? 'Partagée' : 'Personnelle' ?></span></h2>
                    <p class="criteria"><?= view_criteria_text($current['criteria'], true) ?></p>
                    <div class="toolbar">
                        <span class="muted"><?= $result['total'] ?> contact(s) · <?= $accountCount ?> compte(s)</span>
                        <span class="header-tools">
                            <?php if (Views::canEdit($current, $me)): ?><a class="button secondary" href="?page=views&amp;id=<?= urlencode($current['id']) ?>&amp;edit=1">Modifier la vue</a><?php endif ?>
                            <a class="button secondary" href="?page=export&amp;view=<?= urlencode($current['id']) ?>">Exporter CSV</a>
                            <button class="button secondary" type="button" onclick="openDialog('campaign-dialog')"<?= $result['total'] ? '' : ' disabled' ?>>Ajouter à une campagne</button>
                        </span>
                    </div>
                    <?php campaign_add_dialog('Ajouter la vue à une campagne', 'Les ' . $result['total'] . ' contact(s) de la vue « ' . $current['name'] . ' » seront ajoutés.', ['action' => 'add_view', 'view_id' => $current['id']]) ?>
                    <?php $columns = $current['columns']; ?>
                    <div class="table-card">
                        <table class="cards">
                            <thead><tr><th>Contact</th><?php foreach ($columns as $column): ?><th><?= h(Views::COLUMNS[$column]) ?></th><?php endforeach ?></tr></thead>
                            <tbody>
                            <?php foreach ($result['items'] as $row): $account = $accountsById[$row['account_id'] ?? ''] ?? null; ?>
                                <tr>
                                    <td><a href="?page=contacts&amp;edit=<?= urlencode($row['id']) ?>#contact-form"><strong><?= h($row['email']) ?></strong></a><br><span class="muted"><?= h(trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''))) ?: '-' ?></span></td>
                                    <?php foreach ($columns as $column): $label = h(Views::COLUMNS[$column]); ?>
                                        <?php switch ($column):
                                            case 'account': ?><td data-label="<?= $label ?>"><?= $account ? '<a href="?page=accounts&amp;view=' . urlencode($account['id']) . '">' . h($account['name']) . '</a>' : '<span class="muted">-</span>' ?></td><?php break;
                                            case 'city': ?><td data-label="<?= $label ?>"><?= h($account['city'] ?? '') ?: '-' ?></td><?php break;
                                            case 'website': ?><td data-label="<?= $label ?>"><?= h($account['website'] ?? '') ?: '-' ?></td><?php break;
                                            case 'account_phone': ?><td data-label="<?= $label ?>"><?= h($account['phone'] ?? '') ?: '-' ?></td><?php break;
                                            case 'phone': ?><td data-label="<?= $label ?>"><?= h($row['phone'] ?? '') ?: '-' ?></td><?php break;
                                            case 'tags': ?><td><?php foreach ($row['tags'] ?? [] as $tag): ?><span class="tag <?= category_class($tag, $tagColors[$tag] ?? null) ?>"><?= h($tag) ?></span><?php endforeach ?></td><?php break;
                                            case 'lists': ?><td><?php foreach ($row['list_ids'] ?? [] as $listId): if (!isset($listNames[$listId])) continue; ?><span class="list-name <?= category_class($listId, $listColors[$listId] ?? null) ?>"><?= h($listNames[$listId]) ?></span><?php endforeach ?></td><?php break;
                                        endswitch ?>
                                    <?php endforeach ?>
                                </tr>
                            <?php endforeach ?>
                            <?php if (!$result['items']): ?><tr><td colspan="<?= count($columns) + 1 ?>" class="empty">Aucun contact ne correspond à cette vue.</td></tr><?php endif ?>
                            </tbody>
                        </table>
                    </div>
                    <?= pagination($result, ['page' => 'views', 'id' => $current['id']]) ?>
                    <?php if (Views::canEdit($current, $me)): ?><section class="history"><h3>Historique</h3><?php audit_timeline(Audit::find(['entity' => 'view', 'entity_id' => $current['id']], 20)) ?></section><?php endif ?>
                <?php elseif (!$views): ?>
                    <p><a class="button" href="?page=views&amp;new=1">Créer une première vue</a></p>
                <?php endif ?>
            </section>
        </div>

        <?php if ($editing !== false):
            $view = $editing ?? ['id' => '', 'name' => '', 'shared' => true, 'columns' => Views::DEFAULT_COLUMNS, 'criteria' => Views::emptyCriteria()];
            $criteria = $view['criteria'] + Views::emptyCriteria();
            $cancel = '?page=views' . ($current ? '&id=' . urlencode($current['id']) : ''); ?>
        <dialog class="drawer drawer-wide" id="view-dialog" aria-labelledby="view-title" data-open data-close-href="<?= h($cancel) ?>">
            <div class="drawer-head">
                <h2 id="view-title" tabindex="-1" autofocus><?= $editing ? 'Modifier la vue' : 'Nouvelle vue' ?></h2>
                <a class="drawer-close" href="<?= h($cancel) ?>" aria-label="Fermer">×</a>
            </div>
            <form method="post" action="?page=views" class="stack">
                <input type="hidden" name="csrf" value="<?= h(Auth::csrf()) ?>"><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= h($view['id']) ?>">
                <label>Nom de la vue *<input name="name" required maxlength="120" value="<?= h($view['name']) ?>"<?= $editing ? '' : ' autofocus' ?>></label>

                <fieldset class="group"><legend>Critères sur le contact</legend>
                    <div class="stack">
                        <label>Texte <span class="hint">(email, nom, téléphone…)</span><input type="search" name="c[q]" value="<?= h($criteria['q']) ?>"></label>
                        <label>Liste<select name="c[list_id]"><option value="">Toutes les listes</option><?php foreach ($allLists as $list): ?><option value="<?= h($list['id']) ?>" <?= $criteria['list_id'] === $list['id'] ? 'selected' : '' ?>><?= h($list['name']) ?></option><?php endforeach ?></select></label>
                        <div class="tag-filters">
                            <?php tag_picker('c[tags_in][]', array_map('strval', array_keys($criteria['tags'], 'in', true)), $tags, $tagColors, 'Avec les tags', 'in') ?>
                            <label class="tag-mode">Si plusieurs tags « avec », le contact a<select name="c[tag_mode]"><option value="all">tous ces tags</option><option value="any" <?= $criteria['tag_mode'] === 'any' ? 'selected' : '' ?>>au moins un de ces tags</option></select></label>
                            <?php tag_picker('c[tags_out][]', array_map('strval', array_keys($criteria['tags'], 'out', true)), $tags, $tagColors, 'Sans les tags', 'out') ?>
                        </div>
                    </div>
                </fieldset>

                <fieldset class="group"><legend>Critères sur le compte</legend>
                    <div class="stack">
                        <fieldset class="segmented account-mode">
                            <legend class="label-like">Rattachement à un compte</legend>
                            <?php foreach (['' => 'Tous', 'with' => 'Avec un compte', 'without' => 'Sans compte'] as $value => $text): ?><label><input type="radio" name="c[account_mode]" value="<?= $value ?>" <?= $criteria['account_mode'] === $value ? 'checked' : '' ?>><span><?= $text ?></span></label><?php endforeach ?>
                        </fieldset>
                        <label>Nom du compte contient<input name="c[account_q]" value="<?= h($criteria['account_q']) ?>" placeholder="ex. mairie"></label>
                        <label>Ville <span class="hint">(plusieurs, séparées par des virgules)</span><input name="c[account_cities]" value="<?= h(implode(', ', $criteria['account_cities'])) ?>" list="account-cities"></label>
                        <datalist id="account-cities"><?php foreach ($crm->accountCities() as $city): ?><option value="<?= h($city) ?>"></option><?php endforeach ?></datalist>
                        <label class="checkbox"><input type="checkbox" name="c[account_has_website]" value="1" <?= $criteria['account_has_website'] ? 'checked' : '' ?>> Site web renseigné</label>
                        <label class="checkbox"><input type="checkbox" name="c[account_has_phone]" value="1" <?= $criteria['account_has_phone'] ? 'checked' : '' ?>> Téléphone du compte renseigné</label>
                        <p class="hint">Un critère sur le compte (nom, ville, site, téléphone) écarte les contacts sans compte.</p>
                    </div>
                </fieldset>

                <fieldset class="group"><legend>Colonnes affichées</legend>
                    <div class="checkbox-grid">
                        <label class="checkbox"><input type="checkbox" checked disabled> Contact</label>
                        <?php foreach (Views::COLUMNS as $column => $text): ?><label class="checkbox"><input type="checkbox" name="columns[]" value="<?= $column ?>" <?= in_array($column, $view['columns'], true) ? 'checked' : '' ?>> <?= h($text) ?></label><?php endforeach ?>
                    </div>
                </fieldset>

                <fieldset class="group"><legend>Visibilité</legend>
                    <label class="choice"><input type="radio" name="shared" value="1" <?= $view['shared'] ? 'checked' : '' ?>><span>Partagée<small>Visible par tous les utilisateurs ; seuls son auteur et les administrateurs la modifient.</small></span></label>
                    <label class="choice"><input type="radio" name="shared" value="0" <?= $view['shared'] ? '' : 'checked' ?>><span>Personnelle<small>Visible par vous seul.</small></span></label>
                </fieldset>

                <div class="form-actions"><button class="button" type="submit">Enregistrer la vue</button><a class="button ghost" href="<?= h($cancel) ?>">Annuler</a></div>
            </form>
            <?php if ($editing): ?>
                <div class="drawer-foot">
                    <form method="post" action="?page=views"><input type="hidden" name="csrf" value="<?= h(Auth::csrf()) ?>"><input type="hidden" name="action" value="duplicate"><input type="hidden" name="id" value="<?= h($editing['id']) ?>"><button class="link-button" type="submit">Dupliquer</button></form>
                    <form method="post" action="?page=views" onsubmit="return confirm('Supprimer cette vue ? Les contacts ne sont pas touchés.')"><input type="hidden" name="csrf" value="<?= h(Auth::csrf()) ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= h($editing['id']) ?>"><button class="danger-link" type="submit">Supprimer la vue</button></form>
                </div>
            <?php endif ?>
        </dialog>
        <?php endif ?>
        <?php
    }, 'views');
    exit;
}

if ($page === 'campaigns') {
    $campaigns = Campaigns::all();
    $currentId = trim((string) ($_GET['id'] ?? ''));
    try {
        $current = $currentId !== '' ? Campaigns::get($currentId) : ($campaigns[0] ?? null);
    } catch (CrmError $e) {
        flash('error', $e->getMessage());
        redirect('?page=campaigns');
    }
    $editing = isset($_GET['new']) ? null : (isset($_GET['edit']) && $current ? $current : false);
    $contactsById = array_column(store('contacts')->all(), null, 'id');
    $accountNames = $crm->accountNames();
    $users = array_map(fn($user) => Users::label($user), array_column(Users::all(), null, 'id'));
    $views = Views::visibleTo($me);

    render('Campagnes', function () use ($me, $campaigns, $current, $editing, $contactsById, $accountNames, $users, $views): void {
        $members = $current ? array_reverse($current['members']) : [];
        $page = max(1, (int) ($_GET['p'] ?? 1));
        $pages = max(1, (int) ceil(count($members) / 50));
        $page = min($page, $pages);
        $shown = array_slice($members, ($page - 1) * 50, 50);
        ?>
        <div class="page-header">
            <div><p class="eyebrow">Sélections de contacts</p><h1>Campagnes</h1></div>
            <div class="header-tools"><a class="button" href="?page=campaigns&amp;new=1<?= $current ? '&amp;id=' . urlencode($current['id']) : '' ?>">+ Nouvelle campagne</a></div>
        </div>
        <div class="views-layout">
            <nav class="views-nav" aria-label="Campagnes">
                <?php foreach (Campaigns::STATUSES as $status => $statusLabel):
                    $group = array_filter($campaigns, fn($campaign) => $campaign['status'] === $status);
                    if (!$group) continue; ?>
                    <p class="label-like"><?= h($statusLabel) ?></p>
                    <ul>
                        <?php foreach ($group as $campaign): $isCurrent = $current && $campaign['id'] === $current['id']; ?>
                            <li><a class="<?= $isCurrent ? 'active' : '' ?>" href="?page=campaigns&amp;id=<?= urlencode($campaign['id']) ?>"<?= $isCurrent ? ' aria-current="page"' : '' ?>>
                                <strong><?= h($campaign['name']) ?></strong><small class="muted"><?= count($campaign['members']) ?> contact(s)</small>
                            </a></li>
                        <?php endforeach ?>
                    </ul>
                <?php endforeach ?>
                <?php if (!$campaigns): ?><p class="muted">Aucune campagne. Une campagne rassemble des contacts venant d'une ou plusieurs vues, d'une recherche ou de fiches.</p><?php endif ?>
            </nav>

            <section class="views-result">
                <?php if ($current): ?>
                    <h2><?= h($current['name']) ?> <span class="role"><?= h(Campaigns::STATUSES[$current['status']]) ?></span></h2>
                    <?php if ($current['description'] !== ''): ?><p><?= nl2br(h($current['description'])) ?></p><?php endif ?>
                    <div class="toolbar">
                        <span class="muted"><?= count($members) ?> contact(s) · créée par <?= h($users[$current['owner_id']] ?? '?') ?> le <?= format_date($current['created_at']) ?></span>
                        <span class="header-tools">
                            <a class="button secondary" href="?page=campaigns&amp;id=<?= urlencode($current['id']) ?>&amp;edit=1">Modifier</a>
                            <a class="button secondary" href="?page=export&amp;campaign=<?= urlencode($current['id']) ?>">Exporter CSV</a>
                        </span>
                    </div>

                    <?php if ($current['status'] !== 'closed'): ?>
                        <form method="post" action="?page=campaigns" class="campaign-feed">
                            <input type="hidden" name="csrf" value="<?= h(Auth::csrf()) ?>"><input type="hidden" name="action" value="add_view"><input type="hidden" name="campaign_id" value="<?= h($current['id']) ?>">
                            <label>Alimenter depuis une vue<select name="view_id" required><option value="">Choisir une vue…</option><?php foreach ($views as $view): ?><option value="<?= h($view['id']) ?>"><?= h($view['name']) ?></option><?php endforeach ?></select></label>
                            <button class="button secondary" type="submit"<?= $views ? '' : ' disabled' ?>>Ajouter ses contacts</button>
                        </form>
                    <?php endif ?>

                    <?php if ($current['sources']): ?>
                        <details class="campaign-sources"><summary>Provenance (<?= count($current['sources']) ?> ajout(s))</summary>
                            <ul class="plain-list">
                                <?php foreach (array_reverse($current['sources']) as $source): ?>
                                    <li><?= (int) $source['added'] ?> contact(s) depuis <?= h($source['label'] ?: 'un ajout manuel') ?> <span class="muted">— <?= h($users[$source['by']] ?? '?') ?> · <?= format_date($source['at']) ?></span></li>
                                <?php endforeach ?>
                            </ul>
                        </details>
                    <?php endif ?>

                    <div class="table-card">
                        <table class="cards">
                            <thead><tr><th>Contact</th><th>Compte</th><th>Ajouté</th><th></th></tr></thead>
                            <tbody>
                            <?php foreach ($shown as $member): $contact = $contactsById[$member['contact_id']] ?? null; ?>
                                <tr>
                                    <td><?php if ($contact): ?><a href="?page=contacts&amp;edit=<?= urlencode($contact['id']) ?>#contact-form"><strong><?= h($contact['email']) ?></strong></a><br><span class="muted"><?= h(trim(($contact['first_name'] ?? '') . ' ' . ($contact['last_name'] ?? ''))) ?: '-' ?></span><?php else: ?><span class="muted">Contact supprimé</span><?php endif ?></td>
                                    <td data-label="Compte"><?= h($accountNames[$contact['account_id'] ?? ''] ?? '') ?: '-' ?></td>
                                    <td data-label="Ajouté"><?= format_date($member['added_at']) ?><br><span class="muted"><?= h($member['source']) ?></span></td>
                                    <td class="actions"><form method="post" action="?page=campaigns"><input type="hidden" name="csrf" value="<?= h(Auth::csrf()) ?>"><input type="hidden" name="action" value="remove_member"><input type="hidden" name="id" value="<?= h($current['id']) ?>"><input type="hidden" name="contact_id" value="<?= h($member['contact_id']) ?>"><button type="submit" class="danger-link">Retirer</button></form></td>
                                </tr>
                            <?php endforeach ?>
                            <?php if (!$members): ?><tr><td colspan="4" class="empty">Aucun contact. Alimentez la campagne depuis une vue, une recherche de contacts ou une fiche.</td></tr><?php endif ?>
                            </tbody>
                        </table>
                    </div>
                    <?= pagination(['page' => $page, 'pages' => $pages], ['page' => 'campaigns', 'id' => $current['id']]) ?>
                    <section class="history"><h3>Historique</h3><?php audit_timeline(Audit::find(['entity' => 'campaign', 'entity_id' => $current['id']], 20)) ?></section>
                <?php elseif (!$campaigns): ?>
                    <p><a class="button" href="?page=campaigns&amp;new=1">Créer une première campagne</a></p>
                <?php endif ?>
            </section>
        </div>

        <?php if ($editing !== false):
            $campaign = $editing ?? ['id' => '', 'name' => '', 'description' => '', 'status' => 'draft'];
            $cancel = '?page=campaigns' . ($current ? '&id=' . urlencode($current['id']) : ''); ?>
        <dialog class="drawer" id="campaign-edit" aria-labelledby="campaign-edit-title" data-open data-close-href="<?= h($cancel) ?>">
            <div class="drawer-head">
                <h2 id="campaign-edit-title" tabindex="-1" autofocus><?= $editing ? 'Modifier la campagne' : 'Nouvelle campagne' ?></h2>
                <a class="drawer-close" href="<?= h($cancel) ?>" aria-label="Fermer">×</a>
            </div>
            <form method="post" action="?page=campaigns" class="stack">
                <input type="hidden" name="csrf" value="<?= h(Auth::csrf()) ?>"><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= h($campaign['id']) ?>">
                <label>Nom *<input name="name" required maxlength="120" value="<?= h($campaign['name']) ?>"></label>
                <label>Description<textarea name="description" rows="4" maxlength="2000"><?= h($campaign['description']) ?></textarea></label>
                <fieldset><legend>Statut</legend>
                    <?php foreach (Campaigns::STATUSES as $status => $statusLabel): ?><label class="choice"><input type="radio" name="status" value="<?= $status ?>" <?= $campaign['status'] === $status ? 'checked' : '' ?>><span><?= h($statusLabel) ?><?php if ($status === 'closed'): ?><small>On ne peut plus y ajouter de contacts.</small><?php endif ?></span></label><?php endforeach ?>
                </fieldset>
                <div class="form-actions"><button class="button" type="submit">Enregistrer</button><a class="button ghost" href="<?= h($cancel) ?>">Annuler</a></div>
            </form>
            <?php if ($editing && Campaigns::canDelete($editing, $me)): ?>
                <div class="drawer-foot"><span></span><form method="post" action="?page=campaigns" onsubmit="return confirm('Supprimer cette campagne ? Les contacts ne sont pas touchés.')"><input type="hidden" name="csrf" value="<?= h(Auth::csrf()) ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= h($editing['id']) ?>"><button class="danger-link" type="submit">Supprimer la campagne</button></form></div>
            <?php endif ?>
        </dialog>
        <?php endif ?>
        <?php
    }, 'campaigns');
    exit;
}

if ($page === 'me') {
    $newKey = $_SESSION['new_api_key'] ?? null;
    unset($_SESSION['new_api_key']);
    $keys = ApiAccess::keysOf($me['id']);
    $usage = ApiAccess::usage($me);
    $logs = ApiAccess::recentLogs($me['id'], 30);
    render('Mon compte', function () use ($me, $newKey, $keys, $usage, $logs): void {
        $mcpUrl = base_url() . '/mcp.php';
        $apiUrl = base_url() . '/api.php/v1';
        $secret = $newKey['secret'] ?? 'VOTRE_CLE';
        ?>
        <div class="page-header"><div><p class="eyebrow"><?= h(Users::ROLES[$me['role']]) ?></p><h1>Mon compte</h1></div></div>
        <?php if ($me['email'] === 'admin'): ?><div class="alert alert-warning banner">Votre identifiant est encore « admin » : indiquez votre adresse email ci-dessous.</div><?php endif ?>

        <?php if ($newKey): ?>
            <section class="panel key-reveal">
                <h2>Votre nouvelle clé API</h2>
                <p>Copiez-la maintenant et gardez-la comme un mot de passe : elle ne sera plus jamais affichée.</p>
                <pre class="code" id="new-key"><?= h($newKey['secret']) ?></pre>
                <button class="button secondary" type="button" onclick="navigator.clipboard.writeText(document.getElementById('new-key').textContent);this.textContent='Copiée ✓'">Copier</button>
            </section>
        <?php endif ?>

        <section class="panel first" id="display">
            <h2>Affichage</h2>
            <form method="post" class="theme-choice">
                <input type="hidden" name="csrf" value="<?= h(Auth::csrf()) ?>"><input type="hidden" name="action" value="theme">
                <fieldset class="segmented">
                    <legend class="sr-only">Rendu de l'interface</legend>
                    <?php foreach (Users::THEMES as $theme => $label): ?><label><input type="radio" name="theme" value="<?= $theme ?>" <?= ($me['theme'] ?? 'auto') === $theme ? 'checked' : '' ?> onchange="this.form.requestSubmit()"><span><?= h($label) ?></span></label><?php endforeach ?>
                </fieldset>
                <noscript><button class="button secondary" type="submit">Appliquer</button></noscript>
            </form>
            <p class="muted">« Automatique » suit le réglage clair ou sombre de votre ordinateur ou de votre téléphone.</p>
        </section>

        <section class="panel" id="api-keys">
            <h2>Mes clés API</h2>
            <p class="muted">Une clé permet à Claude (ou à un script) d'agir sur le CRM en votre nom. Les actions sont journalisées et comptent dans votre quota.</p>
            <div class="table-card">
                <table><thead><tr><th>Nom</th><th>Droits</th><th>Créée</th><th>Dernière utilisation</th><th></th></tr></thead><tbody>
                <?php foreach ($keys as $key): ?>
                    <tr class="<?= $key['revoked_at'] ? 'revoked' : '' ?>"><td><strong><?= h($key['name']) ?></strong><br><code class="muted"><?= h($key['prefix']) ?>…</code></td>
                        <td><?= h(ApiAccess::SCOPES[$key['scope']]) ?></td><td><?= format_date($key['created_at']) ?></td><td><?= format_date($key['last_used_at']) ?></td>
                        <td class="actions"><?php if ($key['revoked_at']): ?><span class="muted">Révoquée</span><?php else: ?><form method="post" onsubmit="return confirm('Révoquer cette clé ? Les outils qui l\'utilisent cesseront de fonctionner.')"><input type="hidden" name="csrf" value="<?= h(Auth::csrf()) ?>"><input type="hidden" name="action" value="revoke_key"><input type="hidden" name="key_id" value="<?= h($key['id']) ?>"><button type="submit" class="danger-link">Révoquer</button></form><?php endif ?></td></tr>
                <?php endforeach ?>
                <?php if (!$keys): ?><tr><td colspan="5" class="empty">Aucune clé pour l'instant.</td></tr><?php endif ?>
                </tbody></table>
            </div>
            <form method="post" class="filters">
                <input type="hidden" name="csrf" value="<?= h(Auth::csrf()) ?>"><input type="hidden" name="action" value="create_key">
                <input name="name" placeholder="Nom de la clé (ex. Claude Desktop)" required>
                <select name="scope" aria-label="Droits"><?php foreach (ApiAccess::SCOPES as $scope => $label): ?><option value="<?= $scope ?>"><?= h($label) ?></option><?php endforeach ?></select>
                <button class="button" type="submit">Créer une clé</button>
            </form>
        </section>

        <section class="panel">
            <h2>Consommation</h2>
            <p>Cette heure : <strong><?= $usage['used_hour'] ?></strong> / <?= $usage['per_hour'] ?: '∞' ?> appels · Aujourd'hui : <strong><?= $usage['used_day'] ?></strong> / <?= $usage['per_day'] ?: '∞' ?> appels</p>
            <div class="table-card">
                <table><thead><tr><th>Date</th><th>Clé</th><th>Action</th><th>Résultat</th></tr></thead><tbody>
                <?php foreach ($logs as $log): ?>
                    <tr><td><?= format_date($log['at']) ?></td><td><?= h($log['key_name'] ?? '-') ?></td><td><code><?= h($log['action']) ?></code><?php if ($log['detail']): ?><br><span class="muted"><?= h($log['detail']) ?></span><?php endif ?></td><td><span class="status status-<?= $log['status'] < 400 ? 'ok' : 'ko' ?>"><?= (int) $log['status'] ?></span> <span class="muted"><?= (int) $log['ms'] ?> ms</span></td></tr>
                <?php endforeach ?>
                <?php if (!$logs): ?><tr><td colspan="4" class="empty">Aucun appel API.</td></tr><?php endif ?>
                </tbody></table>
            </div>
        </section>

        <?php if ($newKey): claude_setup($newKey['secret']); else: ?>
            <p class="muted">Pour brancher Claude avec une de vos clés : <a href="?page=api">Paramètres › API</a>.</p>
        <?php endif ?>

        <div class="list-layout">
            <section class="panel compact">
                <h2>Profil</h2>
                <form method="post" class="stack"><input type="hidden" name="csrf" value="<?= h(Auth::csrf()) ?>"><input type="hidden" name="action" value="profile">
                    <label>Nom<input name="name" value="<?= h($me['name']) ?>"></label>
                    <label>Email (identifiant de connexion)<input type="email" name="email" required value="<?= h($me['email'] === 'admin' ? '' : $me['email']) ?>"></label>
                    <button class="button" type="submit">Enregistrer</button></form>
            </section>
            <section class="panel compact" id="password">
                <h2>Mot de passe</h2>
                <form method="post" class="stack"><input type="hidden" name="csrf" value="<?= h(Auth::csrf()) ?>"><input type="hidden" name="action" value="password">
                    <label>Mot de passe actuel<input type="password" name="current" required autocomplete="current-password"></label>
                    <label>Nouveau (<?= Users::MIN_PASSWORD_LENGTH ?> caractères min.)<input type="password" name="password" minlength="<?= Users::MIN_PASSWORD_LENGTH ?>" required autocomplete="new-password"></label>
                    <label>Confirmation<input type="password" name="confirmation" required autocomplete="new-password"></label>
                    <button class="button" type="submit">Changer le mot de passe</button></form>
            </section>
        </div>
        <?php
    }, 'me');
    exit;
}

if ($page === 'users') {
    Auth::require_admin();
    $users = Users::all();
    $editId = trim((string) ($_GET['edit'] ?? ''));
    $edit = $editId !== '' ? Users::find($editId) : null;
    $editLogs = $edit ? ApiAccess::recentLogs($edit['id'], 30) : [];
    $keyCounts = [];
    foreach ($users as $user) {
        $keyCounts[$user['id']] = count(array_filter(ApiAccess::keysOf($user['id']), fn($key) => $key['revoked_at'] === null));
    }
    render('Utilisateurs', function () use ($users, $edit, $editLogs, $keyCounts, $me): void {
        $defaults = config();
        ?>
        <?php settings_tabs('users') ?>
        <p class="muted"><span class="role role-admin">Administrateur</span> gère les utilisateurs, les quotas, toutes les clés API et le journal d'audit, et peut agir en tant qu'un utilisateur. <span class="role role-user">Utilisateur</span> travaille sur les contacts, comptes, listes et tags, et gère ses propres clés API.</p>
        <p class="toolbar"><span class="muted"><?= count($users) ?> utilisateur(s)</span><?php if (!$edit): ?><button class="button mobile-only" type="button" onclick="openSheet('user-form', true)">+ Nouvel utilisateur</button><?php endif ?></p>
        <div class="list-layout">
            <div class="table-card">
                <table><thead><tr><th>Utilisateur</th><th>Rôle</th><th>API aujourd'hui</th><th>Clés</th><th>Dernière connexion</th></tr></thead><tbody>
                <?php foreach ($users as $user): $usage = ApiAccess::usage($user); ?>
                    <tr class="<?= $user['active'] ? '' : 'revoked' ?>"><td><a href="?page=users&amp;edit=<?= urlencode($user['id']) ?>"><strong><?= h(Users::label($user)) ?></strong></a><br><span class="muted"><?= h($user['email']) ?><?= $user['active'] ? '' : ' · désactivé' ?></span></td>
                        <td><span class="role role-<?= h($user['role']) ?>"><?= h(Users::ROLES[$user['role']]) ?></span></td>
                        <td><?= $usage['used_day'] ?> / <?= $usage['per_day'] ?: '∞' ?></td>
                        <td><?= $keyCounts[$user['id']] ?></td>
                        <td><?= format_date($user['last_login_at']) ?></td></tr>
                <?php endforeach ?>
                </tbody></table>
            </div>
            <section class="panel compact sheet<?= $edit ? ' is-open' : '' ?>" id="user-form">
                <a class="sheet-close" href="?page=users" onclick="return closeSheet(this)" aria-label="Fermer">×</a>
                <?php if ($edit): ?>
                    <h2><?= h(Users::label($edit)) ?> <span class="role role-<?= h($edit['role']) ?>"><?= h(Users::ROLES[$edit['role']]) ?></span></h2>
                    <?php if ($edit['role'] === 'user' && $edit['active']): ?>
                        <form method="post" class="impersonate-form" onsubmit="return confirm('Agir en tant que <?= h(addslashes(Users::label($edit))) ?> ? Vous verrez le CRM comme cette personne ; vos actions seront journalisées à son nom avec votre nom en mention.')"><input type="hidden" name="csrf" value="<?= h(Auth::csrf()) ?>"><input type="hidden" name="action" value="impersonate"><input type="hidden" name="id" value="<?= h($edit['id']) ?>"><button class="button secondary" type="submit">Agir en tant que <?= h(Users::label($edit)) ?></button></form>
                    <?php endif ?>
                    <form method="post" class="stack"><input type="hidden" name="csrf" value="<?= h(Auth::csrf()) ?>"><input type="hidden" name="action" value="update"><input type="hidden" name="id" value="<?= h($edit['id']) ?>">
                        <label>Nom<input name="name" value="<?= h($edit['name']) ?>"></label>
                        <label>Email<input name="email" required value="<?= h($edit['email']) ?>"></label>
                        <label>Rôle<select name="role"><?php foreach (Users::ROLES as $role => $label): ?><option value="<?= $role ?>" <?= $edit['role'] === $role ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach ?></select></label>
                        <label class="checkbox"><input type="checkbox" name="active" <?= $edit['active'] ? 'checked' : '' ?>> Compte actif <span class="muted">(désactiver révoque ses clés API)</span></label>
                        <label>Quota API par heure <span class="muted">(vide = <?= (int) $defaults['api_quota_per_hour'] ?>, 0 = illimité)</span><input type="number" min="0" name="quota_per_hour" value="<?= h($edit['quota_per_hour'] ?? '') ?>"></label>
                        <label>Quota API par jour <span class="muted">(vide = <?= (int) $defaults['api_quota_per_day'] ?>, 0 = illimité)</span><input type="number" min="0" name="quota_per_day" value="<?= h($edit['quota_per_day'] ?? '') ?>"></label>
                        <label>Nouveau mot de passe <span class="muted">(laisser vide pour ne pas changer)</span><input type="password" name="password" minlength="<?= Users::MIN_PASSWORD_LENGTH ?>" autocomplete="new-password"></label>
                        <div class="form-actions"><button class="button" type="submit">Enregistrer</button><a class="button ghost" href="?page=users">Nouveau compte</a></div>
                    </form>
                    <?php if ($edit['id'] !== $me['id']): ?>
                        <form method="post" onsubmit="return confirm('Supprimer ce compte et révoquer ses clés ? Les contacts qu\'il a créés sont conservés.')"><input type="hidden" name="csrf" value="<?= h(Auth::csrf()) ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= h($edit['id']) ?>"><button type="submit" class="danger-link">Supprimer le compte</button></form>
                    <?php endif ?>
                    <h3>Derniers appels API</h3>
                    <ul class="plain-list">
                        <?php foreach ($editLogs as $log): ?><li><span class="status status-<?= $log['status'] < 400 ? 'ok' : 'ko' ?>"><?= (int) $log['status'] ?></span> <code><?= h($log['action']) ?></code> <span class="muted"><?= format_date($log['at']) ?> · <?= h($log['key_name'] ?? '') ?></span></li><?php endforeach ?>
                        <?php if (!$editLogs): ?><li class="muted">Aucun appel.</li><?php endif ?>
                    </ul>
                    <section class="history"><h3>Activité (journal d'audit)</h3><?php audit_timeline(Audit::find(['actor_id' => $edit['id']], 20), true) ?>
                        <p><a href="?page=audit&amp;actor=<?= urlencode($edit['id']) ?>">Tout son journal →</a></p></section>
                <?php else: ?>
                    <h2>Nouveau compte</h2>
                    <form method="post" class="stack"><input type="hidden" name="csrf" value="<?= h(Auth::csrf()) ?>"><input type="hidden" name="action" value="create">
                        <label>Email *<input type="email" name="email" required></label>
                        <label>Nom<input name="name"></label>
                        <label>Rôle<select name="role"><option value="user">Utilisateur</option><option value="admin">Administrateur</option></select></label>
                        <label>Mot de passe initial * <span class="muted">(<?= Users::MIN_PASSWORD_LENGTH ?> caractères min.)</span><input type="text" name="password" minlength="<?= Users::MIN_PASSWORD_LENGTH ?>" required autocomplete="off"></label>
                        <button class="button" type="submit">Créer le compte</button>
                    </form>
                <?php endif ?>
            </section>
        </div>
        <?php
    }, 'settings');
    exit;
}

if ($page === 'tags') {
    $tags = $crm->tags();
    $tagColors = $crm->tagColors();
    render('Tags', function () use ($tags, $tagColors): void {
        settings_tabs('tags');
        ?>
        <p class="muted">Les tags se créent en les saisissant sur un contact. Choisissez ici leur couleur ; « Auto » garde une teinte déduite du nom.</p>
        <div class="table-card">
            <table class="cards"><thead><tr><th>Tag</th><th>Contacts</th><th>Couleur</th></tr></thead><tbody>
            <?php foreach ($tags as $tag => $count): ?>
                <tr><td><span class="tag <?= category_class($tag, $tagColors[$tag] ?? null) ?>"><strong><?= h($tag) ?></strong></span></td>
                    <td data-label="Contacts"><a href="?page=contacts&amp;tag=<?= urlencode($tag) ?>"><?= $count ?></a></td>
                    <td data-label="Couleur"><form method="post" onchange="this.requestSubmit()"><input type="hidden" name="csrf" value="<?= h(Auth::csrf()) ?>"><input type="hidden" name="tag" value="<?= h($tag) ?>"><?= color_picker('color', $tagColors[$tag] ?? null, $tag) ?><noscript><button class="button secondary" type="submit">OK</button></noscript></form></td></tr>
            <?php endforeach ?>
            <?php if (!$tags): ?><tr><td colspan="3" class="empty">Aucun tag pour l'instant.</td></tr><?php endif ?>
            </tbody></table>
        </div>
        <?php
    }, 'settings');
    exit;
}

if ($page === 'api') {
    $isAdmin = Auth::is_admin();
    $keys = $isAdmin ? ApiAccess::allKeys() : [];
    $logs = $isAdmin ? ApiAccess::recentLogs(null, 50) : [];
    $userLabels = array_map(fn($user) => Users::label($user), array_column(Users::all(), null, 'id'));
    render('API', function () use ($isAdmin, $keys, $logs, $userLabels): void {
        settings_tabs('api');
        $config = config();
        ?>
        <section class="panel first">
            <h2>Accès</h2>
            <p>Chaque utilisateur crée ses propres clés dans <a href="?page=me#api-keys">Mon compte</a> (pastille en haut à droite). Une clé est en lecture seule ou en lecture + écriture ; ses appels sont journalisés et comptent dans le quota de son propriétaire.</p>
            <p><strong>API REST :</strong> <code><?= h(base_url() . '/api.php/v1') ?></code> · <a href="<?= h(base_url() . '/api.php/v1') ?>" target="_blank">documentation</a><br>
               <strong>Serveur MCP :</strong> <code><?= h(base_url() . '/mcp.php') ?></code></p>
        </section>
        <?php claude_setup('VOTRE_CLE'); ?>
        <?php if ($isAdmin): ?>
            <section class="panel">
                <h2>Quotas par défaut</h2>
                <p class="muted">Appliqués à chaque utilisateur, sauf réglage particulier dans Utilisateurs. 0 = illimité.</p>
                <form method="post" class="filters"><input type="hidden" name="csrf" value="<?= h(Auth::csrf()) ?>"><input type="hidden" name="action" value="quotas">
                    <label>Appels par heure<input type="number" min="0" name="api_quota_per_hour" value="<?= (int) $config['api_quota_per_hour'] ?>"></label>
                    <label>Appels par jour<input type="number" min="0" name="api_quota_per_day" value="<?= (int) $config['api_quota_per_day'] ?>"></label>
                    <button class="button" type="submit">Enregistrer</button>
                </form>
            </section>
            <section class="panel">
                <h2>Toutes les clés</h2>
                <div class="table-card">
                    <table><thead><tr><th>Clé</th><th>Utilisateur</th><th>Droits</th><th>Dernière utilisation</th><th></th></tr></thead><tbody>
                    <?php foreach ($keys as $key): ?>
                        <tr class="<?= $key['revoked_at'] ? 'revoked' : '' ?>"><td><strong><?= h($key['name']) ?></strong><br><code class="muted"><?= h($key['prefix']) ?>…</code></td>
                            <td><?= h($userLabels[$key['user_id']] ?? 'supprimé') ?></td><td><?= h(ApiAccess::SCOPES[$key['scope']]) ?></td><td><?= format_date($key['last_used_at']) ?></td>
                            <td class="actions"><?php if ($key['revoked_at']): ?><span class="muted">Révoquée</span><?php else: ?><form method="post" onsubmit="return confirm('Révoquer cette clé ?')"><input type="hidden" name="csrf" value="<?= h(Auth::csrf()) ?>"><input type="hidden" name="action" value="revoke_key"><input type="hidden" name="key_id" value="<?= h($key['id']) ?>"><button type="submit" class="danger-link">Révoquer</button></form><?php endif ?></td></tr>
                    <?php endforeach ?>
                    <?php if (!$keys): ?><tr><td colspan="5" class="empty">Aucune clé.</td></tr><?php endif ?>
                    </tbody></table>
                </div>
            </section>
            <section class="panel">
                <h2>Journal des appels</h2>
                <div class="table-card">
                    <table><thead><tr><th>Date</th><th>Utilisateur</th><th>Action</th><th>Résultat</th></tr></thead><tbody>
                    <?php foreach ($logs as $log): ?>
                        <tr><td><?= format_date($log['at']) ?></td><td><?= h($userLabels[$log['user_id'] ?? ''] ?? '—') ?><br><span class="muted"><?= h($log['key_name'] ?? '') ?></span></td><td><code><?= h($log['action']) ?></code><?php if ($log['detail']): ?><br><span class="muted"><?= h($log['detail']) ?></span><?php endif ?></td><td><span class="status status-<?= $log['status'] < 400 ? 'ok' : 'ko' ?>"><?= (int) $log['status'] ?></span> <span class="muted"><?= (int) $log['ms'] ?> ms</span></td></tr>
                    <?php endforeach ?>
                    <?php if (!$logs): ?><tr><td colspan="4" class="empty">Aucun appel API.</td></tr><?php endif ?>
                    </tbody></table>
                </div>
            </section>
        <?php endif ?>
        <?php
    }, 'settings');
    exit;
}

if ($page === 'audit') {
    Auth::require_admin();
    $filters = ['entity' => (string) ($_GET['entity'] ?? ''), 'actor_id' => (string) ($_GET['actor'] ?? ''), 'channel' => (string) ($_GET['channel'] ?? '')];
    $offset = max(0, (int) ($_GET['offset'] ?? 0));
    $perPage = 50;
    $entries = Audit::find($filters, $perPage + 1, $offset);
    $hasMore = count($entries) > $perPage;
    $entries = array_slice($entries, 0, $perPage);
    $users = Users::all();
    render('Journal d\'audit', function () use ($filters, $offset, $perPage, $entries, $hasMore, $users): void {
        settings_tabs('audit');
        $query = array_filter(['page' => 'audit', 'entity' => $filters['entity'], 'actor' => $filters['actor_id'], 'channel' => $filters['channel']]);
        ?>
        <form class="filters" method="get"><input type="hidden" name="page" value="audit">
            <select name="entity" aria-label="Type"><option value="">Tous les types</option><?php foreach (Audit::ENTITIES as $key => $label): ?><option value="<?= $key ?>" <?= $filters['entity'] === $key ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach ?></select>
            <select name="actor" aria-label="Utilisateur"><option value="">Tous les utilisateurs</option><?php foreach ($users as $user): ?><option value="<?= h($user['id']) ?>" <?= $filters['actor_id'] === $user['id'] ? 'selected' : '' ?>><?= h(Users::label($user)) ?></option><?php endforeach ?></select>
            <select name="channel" aria-label="Canal"><option value="">Tous les canaux</option><?php foreach (Audit::CHANNELS as $key => $label): ?><option value="<?= $key ?>" <?= $filters['channel'] === $key ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach ?></select>
            <button class="button secondary" type="submit">Filtrer</button>
        </form>
        <?php audit_timeline($entries, true) ?>
        <nav class="pagination">
            <?php if ($offset > 0): ?><a href="?<?= h(http_build_query($query + ['offset' => max(0, $offset - $perPage)])) ?>">← Plus récents</a><?php endif ?>
            <?php if ($hasMore): ?><a href="?<?= h(http_build_query($query + ['offset' => $offset + $perPage])) ?>">Plus anciens →</a><?php endif ?>
        </nav>
        <?php
    }, 'settings');
    exit;
}

redirect('?page=contacts');
