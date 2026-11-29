<?php

declare(strict_types=1);

/** Erreur métier : code stable (pour l'API), message lisible, statut HTTP. */
final class CrmError extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 400)
    {
        parent::__construct($message);
    }
}

/**
 * Règles métier des comptes, contacts et listes, partagées par l'interface web, l'API REST et le serveur MCP.
 * Les écritures se font dans JsonStore::mutate() pour que la vérification (ex. email unique)
 * et l'écriture soient faites sous le même verrou.
 */
final class Crm
{
    public const CONTACT_FIELDS = ['email', 'first_name', 'last_name', 'phone'];
    public const ACCOUNT_FIELDS = ['name', 'website', 'phone', 'city', 'description'];
    /** Champs de texte long (2 000 caractères). */
    private const LONG_FIELDS = ['description'];
    /** Types d'entrées du fil d'activité saisies à la main. */
    public const NOTE_TYPES = ['comment' => 'Commentaire', 'call' => 'Appel', 'email' => 'Email', 'meeting' => 'Rendez-vous'];
    private const NOTE_MAX_LENGTH = 4000;
    /** Teintes des listes et des tags (classes CSS cat-0 … cat-9) ; null = choisie automatiquement d'après le nom. */
    public const COLORS = [
        0 => 'Indigo', 1 => 'Violet', 2 => 'Pourpre', 3 => 'Sarcelle', 4 => 'Olive',
        5 => 'Indigo (anneau)', 6 => 'Violet (anneau)', 7 => 'Pourpre (anneau)', 8 => 'Sarcelle (anneau)', 9 => 'Olive (anneau)',
    ];
    private const MAX_FIELD_LENGTH = 255;
    private const MAX_PER_PAGE = 100;

    public function __construct(private JsonStore $contacts, private JsonStore $lists, private JsonStore $accounts, private JsonStore $tagColors, private JsonStore $notes)
    {
    }

    // ---------- Couleurs ----------

    /** Valide une couleur : entier 0-9, ou null / chaîne vide pour « automatique ». */
    public static function cleanColor(mixed $color): ?int
    {
        if ($color === null || $color === '') {
            return null;
        }
        if (!is_numeric($color) || !isset(self::COLORS[(int) $color])) {
            throw new CrmError('validation_error', 'Couleur inconnue : choisissez un nombre de 0 à 9 (ou vide pour automatique).', 422);
        }
        return (int) $color;
    }

    /** @return array<string,int> tag => couleur choisie */
    public function tagColors(): array
    {
        return $this->tagColors->all();
    }

    public function setTagColor(string $tag, mixed $color): void
    {
        $tag = trim($tag);
        if ($tag === '') {
            throw new CrmError('validation_error', 'Tag manquant.', 422);
        }
        $color = self::cleanColor($color);
        $before = null;
        $this->tagColors->mutate(function (array &$rows) use ($tag, $color, &$before): void {
            $before = $rows[$tag] ?? null;
            if ($color === null) {
                unset($rows[$tag]);
            } else {
                $rows[$tag] = $color;
            }
        });
        Audit::record('update', 'tag', $tag, $tag, Audit::diff(['color' => $before], ['color' => $color]));
    }

    // ---------- Fil d'activité : commentaires, appels, emails, rendez-vous ----------

    /**
     * Ajoute une entrée au fil d'activité d'un contact ou d'un compte. Une entrée n'est jamais modifiée ensuite.
     * @param string $entity contact | account
     */
    public function addNote(string $entity, string $entityId, string $type, string $text, ?string $userId): array
    {
        return $this->addNotes([['entity' => $entity, 'entity_id' => $entityId, 'type' => $type, 'text' => $text]], $userId)[0];
    }

