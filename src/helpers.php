<?php

declare(strict_types=1);

function h(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirect(string $path): never
{
    header('Location: ' . $path);
    exit;
}

function flash(string $key, ?string $message = null): ?string
{
    if ($message !== null) {
        $_SESSION['flash'][$key] = $message;
        return null;
    }
    $value = $_SESSION['flash'][$key] ?? null;
    unset($_SESSION['flash'][$key]);
    return $value;
}

function new_id(string $prefix): string
{
    return $prefix . '_' . bin2hex(random_bytes(8));
}

function now(): string
{
    return (new DateTimeImmutable('now'))->format(DATE_ATOM);
}

function normalize_email(string $email): string
{
    return strtolower(trim($email));
}

function validate_email(string $email): bool
{
    return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}


/** Découpe "a, b ,c" en ['a','b','c'] sans doublons ni vides. */
function split_list(string $value): array
{
    return array_values(array_unique(array_filter(array_map('trim', explode(',', $value)), fn($item) => $item !== '')));
}

/**
 * Logo dotCRM en SVG. Les lettres prennent la couleur du texte (currentColor),
 * la bille reste rose fluo (couleur de marque). Taille : hauteur 1em, réglée en CSS.
 */
function logo_svg(string $label = 'dotCRM'): string
{
    return '<svg class="logo" viewBox="0 0 400 120" role="img" aria-label="' . h($label) . '">'
        . '<g fill="currentColor" fill-rule="evenodd">'
        . '<path d="M10 0H116A10 10 0 0 1 126 10V44H76A16 16 0 0 0 76 76H126V110A10 10 0 0 1 116 120H10A10 10 0 0 1 0 110V10A10 10 0 0 1 10 0Z"/>'
        . '<path d="M142 0H240A10 10 0 0 1 250 10V46Q250 58 238 64L250 120H212L200 78H170V120H142A10 10 0 0 1 132 110V10A10 10 0 0 1 142 0ZM170 30H203A9 9 0 0 1 203 48H170Z"/>'
        . '<path d="M266 0H316L328 34L340 0H390A10 10 0 0 1 400 10V110A10 10 0 0 1 390 120H366V42L345 120H311L290 42V120H266A10 10 0 0 1 256 110V10A10 10 0 0 1 266 0Z"/>'
        . '</g><circle class="logo-dot" cx="76" cy="60" r="13"/></svg>';
}

/**
 * Classe CSS de catégorie (cat-0 à cat-9) pour un tag ou une liste.
 * Stable : une même clé donne toujours la même couleur. 5 teintes × 2 formes (pastille, anneau).
 * Ces couleurs sont réservées aux catégories : jamais celles de la marque ni des états.
 */
/** Classe de couleur d'une liste ou d'un tag : la couleur choisie (0-9) sinon une teinte déduite du nom. */
function category_class(string $key, ?int $color = null): string
{
    return 'cat-' . ($color !== null && $color >= 0 && $color <= 9 ? $color : crc32(mb_strtolower(trim($key))) % 10);
}

/** Neutralise les cellules qu'Excel interpréterait comme des formules (injection CSV). */
function csv_safe(mixed $value): string
{
    $value = (string) $value;
    return $value !== '' && strpbrk($value[0], "=+-@\t\r") !== false ? "'" . $value : $value;
}

/** Roue dentée (icône « Paramètres »), trait seul, couleur du texte. */
function gear_svg(): string
{
    return '<svg class="icon" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . '<path d="M12.22 2h-.44a2 2 0 0 0-2 2v.18a2 2 0 0 1-1 1.73l-.43.25a2 2 0 0 1-2 0l-.15-.08a2 2 0 0 0-2.73.73l-.22.38a2 2 0 0 0 .73 2.73l.15.1a2 2 0 0 1 1 1.72v.51a2 2 0 0 1-1 1.74l-.15.09a2 2 0 0 0-.73 2.73l.22.38a2 2 0 0 0 2.73.73l.15-.08a2 2 0 0 1 2 0l.43.25a2 2 0 0 1 1 1.73V20a2 2 0 0 0 2 2h.44a2 2 0 0 0 2-2v-.18a2 2 0 0 1 1-1.73l.43-.25a2 2 0 0 1 2 0l.15.08a2 2 0 0 0 2.73-.73l.22-.39a2 2 0 0 0-.73-2.73l-.15-.08a2 2 0 0 1-1-1.74v-.5a2 2 0 0 1 1-1.74l.15-.09a2 2 0 0 0 .73-2.73l-.22-.38a2 2 0 0 0-2.73-.73l-.15.08a2 2 0 0 1-2 0l-.43-.25a2 2 0 0 1-1-1.73V4a2 2 0 0 0-2-2z"/>'
        . '<circle cx="12" cy="12" r="3"/></svg>';
}

/** Initiales pour la pastille utilisateur (« Yoann Le Goff » -> « YL », « admin » -> « A »). */
function user_initials(?array $user): string
{
    $source = trim((string) (($user['name'] ?? '') !== '' ? $user['name'] : strtok((string) ($user['email'] ?? '?'), '@')));
    $words = preg_split('/[\s._-]+/u', $source, -1, PREG_SPLIT_NO_EMPTY) ?: ['?'];
    $initials = mb_substr($words[0], 0, 1) . (isset($words[1]) ? mb_substr($words[1], 0, 1) : '');
    return mb_strtoupper($initials);
}

/** Icône « importer » (flèche vers le haut dans un bac), en currentColor. */
function upload_svg(): string
{
    return '<svg class="icon" viewBox="0 0 14 14" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="M7 10V1.5M3.5 5 7 1.5 10.5 5M1.5 9.5v3h11v-3"/></svg>';
}

/** Adresse d'un fichier statique avec sa date de modification (?v=…) : le navigateur recharge le fichier après chaque publication. */
function asset_url(string $path): string
{
    $file = CRM_ROOT . '/' . ltrim($path, '/');
    return h($path . (is_file($file) ? '?v=' . filemtime($file) : ''));
}
