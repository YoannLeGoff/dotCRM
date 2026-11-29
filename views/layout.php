<?php

declare(strict_types=1);

/** Onglets de la section Paramètres (roue dentée). */
function settings_tabs(string $current): void
{
    $tabs = ['tags' => 'Tags', 'lists' => 'Listes', 'users' => 'Utilisateurs', 'api' => 'API', 'audit' => 'Journal'];
    if (!Auth::is_admin()) {
        unset($tabs['users'], $tabs['audit']);
    }
    ?>
    <div class="page-header"><div><p class="eyebrow">Paramètres</p><h1><?= h($tabs[$current]) ?></h1></div></div>
    <nav class="tabs" aria-label="Paramètres">
        <?php foreach ($tabs as $page => $label): ?><a class="<?= $page === $current ? 'active' : '' ?>" href="?page=<?= $page ?>"<?= $page === $current ? ' aria-current="page"' : '' ?>><?= h($label) ?></a><?php endforeach ?>
    </nav>
    <?php
}

function render(string $title, callable $body, string $active = ''): void
{
    ?>
<!doctype html>
<?php $theme = Auth::user()['theme'] ?? 'auto'; ?>
<html lang="fr"<?= in_array($theme, ['light', 'dark'], true) ? ' data-theme="' . $theme . '"' : '' ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= h($title) ?> - dotCRM</title>
    <link rel="stylesheet" href="<?= asset_url('assets/app.css') ?>">
</head>
<body>
<aside class="sidebar">
    <a class="brand" href="?page=contacts"><?= logo_svg('dotCRM, accueil') ?></a>
    <nav aria-label="Menu principal">
        <a class="<?= $active === 'contacts' ? 'active' : '' ?>" href="?page=contacts">Contacts</a>
        <a class="<?= $active === 'accounts' ? 'active' : '' ?>" href="?page=accounts">Comptes</a>
        <a class="<?= $active === 'views' ? 'active' : '' ?>" href="?page=views">Vues</a>
        <a class="<?= $active === 'campaigns' ? 'active' : '' ?>" href="?page=campaigns">Campagnes</a>
        <a class="nav-icon <?= $active === 'settings' ? 'active' : '' ?>" href="?page=settings" aria-label="Paramètres" title="Paramètres"<?= $active === 'settings' ? ' aria-current="page"' : '' ?>><?= gear_svg() ?></a>
    </nav>
</aside>
<?php $user = Auth::user(); ?>
<details class="user-menu<?= $active === 'me' ? ' active' : '' ?>">
    <summary class="user-badge" aria-label="Mon compte : <?= h(Users::label($user)) ?>" title="<?= h(Users::label($user)) ?>"><?= h(user_initials($user)) ?></summary>
    <div class="user-menu-panel">
        <p class="user-menu-name"><strong><?= h(Users::label($user)) ?></strong><br><span class="muted"><?= h($user['email']) ?> · <?= h(Users::ROLES[$user['role']]) ?></span></p>
        <a href="?page=me">Mon compte</a>
        <a href="?page=me#password">Changer mon mot de passe</a>
        <a href="?page=me#api-keys">Mes clés API</a>
        <?php if (!Auth::is_impersonating()): ?>
        <form method="post" action="index.php?page=me" class="user-menu-theme">
            <input type="hidden" name="csrf" value="<?= h(Auth::csrf()) ?>"><input type="hidden" name="action" value="theme">
            <input type="hidden" name="return" value="<?= h('?' . http_build_query($_GET)) ?>">
            <span class="muted">Affichage</span>
            <span class="segmented">
                <?php foreach (Users::THEMES as $value => $label): ?><label title="<?= h($label) ?>"><input type="radio" name="theme" value="<?= $value ?>" <?= $theme === $value ? 'checked' : '' ?> onchange="this.form.requestSubmit()"><span><?= $value === 'auto' ? 'Auto' : h($label) ?></span></label><?php endforeach ?>
            </span>
        </form>
        <?php endif ?>
        <form method="post" action="index.php?page=logout">
            <input type="hidden" name="csrf" value="<?= h(Auth::csrf()) ?>">
            <button class="link-button" type="submit">Se déconnecter</button>
        </form>
    </div>
</details>
<?php if ($impersonator = Auth::impersonator()): ?>
<div class="impersonation-banner" role="status">
    <span>Vous agissez en tant que <strong><?= h(Users::label(Auth::user())) ?></strong> (connecté : <?= h(Users::label($impersonator)) ?>).</span>
    <form method="post" action="index.php?page=impersonate_stop"><input type="hidden" name="csrf" value="<?= h(Auth::csrf()) ?>"><button class="button" type="submit">Revenir à mon compte</button></form>
</div>
<?php endif ?>
<main class="main">
    <?php
    $success = flash('success');
    $error = flash('error');
    if ($success): ?><div class="alert alert-success"><?= h($success) ?></div><?php endif;
    if ($error): ?><div class="alert alert-error"><?= h($error) ?></div><?php endif;
    $body();
    ?>
</main>
<script>
// Panneaux d'édition : plein écran sur mobile (voir .sheet dans app.css), panneau classique sur ordinateur
const isSmallScreen = () => matchMedia('(max-width: 900px)').matches;
function openSheet(id, onlyOnSmallScreen = false) {
    const sheet = document.getElementById(id);
    if (!sheet || (onlyOnSmallScreen && !isSmallScreen())) return;
    sheet.classList.add('is-open');
    sheet.dataset.openedByScript = '1';
    if (sheet.tagName === 'DETAILS') sheet.open = true;
    if (!isSmallScreen()) sheet.scrollIntoView({behavior: 'smooth'});
    sheet.querySelector('input:not([type=hidden]), select, textarea')?.focus({preventScroll: true});
}
function closeSheet(link) {
    const sheet = link.closest('.sheet');
    if (!sheet.dataset.openedByScript) return true; // ouvert par l'URL (?edit=…) : on revient à la liste
    sheet.classList.remove('is-open');
    delete sheet.dataset.openedByScript;
    if (sheet.tagName === 'DETAILS') sheet.open = false;
    return false;
}
// Messages (enregistré, erreur…) : visibles dans le panneau ouvert, sinon ils seraient cachés derrière
const openedSheet = document.querySelector('.sheet.is-open');
if (openedSheet && isSmallScreen()) {
    const title = openedSheet.querySelector(':scope > summary, :scope > h2');
    document.querySelectorAll('.main > .alert').forEach((alert) => title ? title.after(alert) : openedSheet.prepend(alert));
}
// Panneaux modaux (<dialog class="drawer">) : import CSV, édition de vue
function openDialog(id) {
    document.getElementById(id)?.showModal();
}
document.querySelectorAll('dialog.drawer[data-open]').forEach((dialog) => dialog.showModal());
document.querySelectorAll('dialog.drawer[data-close-href]').forEach((dialog) => {
    // Échap sur un éditeur ouvert par l'URL : on revient à la page sans le paramètre d'édition
    dialog.addEventListener('cancel', (event) => { event.preventDefault(); location.href = dialog.dataset.closeHref; });
});
// Champs « étiquettes » de tags (Avec / Sans) : la liste déroulante ajoute une étiquette, × la retire
function tagPickerSync(form) {
    const chosen = new Set([...form.querySelectorAll('.tag-picker .chip')].map((chip) => chip.dataset.tag));
    form.querySelectorAll('.tag-picker select option[value]:not([value=""])').forEach((option) => { option.disabled = option.hidden = chosen.has(option.value); });
}
document.querySelectorAll('.tag-picker').forEach((picker) => {
    const form = picker.closest('form');
    const select = picker.querySelector('select');
    const changed = () => { tagPickerSync(form); if (picker.hasAttribute('data-autosubmit')) form.requestSubmit(); };
    select.addEventListener('change', () => {
        const option = select.selectedOptions[0];
        if (!option || option.value === '') return;
        const chip = document.createElement('span');
        chip.className = 'chip' + (picker.dataset.kind === 'out' ? ' chip-out' : '');
        chip.dataset.tag = option.value;
        const label = document.createElement('span');
        label.className = 'tag ' + option.dataset.class;
        label.textContent = option.value;
        const input = Object.assign(document.createElement('input'), {type: 'hidden', name: picker.dataset.name, value: option.value});
        const remove = Object.assign(document.createElement('button'), {type: 'button', textContent: '×'});
        remove.setAttribute('aria-label', 'Retirer ' + option.value);
        chip.append(label, input, remove);
        picker.querySelector('.tag-picker-chips').append(chip);
        select.value = '';
        changed();
    });
    picker.addEventListener('click', (event) => {
        const button = event.target.closest('.chip button');
        if (!button) return;
        button.closest('.chip').remove();
        select.focus();
        changed();
    });
    tagPickerSync(form);
});
// Menu de la pastille : se ferme au clic ailleurs ou avec Échap
document.addEventListener('click', (event) => {
    const menu = document.querySelector('.user-menu[open]');
    if (menu && !menu.contains(event.target)) menu.open = false;
});
document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') document.querySelector('.user-menu[open]')?.removeAttribute('open');
});
document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && isSmallScreen()) document.querySelector('.sheet.is-open .sheet-close')?.click();
});
</script>
</body>
</html>
    <?php
}
