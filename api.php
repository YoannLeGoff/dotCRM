<?php

declare(strict_types=1);

/**
 * API REST du CRM.  Base : /api.php/v1   (ou /api/v1 avec la réécriture Apache du .htaccess)
 * Authentification : en-tête « Authorization: Bearer <clé> » (ou « X-API-Key: <clé> »).
 * Documentation : GET /api.php/v1 (sans clé).
 */

require_once __DIR__ . '/src/bootstrap.php';

$startedAt = microtime(true);
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$path = '/' . trim((string) ($_SERVER['PATH_INFO'] ?? $_GET['path'] ?? ''), '/');
$path = preg_replace('#^/v1(?=/|$)#', '', $path) ?: '/';
$segments = $path === '/' ? [] : explode('/', ltrim($path, '/'));
$action = $method . ' /v1' . ($path === '/' ? '' : $path);

if (!is_configured()) {
    send_json(['error' => ['code' => 'not_configured', 'message' => 'Le CRM n\'est pas encore configuré (ouvrez setup.php).']], 503);
}
crm()->migrateCompaniesToAccounts();

if ($segments === [] && $method === 'GET') {
    send_json(api_documentation());
}

$auth = null;
$quota = null;
try {
    $auth = ApiAccess::authenticate(ApiAccess::presentedKey());
    Audit::setContext($auth['user']['id'], 'rest', null, 'clé « ' . $auth['key']['name'] . ' »');
    $quota = ApiAccess::consumeQuota($auth['user']);
    [$status, $payload] = api_route($method, $segments, $auth);
    ApiAccess::log($auth['user'], $auth['key'], 'rest', $action, $status, $startedAt);
    if ($status === 204) {
        http_response_code(204);
        foreach (ApiAccess::rateLimitHeaders($quota) as $name => $value) {
            header("$name: $value");
        }
        exit;
    }
    send_json($payload, $status, ApiAccess::rateLimitHeaders($quota));
} catch (QuotaExceeded $e) {
    ApiAccess::log($auth['user'] ?? null, $auth['key'] ?? null, 'rest', $action, 429, $startedAt, $e->getMessage());
    send_json(['error' => ['code' => 'quota_exceeded', 'message' => $e->getMessage()]], 429,
        ['Retry-After' => (string) $e->retryAfter] + ApiAccess::rateLimitHeaders($e->quota));
} catch (CrmError $e) {
    ApiAccess::log($auth['user'] ?? null, $auth['key'] ?? null, 'rest', $action, $e->status, $startedAt, $e->getMessage());
    $headers = $e->status === 401 ? ['WWW-Authenticate' => 'Bearer realm="crm"'] : [];
    send_json(['error' => ['code' => $e->errorCode, 'message' => $e->getMessage()]], $e->status, $headers + ($quota ? ApiAccess::rateLimitHeaders($quota) : []));
} catch (Throwable $e) {
    error_log('[CRM API] ' . $e);
    ApiAccess::log($auth['user'] ?? null, $auth['key'] ?? null, 'rest', $action, 500, $startedAt, 'Erreur interne');
    send_json(['error' => ['code' => 'internal_error', 'message' => 'Erreur interne du serveur.']], 500);
}