    /** Ajout groupé (import CSV) : une seule écriture. @return array les entrées créées */
    public function addNotes(array $items, ?string $userId): array
    {
        $created = [];
        foreach ($items as $item) {
            $entity = (string) ($item['entity'] ?? '');
            $entityId = trim((string) ($item['entity_id'] ?? ''));
            $type = (string) ($item['type'] ?? 'comment');
            $text = trim(str_replace("\r\n", "\n", (string) ($item['text'] ?? '')));
            if (!in_array($entity, ['contact', 'account'], true)) {
                throw new CrmError('validation_error', 'Le fil d\'activité concerne un contact ou un compte.', 422);
            }
            $target = $entity === 'contact' ? $this->contacts->find($entityId) : $this->accounts->find($entityId);
            if (!$target) {
                throw new CrmError($entity . '_not_found', ($entity === 'contact' ? 'Contact' : 'Compte') . " introuvable : {$entityId}", 404);
            }
            if (!isset(self::NOTE_TYPES[$type])) {
                throw new CrmError('validation_error', 'Type inconnu : ' . implode(', ', array_keys(self::NOTE_TYPES)) . '.', 422);
            }
            if ($text === '') {
                throw new CrmError('validation_error', 'Le texte est vide.', 422);
            }
            if (mb_strlen($text) > self::NOTE_MAX_LENGTH) {
                throw new CrmError('validation_error', 'Le texte dépasse ' . self::NOTE_MAX_LENGTH . ' caractères.', 422);
            }
            $created[] = [
                'id' => new_id('n'), 'entity' => $entity, 'entity_id' => $entityId, 'type' => $type, 'text' => $text,
                'author_id' => $userId, 'created_at' => now(), '_label' => $entity === 'contact' ? $target['email'] : $target['name'],
            ];
        }
        if (!$created) {
            return [];
        }
        $this->notes->mutate(function (array &$rows) use ($created): void {
            foreach ($created as $note) {
                $rows[] = array_diff_key($note, ['_label' => 1]);
            }
        });
        foreach ($created as $i => $note) {
            Audit::record('create', 'note', $note['id'], self::NOTE_TYPES[$note['type']] . ' sur ' . $note['_label'],
                ['text' => [null, $note['text']]], $note['entity'] . ':' . $note['entity_id']);
            unset($created[$i]['_label']);
        }
        return array_values($created);
    }

    /** Entrées du fil d'un contact ou d'un compte, les plus récentes d'abord. */
    public function notesFor(string $entity, string $entityId, int $limit = 200): array
    {
        $notes = array_values(array_filter($this->notes->all(), fn($note) => $note['entity'] === $entity && $note['entity_id'] === $entityId));
        usort($notes, fn($a, $b) => strcmp($b['created_at'], $a['created_at']));
        return array_slice($notes, 0, $limit);
    }

    // ---------- Comptes (organisations) ----------

    /** Comptes triés par nom, avec le nombre de contacts. Filtre optionnel sur le nom/ville/site. */
    public function allAccounts(string $search = ''): array
    {
        $counts = [];
        foreach ($this->contacts->all() as $row) {
            if (!empty($row['account_id'])) {
                $counts[$row['account_id']] = ($counts[$row['account_id']] ?? 0) + 1;
            }
        }
        $search = mb_strtolower(trim($search));
        $accounts = [];
        foreach ($this->accounts->all() as $account) {
            $haystack = mb_strtolower(implode(' ', [$account['name'], $account['city'] ?? '', $account['website'] ?? '']));
            if ($search === '' || str_contains($haystack, $search)) {
                $accounts[] = $account + ['contact_count' => $counts[$account['id']] ?? 0];
            }
        }
        usort($accounts, fn($a, $b) => strcasecmp($a['name'], $b['name']));
        return $accounts;
    }

    /** @return array<string,string> id => nom */
    public function accountNames(): array
    {
        return array_column($this->accounts->all(), 'name', 'id');
    }

    public function getAccount(string $id): array
    {
        foreach ($this->allAccounts() as $account) {
            if ($account['id'] === $id) {
                return $account;
            }
        }
        throw new CrmError('account_not_found', "Compte introuvable : {$id}", 404);
    }

    public function findAccountByName(string $name): ?array
    {
        foreach ($this->accounts->all() as $account) {
            if (mb_strtolower($account['name']) === mb_strtolower(trim($name))) {
                return $account;
            }
        }
        return null;
    }

    public function createAccount(array $data, ?string $userId): array
    {
        $fields = $this->cleanAccountData($data);
        if (($fields['name'] ?? '') === '') {
            throw new CrmError('validation_error', 'Le nom du compte est obligatoire.', 422);
        }
        $created = null;
        $this->accounts->mutate(function (array &$rows) use ($fields, $userId, &$created): void {
            $this->assertAccountNameAvailable($rows, $fields['name'], null);
            $created = array_merge(['id' => new_id('a')], array_fill_keys(self::ACCOUNT_FIELDS, ''), $fields, [
                'created_at' => now(), 'updated_at' => now(), 'created_by' => $userId, 'updated_by' => $userId,
            ]);
            $rows[] = $created;
        });
        Audit::record('create', 'account', $created['id'], $created['name'], Audit::diff([], $created));
        return $created + ['contact_count' => 0];
    }

