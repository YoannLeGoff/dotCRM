<?php

declare(strict_types=1);

/**
 * Serveur MCP (Model Context Protocol) du CRM, transport « Streamable HTTP » sans état :
 * chaque requête POST contient un message JSON-RPC 2.0 et reçoit une réponse JSON.
 * Pas de flux SSE ni de session : compatible avec un hébergement PHP mutualisé.
 *
 * Authentification : clé API de l'utilisateur (« Authorization: Bearer <clé> »).
 * Les outils proposés dépendent des droits de la clé (lecture seule ou lecture + écriture).
 * Chaque appel d'outil compte dans le quota de l'utilisateur et est journalisé.
 */

require_once __DIR__ . '/src/bootstrap.php';
require_once __DIR__ . '/src/McpTools.php';

const MCP_PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

$startedAt = microtime(true);
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

if ($method === 'OPTIONS') {
    http_response_code(204);
    header('Allow: POST');
    exit;
}
if ($method !== 'POST') {
    // Pas de flux serveur -> client (SSE) : la spécification autorise un 405 sur GET
    http_response_code(405);
    header('Allow: POST');
    exit;
}
if (!is_configured()) {
    send_json(rpc_error(null, -32000, 'Le CRM n\'est pas encore configuré.'), 503);
}

// Authentification avant tout traitement
try {
    $auth = ApiAccess::authenticate(ApiAccess::presentedKey());
} catch (CrmError $e) {
    ApiAccess::log(null, null, 'mcp', 'auth', $e->status, $startedAt, $e->getMessage());
    send_json(rpc_error(null, -32001, $e->getMessage()), $e->status, ['WWW-Authenticate' => 'Bearer realm="crm"']);
}
Audit::setContext($auth['user']['id'], 'mcp', null, 'clé « ' . $auth['key']['name'] . ' »');
crm()->migrateCompaniesToAccounts();

$message = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($message)) {
    send_json(rpc_error(null, -32700, 'JSON invalide.'), 400);
}

// Lot de messages (anciennes versions du protocole) ou message unique
if (array_is_list($message)) {
    $responses = array_values(array_filter(array_map(fn($item) => is_array($item) ? mcp_handle($item, $auth, $startedAt) : rpc_error(null, -32600, 'Requête invalide.'), $message)));
    if (!$responses) {
        http_response_code(202);
        exit;
    }
    send_json($responses);
}
$response = mcp_handle($message, $auth, $startedAt);
if ($response === null) {
    http_response_code(202); // notification : pas de réponse
    exit;
}
send_json($response);

/** Traite un message JSON-RPC ; null pour une notification. */
function mcp_handle(array $message, array $auth, float $startedAt): ?array
{
    $id = $message['id'] ?? null;
    $rpcMethod = (string) ($message['method'] ?? '');
    $params = is_array($message['params'] ?? null) ? $message['params'] : [];
    $isNotification = !array_key_exists('id', $message);

    if (($message['jsonrpc'] ?? null) !== '2.0' || $rpcMethod === '') {
        return $isNotification ? null : rpc_error($id, -32600, 'Requête JSON-RPC invalide.');
    }
    if ($isNotification) {
        return null; // notifications/initialized, notifications/cancelled… : rien à faire
    }

    switch ($rpcMethod) {
        case 'initialize':
            $requested = (string) ($params['protocolVersion'] ?? '');
            return rpc_result($id, [
                'protocolVersion' => in_array($requested, MCP_PROTOCOL_VERSIONS, true) ? $requested : MCP_PROTOCOL_VERSIONS[0],
                'capabilities' => ['tools' => ['listChanged' => false]],
                'serverInfo' => ['name' => 'crm', 'title' => 'CRM', 'version' => CRM_VERSION],
                'instructions' => McpTools::INSTRUCTIONS
                    . ($auth['key']['scope'] === 'read' ? ' Cette clé est en lecture seule : seuls les outils de consultation sont disponibles.' : ''),
            ]);

        case 'ping':
            return rpc_result($id, new stdClass());

        case 'tools/list':
            return rpc_result($id, ['tools' => McpTools::definitions($auth['key']['scope'])]);

        case 'tools/call':
            $name = (string) ($params['name'] ?? '');
            $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
            if (!McpTools::exists($name)) {
                return rpc_error($id, -32602, "Outil inconnu : {$name}");
            }
            $action = "tools/call {$name}";
            try {
                ApiAccess::consumeQuota($auth['user']);
                $result = McpTools::call($name, $arguments, $auth);
                ApiAccess::log($auth['user'], $auth['key'], 'mcp', $action, 200, $startedAt);
                return rpc_result($id, [
                    'content' => [['type' => 'text', 'text' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)]],
                    'isError' => false,
                ]);
            } catch (QuotaExceeded $e) {
                ApiAccess::log($auth['user'], $auth['key'], 'mcp', $action, 429, $startedAt, $e->getMessage());
                return rpc_result($id, tool_error($e->getMessage()));
            } catch (CrmError $e) {
                // Erreur métier : renvoyée comme résultat d'outil, pour que le modèle puisse corriger son appel
                ApiAccess::log($auth['user'], $auth['key'], 'mcp', $action, $e->status, $startedAt, $e->getMessage());
                return rpc_result($id, tool_error($e->getMessage() . " (code : {$e->errorCode})"));
            } catch (Throwable $e) {
                error_log('[CRM MCP] ' . $e);
                ApiAccess::log($auth['user'], $auth['key'], 'mcp', $action, 500, $startedAt, 'Erreur interne');
                return rpc_result($id, tool_error('Erreur interne du serveur.'));
            }

        case 'resources/list':
            return rpc_result($id, ['resources' => []]);
        case 'prompts/list':
            return rpc_result($id, ['prompts' => []]);
    }
    return rpc_error($id, -32601, "Méthode non prise en charge : {$rpcMethod}");
}

function rpc_result(mixed $id, mixed $result): array
{
    return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
}

function rpc_error(mixed $id, int $code, string $message): array
{
    return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
}

function tool_error(string $message): array
{
    return ['content' => [['type' => 'text', 'text' => $message]], 'isError' => true];
}