/** @return array{0:int, 1:mixed} statut HTTP et corps */
function api_route(string $method, array $segments, array $auth): array
{
    $crm = crm();
    $userId = $auth['user']['id'];
    $write = fn() => ApiAccess::requireScope($auth['key'], 'write');
    $resource = $segments[0] ?? '';
    $id = $segments[1] ?? null;
    $sub = $segments[2] ?? null;
    $subId = $segments[3] ?? null;

    switch (true) {
        case $resource === 'me' && $id === null && $method === 'GET':
            $user = $auth['user'];
            return [200, [
                'user' => ['id' => $user['id'], 'email' => $user['email'], 'name' => $user['name'], 'role' => $user['role']],
                'key' => ['id' => $auth['key']['id'], 'name' => $auth['key']['name'], 'scope' => $auth['key']['scope']],
                'usage' => ApiAccess::usage($user),
            ]];

        // ----- Contacts -----
        case $resource === 'contacts' && $id === null && $method === 'GET':
            return [200, $crm->searchContacts(query_filters())];
        case $resource === 'contacts' && $id === null && $method === 'POST':
            $write();
            return [201, $crm->createContact(json_body(), $userId)];
        case $resource === 'contacts' && $id !== null && $sub === null && $method === 'GET':
            return [200, $crm->getContact($id)];
        case $resource === 'contacts' && $id !== null && $sub === null && in_array($method, ['PATCH', 'PUT'], true):
            $write();
            return [200, $crm->updateContact($id, json_body(), $userId)];
        case $resource === 'contacts' && $id !== null && $sub === null && $method === 'DELETE':
            $write();
            $crm->deleteContact($id);
            return [204, null];

        // ----- Fil d'activité (contacts et comptes) -----
        case in_array($resource, ['contacts', 'accounts'], true) && $id !== null && $sub === 'notes' && $subId === null && $method === 'GET':
            $entity = $resource === 'contacts' ? 'contact' : 'account';
            $entity === 'contact' ? $crm->getContact($id) : $crm->getAccount($id);
            return [200, ['items' => $crm->notesFor($entity, $id)]];
        case in_array($resource, ['contacts', 'accounts'], true) && $id !== null && $sub === 'notes' && $subId === null && $method === 'POST':
            $write();
            $body = json_body();
            return [201, $crm->addNote($resource === 'contacts' ? 'contact' : 'account', $id, (string) ($body['type'] ?? 'comment'), (string) ($body['text'] ?? ''), $userId)];

        // ----- Comptes -----
        case $resource === 'accounts' && $id === null && $method === 'GET':
            return [200, ['items' => $crm->allAccounts((string) ($_GET['q'] ?? ''))]];
        case $resource === 'accounts' && $id === null && $method === 'POST':
            $write();
            return [201, $crm->createAccount(json_body(), $userId)];
        case $resource === 'accounts' && $id !== null && $sub === null && $method === 'GET':
            return [200, $crm->getAccount($id)];
        case $resource === 'accounts' && $id !== null && $sub === null && in_array($method, ['PATCH', 'PUT'], true):
            $write();
            return [200, $crm->updateAccount($id, json_body(), $userId)];
        case $resource === 'accounts' && $id !== null && $sub === null && $method === 'DELETE':
            $write();
            $crm->deleteAccount($id, $userId);
            return [204, null];
        case $resource === 'accounts' && $id !== null && $sub === 'contacts' && $subId === null && $method === 'GET':
            $crm->getAccount($id);
            return [200, $crm->searchContacts(['account_id' => $id] + query_filters())];

        // ----- Listes -----
        case $resource === 'lists' && $id === null && $method === 'GET':
            return [200, ['items' => $crm->allLists()]];
        case $resource === 'lists' && $id === null && $method === 'POST':
            $write();
            return [201, $crm->createList(json_body(), $userId)];
        case $resource === 'lists' && $id !== null && $sub === null && $method === 'GET':
            return [200, $crm->getList($id)];
        case $resource === 'lists' && $id !== null && $sub === null && in_array($method, ['PATCH', 'PUT'], true):
            $write();
            return [200, $crm->updateList($id, json_body(), $userId)];
        case $resource === 'lists' && $id !== null && $sub === null && $method === 'DELETE':
            $write();
            $crm->deleteList($id, $userId);
            return [204, null];
        case $resource === 'lists' && $id !== null && $sub === 'contacts' && $subId === null && $method === 'GET':
            $crm->getList($id);
            return [200, $crm->searchContacts(['list_id' => $id] + query_filters())];
        case $resource === 'lists' && $id !== null && $sub === 'contacts' && $subId === null && $method === 'POST':
            $write();
            $body = json_body();
            return [200, $crm->addContactsToList($id, (array) ($body['contact_ids'] ?? []), (array) ($body['emails'] ?? []), $userId)];
        case $resource === 'lists' && $id !== null && $sub === 'contacts' && $subId !== null && $method === 'DELETE':
            $write();
            $crm->removeContactFromList($id, $subId, $userId);
            return [204, null];

        // ----- Tags -----
        case $resource === 'tags' && $id === null && $method === 'GET':
            return [200, ['items' => array_map(fn($tag, $count) => ['tag' => $tag, 'contact_count' => $count], array_keys($crm->tags()), $crm->tags())]];
    }

    $known = in_array($resource, ['me', 'contacts', 'accounts', 'lists', 'tags'], true);
    throw new CrmError($known ? 'method_not_allowed' : 'not_found', $known ? "Méthode {$method} non prise en charge ici." : 'Ressource inconnue. Voir GET /api.php/v1', $known ? 405 : 404);
}