    public function updateAccount(string $id, array $data, ?string $userId): array
    {
        $fields = $this->cleanAccountData($data);
        if (array_key_exists('name', $fields) && $fields['name'] === '') {
            throw new CrmError('validation_error', 'Le nom du compte est obligatoire.', 422);
        }
        $before = $after = null;
        $this->accounts->mutate(function (array &$rows) use ($id, $fields, $userId, &$before, &$after): void {
            $index = $this->indexOf($rows, $id) ?? throw new CrmError('account_not_found', "Compte introuvable : {$id}", 404);
            if (isset($fields['name'])) {
                $this->assertAccountNameAvailable($rows, $fields['name'], $id);
            }
            $before = $rows[$index];
            $rows[$index] = $after = array_merge($rows[$index], $fields, ['updated_at' => now(), 'updated_by' => $userId]);
        });
        Audit::record('update', 'account', $id, $after['name'], Audit::diff($before, $after));
        return $this->getAccount($id);
    }

    /** Supprime le compte ; ses contacts sont conservés et détachés (account_id = null). */
    public function deleteAccount(string $id, ?string $userId): void
    {
        $account = $this->accounts->find($id) ?? throw new CrmError('account_not_found', "Compte introuvable : {$id}", 404);
        $this->accounts->delete($id);
        $detached = [];
        $this->contacts->mutate(function (array &$rows) use ($id, $userId, &$detached): void {
            foreach ($rows as &$row) {
                if (($row['account_id'] ?? null) === $id) {
                    $row['account_id'] = null;
                    $row['updated_at'] = now();
                    $row['updated_by'] = $userId;
                    $detached[] = $row;
                }
            }
            unset($row);
        });
        Audit::record('delete', 'account', $id, $account['name'], Audit::diff($account, []), count($detached) . ' contact(s) détaché(s)');
        foreach ($detached as $row) {
            Audit::record('update', 'contact', $row['id'], $row['email'], ['account_id' => [$id, null]], 'Compte « ' . $account['name'] . ' » supprimé');
        }
    }

    /**
     * Import de comptes en une seule écriture. $rows : liste de [champ => valeur] (champs de ACCOUNT_FIELDS).
     * $mode pour un compte du même nom : fill (compléter les champs vides), replace (écraser), skip (ignorer).
     * @return array{added:int, updated:int, skipped:int, ignored:int}
     */
    public function importAccounts(array $rows, string $mode, ?string $userId): array
    {
        $mode = in_array($mode, ['fill', 'replace', 'skip'], true) ? $mode : 'fill';
        $stats = ['added' => 0, 'updated' => 0, 'skipped' => 0, 'ignored' => 0];
        $audit = [];
        $this->accounts->mutate(function (array &$accounts) use ($rows, $mode, $userId, &$stats, &$audit): void {
            $indexByName = [];
            foreach ($accounts as $i => $account) {
                $indexByName[mb_strtolower($account['name'])] = $i;
            }
            foreach ($rows as $data) {
                try {
                    $fields = $this->cleanAccountData($data);
                } catch (CrmError) {
                    $stats['ignored']++;
                    continue;
                }
                if (($fields['name'] ?? '') === '') {
                    $stats['ignored']++;
                    continue;
                }
                $key = mb_strtolower($fields['name']);
                $index = $indexByName[$key] ?? null;
                if ($index === null) {
                    $created = array_merge(['id' => new_id('a')], array_fill_keys(self::ACCOUNT_FIELDS, ''), $fields, [
                        'created_at' => now(), 'updated_at' => now(), 'created_by' => $userId, 'updated_by' => $userId,
                    ]);
                    $accounts[] = $created;
                    $indexByName[$key] = array_key_last($accounts);
                    $audit[] = [[], $created];
                    $stats['added']++;
                    continue;
                }
                if ($mode === 'skip') {
                    $stats['skipped']++;
                    continue;
                }
                $before = $accounts[$index];
                $after = $before;
                foreach ($fields as $field => $value) {
                    if ($field === 'name' || $value === '') {
                        continue;
                    }
                    if ($mode === 'replace' || trim((string) ($after[$field] ?? '')) === '') {
                        $after[$field] = $value;
                    }
                }
                if (Audit::diff($before, $after)) {
                    $after['updated_at'] = now();
                    $after['updated_by'] = $userId;
                    $accounts[$index] = $after;
                    $audit[] = [$before, $after];
                    $stats['updated']++;
                } else {
                    $stats['skipped']++;
                }
            }
        });
        foreach ($audit as [$before, $after]) {
            Audit::record($before ? 'update' : 'create', 'account', $after['id'], $after['name'], Audit::diff($before, $after));
        }
        return $stats;
    }

