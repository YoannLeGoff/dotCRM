<?php

declare(strict_types=1);

/** Outils MCP exposés à Claude (ou tout autre client MCP). */
final class McpTools
{
    public const INSTRUCTIONS = 'CRM de contacts. Un contact appartient au plus à un compte (organisation) et peut être dans plusieurs listes ; il porte aussi des tags. '
        . 'Cherchez avant de créer pour éviter les doublons (l\'email est unique). Les identifiants commencent par c_ (contact), a_ (compte), l_ (liste). '
        . 'Les résultats de recherche sont paginés (per_page max 100).';

    private const STRING = ['type' => 'string'];
    private const STRINGS = ['type' => 'array', 'items' => ['type' => 'string']];

    /** @return array<string, array{scope:string, title:string, description:string, schema:array, annotations:array}> */
    private static function tools(): array
    {
        $contactFields = [
            'email' => self::STRING + ['description' => 'Adresse email (unique)'],
            'first_name' => self::STRING + ['description' => 'Prénom'],
            'last_name' => self::STRING + ['description' => 'Nom'],
            'phone' => self::STRING + ['description' => 'Téléphone'],
            'account_id' => self::STRING + ['description' => 'Identifiant du compte (a_…). Chaîne vide pour détacher le contact.'],
            'account_name' => self::STRING + ['description' => 'Nom du compte, créé s\'il n\'existe pas (alternative à account_id)'],
            'tags' => self::STRINGS + ['description' => 'Tags (remplacent les tags existants)'],
            'list_ids' => self::STRINGS + ['description' => 'Identifiants des listes (remplacent les listes existantes)'],
        ];
        $accountFields = [
            'name' => self::STRING + ['description' => 'Nom de l\'organisation (unique)'],
            'website' => self::STRING,
            'phone' => self::STRING,
            'city' => self::STRING + ['description' => 'Ville'],
            'description' => self::STRING + ['description' => 'Présentation de l\'organisation'],
        ];
        $read = ['readOnlyHint' => true, 'openWorldHint' => false];
        $write = ['readOnlyHint' => false, 'destructiveHint' => false, 'openWorldHint' => false];
        $destructive = ['readOnlyHint' => false, 'destructiveHint' => true, 'openWorldHint' => false];

        return [
            'search_contacts' => ['scope' => 'read', 'title' => 'Rechercher des contacts', 'annotations' => $read,
                'description' => 'Recherche des contacts (texte libre sur email, nom, téléphone, compte, tags) avec filtres optionnels. Résultat paginé.',
                'schema' => self::schema([
                    'query' => self::STRING + ['description' => 'Texte recherché'],
                    'list_id' => self::STRING + ['description' => 'Limiter à une liste (l_…)'],
                    'account_id' => self::STRING + ['description' => 'Limiter à un compte (a_…)'],
                    'tags' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Limiter à ces tags exacts'],
                    'tag_mode' => ['type' => 'string', 'enum' => ['all', 'any'], 'description' => 'all (défaut) : le contact a tous les tags ; any : au moins un'],
                    'exclude_tags' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Exclure les contacts qui ont l\'un de ces tags'],
                    'tag' => self::STRING + ['description' => 'Un seul tag exact (ancienne forme de « tags »)'],
                    'page' => ['type' => 'integer', 'minimum' => 1],
                    'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                ])],
            'get_contact' => ['scope' => 'read', 'title' => 'Afficher un contact', 'annotations' => $read,
                'description' => 'Détail d\'un contact, par identifiant ou par email.',
                'schema' => self::schema(['id' => self::STRING, 'email' => self::STRING])],
            'create_contact' => ['scope' => 'write', 'title' => 'Créer un contact', 'annotations' => $write,
                'description' => 'Crée un contact. Échoue si l\'email existe déjà.',
                'schema' => self::schema($contactFields, ['email'])],
            'update_contact' => ['scope' => 'write', 'title' => 'Modifier un contact', 'annotations' => $write + ['idempotentHint' => true],
                'description' => 'Modifie un contact : seuls les champs fournis changent.',
                'schema' => self::schema(['id' => self::STRING + ['description' => 'Identifiant du contact (c_…)']] + $contactFields, ['id'])],
            'delete_contact' => ['scope' => 'write', 'title' => 'Supprimer un contact', 'annotations' => $destructive,
                'description' => 'Supprime définitivement un contact.',
                'schema' => self::schema(['id' => self::STRING], ['id'])],

            'list_accounts' => ['scope' => 'read', 'title' => 'Lister les comptes', 'annotations' => $read,
                'description' => 'Comptes (organisations) avec leur nombre de contacts, filtrables par nom, ville ou site.',
                'schema' => self::schema(['query' => self::STRING])],
            'get_account' => ['scope' => 'read', 'title' => 'Afficher un compte', 'annotations' => $read,
                'description' => 'Détail d\'un compte (par identifiant ou nom exact) et ses contacts.',
                'schema' => self::schema(['id' => self::STRING, 'name' => self::STRING])],
            'create_account' => ['scope' => 'write', 'title' => 'Créer un compte', 'annotations' => $write,
                'description' => 'Crée un compte (organisation). Le nom doit être unique.',
                'schema' => self::schema($accountFields, ['name'])],
            'update_account' => ['scope' => 'write', 'title' => 'Modifier un compte', 'annotations' => $write + ['idempotentHint' => true],
                'description' => 'Modifie un compte : seuls les champs fournis changent.',
                'schema' => self::schema(['id' => self::STRING] + $accountFields, ['id'])],

            'add_note' => ['scope' => 'write', 'title' => 'Ajouter au fil d\'activité', 'annotations' => $write,
                'description' => 'Ajoute un commentaire, le compte rendu d\'un appel, d\'un email ou d\'un rendez-vous au fil d\'activité d\'un contact ou d\'un compte. Une entrée ne se modifie pas ensuite.',
                'schema' => self::schema([
                    'contact_id' => self::STRING + ['description' => 'Contact concerné (c_…), ou bien account_id'],
                    'account_id' => self::STRING + ['description' => 'Compte concerné (a_…), ou bien contact_id'],
                    'type' => ['type' => 'string', 'enum' => array_keys(Crm::NOTE_TYPES), 'description' => 'comment (défaut), call, email, meeting'],
                    'text' => self::STRING + ['description' => 'Texte (4 000 caractères max.)'],
                ], ['text'])],

            'list_lists' => ['scope' => 'read', 'title' => 'Lister les listes', 'annotations' => $read,
                'description' => 'Listes de diffusion avec leur nombre de contacts.',
                'schema' => self::schema([])],
            'create_list' => ['scope' => 'write', 'title' => 'Créer une liste', 'annotations' => $write,
                'description' => 'Crée une liste. Le nom doit être unique.',
                'schema' => self::schema(['name' => self::STRING, 'description' => self::STRING,
                    'color' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 9, 'description' => 'Couleur 0-9 (0 indigo, 1 violet, 2 pourpre, 3 sarcelle, 4 olive ; 5-9 mêmes teintes en anneau). Omis = automatique.']], ['name'])],
            'add_contacts_to_list' => ['scope' => 'write', 'title' => 'Ajouter des contacts à une liste', 'annotations' => $write + ['idempotentHint' => true],
                'description' => 'Ajoute des contacts existants à une liste, par identifiants et/ou emails. Indique ceux qui sont introuvables.',
                'schema' => self::schema(['list_id' => self::STRING, 'contact_ids' => self::STRINGS, 'emails' => self::STRINGS], ['list_id'])],
            'remove_contact_from_list' => ['scope' => 'write', 'title' => 'Retirer un contact d\'une liste', 'annotations' => $write + ['idempotentHint' => true],
                'description' => 'Retire un contact d\'une liste (le contact est conservé).',
                'schema' => self::schema(['list_id' => self::STRING, 'contact_id' => self::STRING], ['list_id', 'contact_id'])],

            'list_tags' => ['scope' => 'read', 'title' => 'Lister les tags', 'annotations' => $read,
                'description' => 'Tags utilisés, avec leur nombre de contacts.',
                'schema' => self::schema([])],
            'get_my_usage' => ['scope' => 'read', 'title' => 'Mon quota API', 'annotations' => $read,
                'description' => 'Utilisateur connecté, droits de la clé et consommation du quota (heure / jour).',
                'schema' => self::schema([])],
        ];
    }

    public static function exists(string $name): bool
    {
        return isset(self::tools()[$name]);
    }

    /** Définitions MCP des outils autorisés pour ces droits. */
    public static function definitions(string $scope): array
    {
        $definitions = [];
        foreach (self::tools() as $name => $tool) {
            if ($tool['scope'] === 'read' || $scope === 'write') {
                $definitions[] = [
                    'name' => $name,
                    'title' => $tool['title'],
                    'description' => $tool['description'],
                    'inputSchema' => $tool['schema'],
                    'annotations' => ['title' => $tool['title']] + $tool['annotations'],
                ];
            }
        }
        return $definitions;
    }

    public static function call(string $name, array $args, array $auth): mixed
    {
        $tool = self::tools()[$name];
        ApiAccess::requireScope($auth['key'], $tool['scope']);
        $crm = crm();
        $userId = $auth['user']['id'];
        $str = fn(string $key): string => trim((string) ($args[$key] ?? ''));
        $only = fn(array $keys): array => array_intersect_key($args, array_flip($keys));
        $contactKeys = ['email', 'first_name', 'last_name', 'phone', 'account_id', 'account_name', 'tags', 'list_ids'];

        return match ($name) {
            'search_contacts' => self::presentPage($crm->searchContacts([
                'q' => $str('query'), 'list_id' => $str('list_id'), 'account_id' => $str('account_id'), 'tag' => $str('tag'),
                'tags' => is_array($args['tags'] ?? null) ? array_map('strval', $args['tags']) : $str('tags'),
                'tag_mode' => $str('tag_mode') === 'any' ? 'any' : 'all',
                'exclude_tags' => is_array($args['exclude_tags'] ?? null) ? array_map('strval', $args['exclude_tags']) : $str('exclude_tags'),
                'page' => (int) ($args['page'] ?? 1), 'per_page' => (int) ($args['per_page'] ?? 25),
            ])),
            'get_contact' => (function () use ($crm, $str): array {
                $contact = self::present(self::contactByIdOrEmail($str('id'), $str('email')));
                return $contact + ['activity_notes' => $crm->notesFor('contact', $contact['id'], 20)];
            })(),
            'create_contact' => self::present($crm->createContact($only($contactKeys), $userId)),
            'update_contact' => self::present($crm->updateContact($str('id'), $only($contactKeys), $userId)),
            'delete_contact' => (function () use ($crm, $str): array {
                $crm->deleteContact($str('id'));
                return ['deleted' => $str('id')];
            })(),

            'list_accounts' => ['items' => $crm->allAccounts($str('query'))],
            'get_account' => (function () use ($crm, $str): array {
                $account = $str('id') !== '' ? $crm->getAccount($str('id'))
                    : ($crm->findAccountByName($str('name')) ?? throw new CrmError('account_not_found', 'Compte introuvable : ' . $str('name'), 404));
                $account = $crm->getAccount($account['id']);
                return $account + ['contacts' => self::presentPage($crm->searchContacts(['account_id' => $account['id'], 'per_page' => 100]))['items'],
                    'activity_notes' => $crm->notesFor('account', $account['id'], 20)];
            })(),
            'create_account' => $crm->createAccount($only(Crm::ACCOUNT_FIELDS), $userId),
            'update_account' => $crm->updateAccount($str('id'), $only(Crm::ACCOUNT_FIELDS), $userId),

            'add_note' => $str('contact_id') !== ''
                ? $crm->addNote('contact', $str('contact_id'), $str('type') ?: 'comment', $str('text'), $userId)
                : $crm->addNote('account', $str('account_id'), $str('type') ?: 'comment', $str('text'), $userId),

            'list_lists' => ['items' => $crm->allLists()],
            'create_list' => $crm->createList($only(['name', 'description', 'color']), $userId),
            'add_contacts_to_list' => $crm->addContactsToList($str('list_id'), (array) ($args['contact_ids'] ?? []), (array) ($args['emails'] ?? []), $userId),
            'remove_contact_from_list' => ['removed' => $crm->removeContactFromList($str('list_id'), $str('contact_id'), $userId)],

            'list_tags' => ['items' => $crm->tags()],
            'get_my_usage' => [
                'user' => ['name' => $auth['user']['name'], 'email' => $auth['user']['email'], 'role' => $auth['user']['role']],
                'key' => ['name' => $auth['key']['name'], 'scope' => $auth['key']['scope']],
                'usage' => ApiAccess::usage($auth['user']),
            ],
        };
    }

    private static function contactByIdOrEmail(string $id, string $email): array
    {
        if ($id !== '') {
            return crm()->getContact($id);
        }
        if ($email === '') {
            throw new CrmError('validation_error', 'Fournissez id ou email.', 422);
        }
        return crm()->findContactByEmail($email) ?? throw new CrmError('contact_not_found', "Aucun contact avec l'email {$email}", 404);
    }

    /** Contact enrichi du nom de son compte et de ses listes (évite des appels supplémentaires). */
    private static function present(array $contact): array
    {
        static $accounts = null, $lists = null;
        $accounts ??= crm()->accountNames();
        $lists ??= array_column(crm()->allLists(), 'name', 'id');
        unset($contact['created_by'], $contact['updated_by']);
        $contact['account_name'] = $accounts[$contact['account_id'] ?? ''] ?? null;
        $contact['list_names'] = array_values(array_filter(array_map(fn($id) => $lists[$id] ?? null, $contact['list_ids'] ?? [])));
        return $contact;
    }

    private static function presentPage(array $page): array
    {
        $page['items'] = array_map(self::present(...), $page['items']);
        return $page;
    }

    private static function schema(array $properties, array $required = []): array
    {
        $schema = ['type' => 'object', 'properties' => $properties ?: new stdClass(), 'additionalProperties' => false];
        if ($required) {
            $schema['required'] = $required;
        }
        return $schema;
    }
}
