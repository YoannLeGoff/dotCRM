<?php

declare(strict_types=1);

/**
 * Chargement commun à l'interface web (index.php), à l'API REST (api.php) et au serveur MCP (mcp.php).
 */

const CRM_ROOT = __DIR__ . '/..';
const CRM_VERSION = '1.1.0';

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/JsonStore.php';
require_once __DIR__ . '/Audit.php';
require_once __DIR__ . '/Crm.php';
require_once __DIR__ . '/Users.php';
require_once __DIR__ . '/ApiAccess.php';
require_once __DIR__ . '/Views.php';
require_once __DIR__ . '/Campaigns.php';

/** Configuration (config.php généré par setup.php), complétée par des valeurs par défaut. */
function config(): array
{
    static $config = null;
    if ($config === null) {
        $file = CRM_ROOT . '/config.php';
        $loaded = file_exists($file) ? require $file : [];
        $config = (is_array($loaded) ? $loaded : []) + [
            'api_quota_per_hour' => 500,   // par utilisateur ; 0 = illimité
            'api_quota_per_day' => 5000,
        ];
    }
    return $config;
}

/** Enregistre des réglages dans config.php (écriture atomique). */
function save_config(array $changes): void
{
    $file = CRM_ROOT . '/config.php';
    $current = file_exists($file) ? require $file : [];
    $current = is_array($current) ? $current : [];
    $content = "<?php\n\n// Généré par dotCRM. Ne pas versionner.\nreturn " . var_export(array_merge($current, $changes), true) . ";\n";
    $temporary = tempnam(CRM_ROOT, '.config-');
    if ($temporary === false || file_put_contents($temporary, $content) === false || !rename($temporary, $file)) {
        throw new CrmError('config_write_failed', 'Impossible d\'écrire config.php (droits du dossier ?).', 500);
    }
    if (function_exists('opcache_invalidate')) {
        opcache_invalidate($file, true);
    }
    Audit::record('update', 'settings', 'config', 'Réglages', Audit::diff(array_intersect_key($current, $changes), $changes));
}

function is_configured(): bool
{
    return file_exists(CRM_ROOT . '/config.php');
}

/** Un JsonStore par fichier de data/, partagé pendant la requête. */
function store(string $name): JsonStore
{
    static $stores = [];
    return $stores[$name] ??= new JsonStore(CRM_ROOT . '/data/' . $name . '.json');
}

function crm(): Crm
{
    static $crm = null;
    return $crm ??= new Crm(store('contacts'), store('lists'), store('accounts'), new JsonStore(CRM_ROOT . '/data/tags.json', preserveKeys: true), store('notes'));
}

/** URL de base de l'application (ex. http://localhost:8000 ou https://exemple.fr/crm). */
function base_url(): string
{
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $scheme = $https || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $directory = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return $scheme . '://' . $host . $directory;
}

/** Réponse JSON pour l'API et le serveur MCP. */
function send_json(mixed $payload, int $status = 200, array $headers = []): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    foreach ($headers as $name => $value) {
        header($name . ': ' . $value);
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}