    /** Villes des comptes (pour les suggestions de filtre), triées. */
    public function accountCities(): array
    {
        $cities = [];
        foreach ($this->accounts->all() as $account) {
            $city = trim((string) ($account['city'] ?? ''));
            if ($city !== '') {
                $cities[mb_strtolower($city)] = $city;
            }
        }
        natcasesort($cities);
        return array_values($cities);
    }

    /** Retrouve un compte par son nom, ou le crée. */
    public function accountIdForName(string $name, ?string $userId): ?string
    {
        $name = trim($name);
        if ($name === '') {
            return null;
        }
        return ($this->findAccountByName($name) ?? $this->createAccount(['name' => $name], $userId))['id'];
    }

    /**
     * Ancien modèle : texte libre « company » sur chaque contact. Le convertit en comptes
     * (un compte par nom distinct) et remplace le champ par account_id. Sans effet si déjà fait.
     */
    public function migrateCompaniesToAccounts(): int
    {
        $contacts = $this->contacts->all();
        if (!array_filter($contacts, fn($row) => array_key_exists('company', $row))) {
            return 0;
        }
        $converted = 0;
        $this->accounts->mutate(function (array &$accountRows) use (&$converted): void {
            $idByName = [];
            foreach ($accountRows as $account) {
                $idByName[mb_strtolower($account['name'])] = $account['id'];
            }
            $this->contacts->mutate(function (array &$rows) use (&$accountRows, &$idByName, &$converted): void {
                foreach ($rows as &$row) {
                    if (!array_key_exists('company', $row)) {
                        continue;
                    }
                    $company = trim((string) $row['company']);
                    $accountId = $row['account_id'] ?? null;
                    if ($company !== '' && $accountId === null) {
                        $key = mb_strtolower($company);
                        if (!isset($idByName[$key])) {
                            $account = array_merge(['id' => new_id('a')], array_fill_keys(self::ACCOUNT_FIELDS, ''), [
                                'name' => $company, 'created_at' => $row['created_at'] ?? now(), 'updated_at' => now(),
                                'created_by' => null, 'updated_by' => null,
                            ]);
                            $accountRows[] = $account;
                            $idByName[$key] = $account['id'];
                        }
                        $accountId = $idByName[$key];
                    }
                    unset($row['company']);
                    $row['account_id'] = $accountId;
                    $row = $this->orderContact($row);
                    $converted++;
                }
                unset($row);
            });
        });
        return $converted;
    }

    // ---------- Contacts ----------

