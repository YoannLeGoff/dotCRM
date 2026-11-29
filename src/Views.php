<?php

declare(strict_types=1);

/**
 * Vues enregistrées (data/views.json) : recherche croisée contacts + comptes, avec un nom,
 * des colonnes et une visibilité (partagée avec tous les utilisateurs ou personnelle).
 * Une vue partagée est visible de tous ; seul son auteur ou un administrateur la modifie.
 */
final class Views
{
    /** Colonnes proposées en plus du contact (toujours affiché). */
    public const COLUMNS = [
        'account' => 'Compte', 'city' => 'Ville', 'tags' => 'Tags', 'lists' => 'Listes',
        'phone' => 'Téléphone', 'website' => 'Site web', 'account_phone' => 'Tél. du compte',
    ];
    public const DEFAULT_COLUMNS = ['account', 'city', 'tags'];
    private const ACCOUNT_MODES = ['', 'with', 'without'];

    /** Vues visibles par l'utilisateur : partagées d'abord, puis les siennes, par nom. */
    public static function visibleTo(array $user): array
    {
        $views = array_values(array_filter(store('views')->all(), fn($view) => $view['shared'] || $view['owner_id'] === $user['id']));
        usort($views, fn($a, $b) => [$b['shared'], mb_strtolower($a['name'])] <=> [$a['shared'], mb_strtolower($b['name'])]);
        return $views;
    }

    public static function get(string $id, array $user): array
    {
        $view = store('views')->find($id);
        if (!$view || (!$view['shared'] && $view['owner_id'] !== $user['id'])) {
            throw new CrmError('view_not_found', 'Vue introuvable.', 404);
        }
        return $view;
    }

    public static function canEdit(array $view, array $user): bool
    {
        return $view['owner_id'] === $user['id'] || $user['role'] === 'admin';
    }

    /** Crée ($id null) ou modifie une vue. $data : name, shared, columns[], criteria[]. */
    public static function save(?string $id, array $data, array $user): array
    {
        $name = mb_substr(trim((string) ($data['name'] ?? '')), 0, 120);
        if ($name === '') {
            throw new CrmError('validation_error', 'Le nom de la vue est obligatoire.', 422);
        }
        $columns = array_values(array_intersect(array_keys(self::COLUMNS), array_map('strval', (array) ($data['columns'] ?? []))));
        $fields = [
            'name' => $name,
            'shared' => !empty($data['shared']),
            'columns' => $columns,
            'criteria' => self::cleanCriteria((array) ($data['criteria'] ?? [])),
        ];
        $before = $after = null;
        store('views')->mutate(function (array &$rows) use ($id, $fields, $user, &$before, &$after): void {
            foreach ($rows as $row) {
                if ($row['id'] !== $id && mb_strtolower($row['name']) === mb_strtolower($fields['name'])
                    && ($row['shared'] || $row['owner_id'] === $user['id']) && ($fields['shared'] || $row['owner_id'] === $user['id'])) {
                    throw new CrmError('view_already_exists', "Une vue porte déjà ce nom : {$fields['name']}", 409);
                }
            }
            if ($id === null) {
                $after = ['id' => new_id('v')] + $fields + ['owner_id' => $user['id'], 'created_at' => now(), 'updated_at' => now(), 'updated_by' => $user['id']];
                $rows[] = $after;
                return;
            }
            foreach ($rows as $i => $row) {
                if ($row['id'] === $id) {
                    if (!$row['shared'] && $row['owner_id'] !== $user['id']) {
                        break;
                    }
                    if (!self::canEdit($row, $user)) {
                        throw new CrmError('forbidden', 'Seul l\'auteur de cette vue ou un administrateur peut la modifier.', 403);
                    }
                    $before = $row;
                    $rows[$i] = $after = array_merge($row, $fields, ['updated_at' => now(), 'updated_by' => $user['id']]);
                    return;
                }
            }
            throw new CrmError('view_not_found', 'Vue introuvable.', 404);
        });
        Audit::record($before ? 'update' : 'create', 'view', $after['id'], $after['name'], Audit::diff($before ?? [], $after));
        return $after;
    }

    public static function delete(string $id, array $user): void
    {
        $view = self::get($id, $user);
        if (!self::canEdit($view, $user)) {
            throw new CrmError('forbidden', 'Seul l\'auteur de cette vue ou un administrateur peut la supprimer.', 403);
        }
        store('views')->delete($id);
        Audit::record('delete', 'view', $id, $view['name'], Audit::diff($view, []));
    }

    /** Filtres de Crm::searchContacts() correspondant aux critères d'une vue. */
    public static function filters(array $view): array
    {
        $criteria = $view['criteria'];
        return [
            'q' => $criteria['q'],
            'list_id' => $criteria['list_id'],
            'tags' => array_map('strval', array_keys($criteria['tags'], 'in', true)),
            'exclude_tags' => array_map('strval', array_keys($criteria['tags'], 'out', true)),
            'tag_mode' => $criteria['tag_mode'],
            'account_mode' => $criteria['account_mode'],
            'account_q' => $criteria['account_q'],
            'account_cities' => $criteria['account_cities'],
            'account_has_website' => $criteria['account_has_website'],
            'account_has_phone' => $criteria['account_has_phone'],
        ];
    }

    /** Critères vides (nouvelle vue). */
    public static function emptyCriteria(): array
    {
        return self::cleanCriteria([]);
    }

    private static function cleanCriteria(array $criteria): array
    {
        $tags = [];
        foreach ((array) ($criteria['tags'] ?? []) as $tag => $state) {
            $tag = mb_substr(trim((string) $tag), 0, 64);
            if ($tag !== '' && in_array($state, ['in', 'out'], true)) {
                $tags[$tag] = $state;
            }
        }
        $cities = $criteria['account_cities'] ?? [];
        $cities = array_slice(array_values(array_unique(is_array($cities) ? array_filter(array_map(fn($c) => trim((string) $c), $cities)) : split_list((string) $cities))), 0, 50);
        $accountMode = (string) ($criteria['account_mode'] ?? '');
        return [
            'q' => mb_substr(trim((string) ($criteria['q'] ?? '')), 0, 120),
            'list_id' => trim((string) ($criteria['list_id'] ?? '')),
            'tags' => $tags,
            'tag_mode' => ($criteria['tag_mode'] ?? '') === 'any' ? 'any' : 'all',
            'account_mode' => in_array($accountMode, self::ACCOUNT_MODES, true) ? $accountMode : '',
            'account_q' => mb_substr(trim((string) ($criteria['account_q'] ?? '')), 0, 120),
            'account_cities' => $cities,
            'account_has_website' => !empty($criteria['account_has_website']),
            'account_has_phone' => !empty($criteria['account_has_phone']),
        ];
    }
}