function query_filters(): array
{
    return [
        'q' => (string) ($_GET['q'] ?? ''),
        'list_id' => (string) ($_GET['list_id'] ?? ''),
        'account_id' => (string) ($_GET['account_id'] ?? ''),
        'tag' => is_string($_GET['tag'] ?? null) ? $_GET['tag'] : '',
        'tags' => is_array($_GET['tags'] ?? null) ? array_map('strval', $_GET['tags']) : (string) ($_GET['tags'] ?? ''),
        'tag_mode' => (string) ($_GET['tag_mode'] ?? 'all'),
        'exclude_tags' => is_array($_GET['exclude_tags'] ?? null) ? array_map('strval', $_GET['exclude_tags']) : (string) ($_GET['exclude_tags'] ?? ''),
        'page' => (int) ($_GET['page'] ?? 1),
        'per_page' => (int) ($_GET['per_page'] ?? 25),
    ];
}

function json_body(): array
{
    $raw = file_get_contents('php://input') ?: '';
    if (trim($raw) === '') {
        return [];
    }
    $data = json_decode($raw, true);
    if (!is_array($data) || array_is_list($data) && $data !== []) {
        throw new CrmError('invalid_json', 'Le corps de la requête doit être un objet JSON.', 400);
    }
    return $data;
}

function api_documentation(): array
{
    $base = base_url() . '/api.php/v1';
    return [
        'name' => 'CRM API',
        'version' => CRM_VERSION,
        'base_url' => $base,
        'mcp_endpoint' => base_url() . '/mcp.php',
        'authentication' => 'En-tête « Authorization: Bearer <clé> ». Les clés se créent dans le CRM, page « Mon compte ». Une clé « read » ne peut que lire ; une clé « write » peut aussi modifier.',
        'quotas' => 'Quota par utilisateur (par heure et par jour). En-têtes X-RateLimit-*. Réponse 429 + Retry-After si dépassé.',
        'errors' => 'Corps { "error": { "code": "...", "message": "..." } } avec le statut HTTP correspondant.',
        'endpoints' => [
            'GET /me' => 'Utilisateur, clé et consommation du quota',
            'GET /contacts' => 'Recherche paginée : q, list_id, account_id, tags (séparés par des virgules), tag_mode (all = tous ces tags, any = au moins un), exclude_tags (aucun de ces tags), page, per_page (max 100)',
            'POST /contacts' => 'Créer : { email*, first_name, last_name, phone, account_id | account_name, tags[], list_ids[] }',
            'GET /contacts/{id}' => 'Détail d\'un contact',
            'PATCH /contacts/{id}' => 'Modifier (seuls les champs envoyés changent)',
            'DELETE /contacts/{id}' => 'Supprimer',
            'GET /contacts/{id}/notes' => 'Fil d\'activité du contact (commentaires, appels, emails, rendez-vous)',
            'POST /contacts/{id}/notes' => 'Ajouter au fil : { text*, type (comment | call | email | meeting) }',
            'GET /accounts/{id}/notes' => 'Fil d\'activité du compte',
            'POST /accounts/{id}/notes' => 'Ajouter au fil du compte : { text*, type }',
            'GET /accounts' => 'Comptes (organisations) avec nombre de contacts : q',
            'POST /accounts' => 'Créer : { name*, website, phone, city, description }',
            'GET /accounts/{id}' => 'Détail d\'un compte',
            'PATCH /accounts/{id}' => 'Modifier',
            'DELETE /accounts/{id}' => 'Supprimer (les contacts sont conservés, détachés du compte)',
            'GET /accounts/{id}/contacts' => 'Contacts du compte (paginé)',
            'GET /lists' => 'Listes avec nombre de contacts',
            'POST /lists' => 'Créer : { name*, description, color (0-9, null = automatique) }',
            'GET /lists/{id}' => 'Détail d\'une liste',
            'PATCH /lists/{id}' => 'Modifier',
            'DELETE /lists/{id}' => 'Supprimer (les contacts sont conservés)',
            'GET /lists/{id}/contacts' => 'Contacts de la liste (paginé)',
            'POST /lists/{id}/contacts' => 'Ajouter : { contact_ids[], emails[] }',
            'DELETE /lists/{id}/contacts/{contactId}' => 'Retirer un contact de la liste',
            'GET /tags' => 'Tags avec nombre de contacts',
        ],
    ];
}