    /**
     * @param array{q?:string, list_id?:string, account_id?:string, tag?:string, page?:int, per_page?:int} $filters
     * @return array{items:array, total:int, page:int, per_page:int, pages:int}
     */
    public function searchContacts(array $filters = [], bool $paginate = true): array
    {
        $search = mb_strtolower(trim((string) ($filters['q'] ?? '')));
        $listId = trim((string) ($filters['list_id'] ?? ''));
        // Plusieurs tags : tableau ou liste séparée par des virgules ; « tag » seul reste accepté
        $tags = $filters['tags'] ?? [];
        $tags = is_array($tags) ? $tags : split_list((string) $tags);
        if (trim((string) ($filters['tag'] ?? '')) !== '') {
            $tags[] = trim((string) $filters['tag']);
        }
        $tags = array_values(array_unique(array_filter(array_map(fn($t) => trim((string) $t), $tags), fn($t) => $t !== '')));
        $matchAll = ($filters['tag_mode'] ?? 'all') !== 'any';
        // Tags exclus : le contact ne doit en avoir aucun
        $excluded = $filters['exclude_tags'] ?? [];
        $excluded = is_array($excluded) ? $excluded : split_list((string) $excluded);
        $excluded = array_values(array_unique(array_filter(array_map(fn($t) => trim((string) $t), $excluded), fn($t) => $t !== '')));
        $accountId = trim((string) ($filters['account_id'] ?? ''));
        $accounts = array_column($this->accounts->all(), null, 'id');
        $accountNames = array_column($accounts, 'name', 'id');
        // Critères sur le compte du contact (recherche croisée, utilisée par les vues)
        $accountMode = (string) ($filters['account_mode'] ?? ''); // '' = tous, with = avec un compte, without = sans compte
        $accountSearch = mb_strtolower(trim((string) ($filters['account_q'] ?? '')));
        $cities = $filters['account_cities'] ?? [];
        $cities = array_map('mb_strtolower', is_array($cities) ? array_map('strval', $cities) : split_list((string) $cities));
        $needWebsite = !empty($filters['account_has_website']);
        $needPhone = !empty($filters['account_has_phone']);
        $accountCriteria = $accountSearch !== '' || $cities || $needWebsite || $needPhone;

        $rows = array_values(array_filter($this->contacts->all(), function (array $row) use ($search, $listId, $tags, $matchAll, $excluded, $accountId, $accounts, $accountNames, $accountMode, $accountSearch, $cities, $needWebsite, $needPhone, $accountCriteria): bool {
            if ($listId !== '' && !in_array($listId, $row['list_ids'] ?? [], true)) {
                return false;
            }
            if ($accountId !== '' && ($row['account_id'] ?? null) !== $accountId) {
                return false;
            }
            $account = $accounts[$row['account_id'] ?? ''] ?? null;
            if (($accountMode === 'with' || $accountCriteria) && $account === null) {
                return false;
            }
            if ($accountMode === 'without' && $account !== null) {
                return false;
            }
            if ($account !== null && $accountCriteria) {
                if ($accountSearch !== '' && !str_contains(mb_strtolower($account['name']), $accountSearch)) {
                    return false;
                }
                if ($cities && !in_array(mb_strtolower(trim((string) ($account['city'] ?? ''))), $cities, true)) {
                    return false;
                }
                if (($needWebsite && trim((string) ($account['website'] ?? '')) === '') || ($needPhone && trim((string) ($account['phone'] ?? '')) === '')) {
                    return false;
                }
            }
            if ($excluded && array_intersect($excluded, $row['tags'] ?? [])) {
                return false;
            }
            if ($tags) {
                $found = count(array_intersect($tags, $row['tags'] ?? []));
                if ($matchAll ? $found < count($tags) : $found === 0) {
                    return false;
                }
            }
            if ($search !== '') {
                $haystack = mb_strtolower(implode(' ', [
                    $row['email'] ?? '', $row['first_name'] ?? '', $row['last_name'] ?? '',
                    $row['phone'] ?? '', $accountNames[$row['account_id'] ?? ''] ?? '', implode(' ', $row['tags'] ?? []),
                ]));
                if (!str_contains($haystack, $search)) {
                    return false;
                }
            }
            return true;
        }));
        usort($rows, fn($a, $b) => strcmp($a['email'], $b['email']));

        $total = count($rows);
        $perPage = $paginate ? max(1, min(self::MAX_PER_PAGE, (int) ($filters['per_page'] ?? 25))) : max(1, $total);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($pages, (int) ($filters['page'] ?? 1)));

        return [
            'items' => array_slice($rows, ($page - 1) * $perPage, $perPage),
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'pages' => $pages,
        ];
    }

    public function getContact(string $id): array
    {
        return $this->contacts->find($id) ?? throw new CrmError('contact_not_found', "Contact introuvable : {$id}", 404);
    }

    public function findContactByEmail(string $email): ?array
    {
        return $this->contacts->find_by_email($email);
    }

    /** @param array<string,mixed> $data champs de CONTACT_FIELDS + account_id (ou account_name) + tags + list_ids */
    public function createContact(array $data, ?string $userId): array
    {
        if (!array_key_exists('email', $data)) {
            throw new CrmError('validation_error', 'Le champ email est obligatoire.', 422);
        }
        $fields = $this->cleanContactData($data, $userId);
        $created = null;
        $this->contacts->mutate(function (array &$rows) use ($fields, $userId, &$created): void {
            $this->assertEmailAvailable($rows, $fields['email'], null);
            $created = $fields + [
                'id' => new_id('c'),
                'first_name' => '', 'last_name' => '', 'phone' => '', 'account_id' => null,
                'tags' => [], 'list_ids' => [],
                'created_at' => now(), 'updated_at' => now(),
                'created_by' => $userId, 'updated_by' => $userId,
            ];
            $created = $this->orderContact($created);
            $rows[] = $created;
        });
        Audit::record('create', 'contact', $created['id'], $created['email'], Audit::diff([], $created));
        return $created;
    }

    /** Mise à jour partielle : seuls les champs présents dans $data sont modifiés. */
    public function updateContact(string $id, array $data, ?string $userId): array
    {
        $fields = $this->cleanContactData($data, $userId);
        $updated = $before = null;
        $this->contacts->mutate(function (array &$rows) use ($id, $fields, $userId, &$updated, &$before): void {
            $index = $this->indexOf($rows, $id) ?? throw new CrmError('contact_not_found', "Contact introuvable : {$id}", 404);
            if (isset($fields['email'])) {
                $this->assertEmailAvailable($rows, $fields['email'], $id);
            }
            $before = $rows[$index];
            $rows[$index] = $this->orderContact(array_merge($rows[$index], $fields, ['updated_at' => now(), 'updated_by' => $userId]));
            $updated = $rows[$index];
        });
        Audit::record('update', 'contact', $id, $updated['email'], Audit::diff($before, $updated));
        return $updated;
    }

    public function deleteContact(string $id): void
    {
        $contact = $this->contacts->find($id) ?? throw new CrmError('contact_not_found', "Contact introuvable : {$id}", 404);
        $this->contacts->delete($id);
        Audit::record('delete', 'contact', $id, $contact['email'], Audit::diff($contact, []));
    }

    /** @return array<string,int> tag => nombre de contacts, trié par nom */
    public function tags(): array
    {
        $tags = [];
        foreach ($this->contacts->all() as $row) {
            foreach ($row['tags'] ?? [] as $tag) {
                $tags[$tag] = ($tags[$tag] ?? 0) + 1;
            }
        }
        ksort($tags);
        return $tags;
    }

    // ---------- Listes ----------

    /** Listes triées par nom, avec le nombre de contacts. */
    public function allLists(): array
    {
        $counts = [];
        foreach ($this->contacts->all() as $row) {
            foreach ($row['list_ids'] ?? [] as $listId) {
                $counts[$listId] = ($counts[$listId] ?? 0) + 1;
            }
        }
        $lists = array_map(fn($list) => $list + ['contact_count' => $counts[$list['id']] ?? 0], $this->lists->all());
        usort($lists, fn($a, $b) => strcasecmp($a['name'], $b['name']));
        return $lists;
    }

    public function getList(string $id): array
    {
        foreach ($this->allLists() as $list) {
            if ($list['id'] === $id) {
                return $list;
            }
        }
        throw new CrmError('list_not_found', "Liste introuvable : {$id}", 404);
    }

    public function findListByName(string $name): ?array
    {
        foreach ($this->allLists() as $list) {
            if (mb_strtolower($list['name']) === mb_strtolower(trim($name))) {
                return $list;
            }
        }
        return null;
    }

    public function createList(array $data, ?string $userId): array
    {
        $name = $this->cleanString($data['name'] ?? '', 'name');
        if ($name === '') {
            throw new CrmError('validation_error', 'Le nom de la liste est obligatoire.', 422);
        }
        $created = null;
        $this->lists->mutate(function (array &$rows) use ($name, $data, $userId, &$created): void {
            $this->assertListNameAvailable($rows, $name, null);
            $created = [
                'id' => new_id('l'),
                'name' => $name,
                'description' => $this->cleanString($data['description'] ?? '', 'description', 2000),
                'color' => self::cleanColor($data['color'] ?? null),
                'created_at' => now(), 'updated_at' => now(),
                'created_by' => $userId, 'updated_by' => $userId,
            ];
            $rows[] = $created;
        });
        Audit::record('create', 'list', $created['id'], $created['name'], Audit::diff([], $created));
        return $created + ['contact_count' => 0];
    }

    public function updateList(string $id, array $data, ?string $userId): array
    {
        $before = $after = null;
        $this->lists->mutate(function (array &$rows) use ($id, $data, $userId, &$before, &$after): void {
            $index = $this->indexOf($rows, $id) ?? throw new CrmError('list_not_found', "Liste introuvable : {$id}", 404);
            $before = $rows[$index];
            if (array_key_exists('name', $data)) {
                $name = $this->cleanString($data['name'], 'name');
                if ($name === '') {
                    throw new CrmError('validation_error', 'Le nom de la liste est obligatoire.', 422);
                }
                $this->assertListNameAvailable($rows, $name, $id);
                $rows[$index]['name'] = $name;
            }
            if (array_key_exists('description', $data)) {
                $rows[$index]['description'] = $this->cleanString($data['description'], 'description', 2000);
            }
            if (array_key_exists('color', $data)) {
                $rows[$index]['color'] = self::cleanColor($data['color']);
            }
            $rows[$index]['updated_at'] = now();
            $rows[$index]['updated_by'] = $userId;
            $after = $rows[$index];
        });
        Audit::record('update', 'list', $id, $after['name'], Audit::diff($before, $after));
        return $this->getList($id);
    }

    /** Supprime la liste et la retire de tous les contacts (les contacts sont conservés). */
    public function deleteList(string $id, ?string $userId): void
    {
        $list = $this->lists->find($id) ?? throw new CrmError('list_not_found', "Liste introuvable : {$id}", 404);
        $this->lists->delete($id);
        $removed = [];
        $this->contacts->mutate(function (array &$rows) use ($id, $userId, &$removed): void {
            foreach ($rows as &$row) {
                if (in_array($id, $row['list_ids'] ?? [], true)) {
                    $before = $row['list_ids'];
                    $row['list_ids'] = array_values(array_diff($row['list_ids'], [$id]));
                    $row['updated_at'] = now();
                    $row['updated_by'] = $userId;
                    $removed[] = [$row, $before];
                }
            }
            unset($row);
        });
        Audit::record('delete', 'list', $id, $list['name'], Audit::diff($list, []), count($removed) . ' contact(s) retiré(s) de la liste');
        foreach ($removed as [$row, $before]) {
            Audit::record('update', 'contact', $row['id'], $row['email'], ['list_ids' => [$before, $row['list_ids']]], 'Liste « ' . $list['name'] . ' » supprimée');
        }
    }

    /**
     * Ajoute des contacts (par id et/ou par email) à une liste.
     * @return array{added:int, already:int, not_found:list<string>}
     */
    public function addContactsToList(string $listId, array $contactIds, array $emails, ?string $userId): array
    {
        $this->getList($listId);
        $wantedIds = array_fill_keys(array_map('strval', $contactIds), true);
        $wantedEmails = array_fill_keys(array_map(fn($email) => normalize_email((string) $email), $emails), true);
        $result = ['added' => 0, 'already' => 0, 'not_found' => []];

        $changed = [];
        $this->contacts->mutate(function (array &$rows) use ($listId, &$wantedIds, &$wantedEmails, $userId, &$result, &$changed): void {
            foreach ($rows as &$row) {
                $email = normalize_email((string) $row['email']);
                if (!isset($wantedIds[$row['id']]) && !isset($wantedEmails[$email])) {
                    continue;
                }
                unset($wantedIds[$row['id']], $wantedEmails[$email]);
                if (in_array($listId, $row['list_ids'] ?? [], true)) {
                    $result['already']++;
                    continue;
                }
                $before = $row['list_ids'] ?? [];
                $row['list_ids'][] = $listId;
                $row['updated_at'] = now();
                $row['updated_by'] = $userId;
                $result['added']++;
                $changed[] = [$row, $before];
            }
            unset($row);
        });
        foreach ($changed as [$row, $before]) {
            Audit::record('update', 'contact', $row['id'], $row['email'], ['list_ids' => [$before, $row['list_ids']]]);
        }
        $result['not_found'] = array_merge(array_keys($wantedIds), array_keys($wantedEmails));
        return $result;
    }

    public function removeContactFromList(string $listId, string $contactId, ?string $userId): bool
    {
        $this->getList($listId);
        $contact = $this->getContact($contactId);
        if (!in_array($listId, $contact['list_ids'] ?? [], true)) {
            return false;
        }
        $this->updateContact($contactId, ['list_ids' => array_values(array_diff($contact['list_ids'], [$listId]))], $userId);
        return true;
    }

    // ---------- Validation ----------

    private function cleanContactData(array $data, ?string $userId): array
    {
        $clean = [];
        foreach (self::CONTACT_FIELDS as $field) {
            if (array_key_exists($field, $data)) {
                $clean[$field] = $this->cleanString($data[$field], $field, in_array($field, self::LONG_FIELDS, true) ? 2000 : self::MAX_FIELD_LENGTH);
            }
        }
        if (isset($clean['email'])) {
            $clean['email'] = normalize_email($clean['email']);
            if (!validate_email($clean['email'])) {
                throw new CrmError('invalid_email', "Adresse email invalide : {$clean['email']}", 422);
            }
        }
        // Compte : par identifiant (account_id) ou par nom (account_name, créé s'il n'existe pas)
        if (array_key_exists('account_id', $data)) {
            $accountId = $data['account_id'] === null ? '' : trim((string) $data['account_id']);
            if ($accountId !== '' && !isset($this->accountNames()[$accountId])) {
                throw new CrmError('account_not_found', "Compte introuvable : {$accountId}", 422);
            }
            $clean['account_id'] = $accountId !== '' ? $accountId : null;
        } elseif (array_key_exists('account_name', $data)) {
            $clean['account_id'] = $this->accountIdForName($this->cleanString($data['account_name'], 'account_name'), $userId);
        }
        if (array_key_exists('tags', $data)) {
            $tags = is_array($data['tags']) ? implode(',', array_map('strval', $data['tags'])) : (string) $data['tags'];
            $clean['tags'] = array_map(fn($tag) => mb_substr($tag, 0, 64), split_list($tags));
        }
        if (array_key_exists('list_ids', $data)) {
            if (!is_array($data['list_ids'])) {
                throw new CrmError('validation_error', 'list_ids doit être un tableau d\'identifiants de listes.', 422);
            }
            $known = array_column($this->lists->all(), 'id');
            $listIds = array_values(array_unique(array_map('strval', $data['list_ids'])));
            $unknown = array_diff($listIds, $known);
            if ($unknown) {
                throw new CrmError('list_not_found', 'Liste(s) introuvable(s) : ' . implode(', ', $unknown), 422);
            }
            $clean['list_ids'] = $listIds;
        }
        return $clean;
    }

    private function cleanString(mixed $value, string $field, int $max = self::MAX_FIELD_LENGTH): string
    {
        if (!is_scalar($value) && $value !== null) {
            throw new CrmError('validation_error', "Le champ {$field} doit être un texte.", 422);
        }
        $value = trim((string) $value);
        if (mb_strlen($value) > $max) {
            throw new CrmError('validation_error', "Le champ {$field} dépasse {$max} caractères.", 422);
        }
        return $value;
    }

    private function assertEmailAvailable(array $rows, string $email, ?string $exceptId): void
    {
        foreach ($rows as $row) {
            if (normalize_email((string) $row['email']) === $email && $row['id'] !== $exceptId) {
                throw new CrmError('email_already_exists', "Cette adresse email existe déjà : {$email}", 409);
            }
        }
    }

    private function cleanAccountData(array $data): array
    {
        $clean = [];
        foreach (self::ACCOUNT_FIELDS as $field) {
            if (array_key_exists($field, $data)) {
                $clean[$field] = $this->cleanString($data[$field], $field, in_array($field, self::LONG_FIELDS, true) ? 2000 : self::MAX_FIELD_LENGTH);
            }
        }
        return $clean;
    }

    private function assertAccountNameAvailable(array $rows, string $name, ?string $exceptId): void
    {
        foreach ($rows as $row) {
            if (mb_strtolower($row['name']) === mb_strtolower($name) && $row['id'] !== $exceptId) {
                throw new CrmError('account_already_exists', "Un compte porte déjà ce nom : {$name}", 409);
            }
        }
    }

    private function assertListNameAvailable(array $rows, string $name, ?string $exceptId): void
    {
        foreach ($rows as $row) {
            if (mb_strtolower($row['name']) === mb_strtolower($name) && $row['id'] !== $exceptId) {
                throw new CrmError('list_already_exists', "Une liste porte déjà ce nom : {$name}", 409);
            }
        }
    }

    private function indexOf(array $rows, string $id): ?int
    {
        foreach ($rows as $index => $row) {
            if (($row['id'] ?? null) === $id) {
                return $index;
            }
        }
        return null;
    }

    /** Ordre de clés stable dans le JSON (plus lisible, diff plus propres). */
    private function orderContact(array $row): array
    {
        $order = ['id', 'email', 'first_name', 'last_name', 'phone', 'account_id', 'tags', 'list_ids', 'created_at', 'updated_at', 'created_by', 'updated_by'];
        return array_merge(array_intersect_key(array_flip($order), $row), $row);
    }
}
