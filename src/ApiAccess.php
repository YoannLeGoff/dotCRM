<?php

declare(strict_types=1);

/**
 * Accès API par utilisateur : clés personnelles (lecture seule ou lecture + écriture),
 * quotas par heure et par jour, journal des appels.
 *
 * Stockage :
 *  - data/api_keys.json      clés (seule l'empreinte SHA-256 du secret est conservée)
 *  - data/api_usage.json     compteurs de quota par utilisateur
 *  - data/api_logs/AAAA-MM.jsonl  journal, une ligne JSON par appel (ajout en fin de fichier)
 */
final class ApiAccess
{
    public const SCOPES = ['read' => 'Lecture seule', 'write' => 'Lecture + écriture'];
    private const KEY_PREFIX = 'crm_';
    private const LAST_USED_PRECISION = 60; // secondes : évite de réécrire api_keys.json à chaque appel

    // ---------- Clés ----------

    /** @return array{0:array, 1:string} la clé enregistrée et son secret (à afficher une seule fois) */
    public static function createKey(string $userId, string $name, string $scope): array
    {
        if (!isset(self::SCOPES[$scope])) {
            throw new CrmError('validation_error', 'Droits inconnus.', 422);
        }
        $name = mb_substr(trim($name), 0, 80);
        if ($name === '') {
            throw new CrmError('validation_error', 'Donnez un nom à la clé (ex. « Claude Desktop »).', 422);
        }
        $secret = self::KEY_PREFIX . bin2hex(random_bytes(24));
        $key = [
            'id' => new_id('k'),
            'user_id' => $userId,
            'name' => $name,
            'scope' => $scope,
            'prefix' => substr($secret, 0, 12),
            'hash' => hash('sha256', $secret),
            'created_at' => now(),
            'last_used_at' => null,
            'revoked_at' => null,
        ];
        store('api_keys')->insert($key);
        Audit::record('create', 'api_key', $key['id'], $key['name'] . ' (' . Users::label(Users::find($userId)) . ')',
            ['name' => [null, $key['name']], 'scope' => [null, $key['scope']], 'user_id' => [null, $userId]]);
        return [$key, $secret];
    }

    /** Clés d'un utilisateur, les plus récentes d'abord (révoquées comprises). */
    public static function keysOf(string $userId): array
    {
        $keys = array_values(array_filter(store('api_keys')->all(), fn($key) => $key['user_id'] === $userId));
        usort($keys, fn($a, $b) => strcmp($b['created_at'], $a['created_at']));
        return $keys;
    }

    public static function revokeKey(string $keyId, string $userId): bool
    {
        $revoked = null;
        store('api_keys')->mutate(function (array &$rows) use ($keyId, $userId, &$revoked): void {
            foreach ($rows as &$row) {
                if ($row['id'] === $keyId && $row['user_id'] === $userId && $row['revoked_at'] === null) {
                    $row['revoked_at'] = now();
                    $revoked = $row;
                }
            }
            unset($row);
        });
        if ($revoked) {
            Audit::record('revoke', 'api_key', $revoked['id'], $revoked['name'] . ' (' . Users::label(Users::find($userId)) . ')');
        }
        return $revoked !== null;
    }

    /** Toutes les clés (vue administrateur), les plus récentes d'abord. */
    public static function allKeys(): array
    {
        $keys = store('api_keys')->all();
        usort($keys, fn($a, $b) => strcmp($b['created_at'], $a['created_at']));
        return $keys;
    }

    /** Révocation par un administrateur (clé de n'importe quel utilisateur). */
    public static function revokeAnyKey(string $keyId): bool
    {
        $key = store('api_keys')->find($keyId);
        return $key !== null && self::revokeKey($keyId, $key['user_id']);
    }

    public static function revokeAllKeys(string $userId): void
    {
        $revoked = [];
        store('api_keys')->mutate(function (array &$rows) use ($userId, &$revoked): void {
            foreach ($rows as &$row) {
                if ($row['user_id'] === $userId && $row['revoked_at'] === null) {
                    $row['revoked_at'] = now();
                    $revoked[] = $row;
                }
            }
            unset($row);
        });
        foreach ($revoked as $key) {
            Audit::record('revoke', 'api_key', $key['id'], $key['name'], [], 'Toutes les clés de l\'utilisateur révoquées');
        }
    }

    /** Lit la clé envoyée (Authorization: Bearer … ou X-API-Key: …). */
    public static function presentedKey(): ?string
    {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if ($header === '' && function_exists('getallheaders')) {
            foreach (getallheaders() as $name => $value) {
                if (strcasecmp($name, 'Authorization') === 0) {
                    $header = $value;
                }
            }
        }
        if (preg_match('/^Bearer\s+(\S+)$/i', trim($header), $matches)) {
            return $matches[1];
        }
        $key = trim((string) ($_SERVER['HTTP_X_API_KEY'] ?? ''));
        return $key !== '' ? $key : null;
    }

    /**
     * Vérifie la clé et le compte associé.
     * @return array{user:array, key:array}
     */
    public static function authenticate(?string $secret): array
    {
        if ($secret === null || !str_starts_with($secret, self::KEY_PREFIX)) {
            throw new CrmError('unauthorized', 'Clé API manquante ou invalide. Envoyez-la dans l\'en-tête « Authorization: Bearer <clé> ».', 401);
        }
        $hash = hash('sha256', $secret);
        $key = null;
        foreach (store('api_keys')->all() as $row) {
            if (hash_equals($row['hash'], $hash)) {
                $key = $row;
            }
        }
        if ($key === null || $key['revoked_at'] !== null) {
            throw new CrmError('unauthorized', 'Clé API inconnue ou révoquée.', 401);
        }
        $user = Users::find($key['user_id']);
        if ($user === null || !$user['active']) {
            throw new CrmError('account_disabled', 'Le compte associé à cette clé est désactivé.', 403);
        }
        if ($key['last_used_at'] === null || time() - strtotime($key['last_used_at']) > self::LAST_USED_PRECISION) {
            store('api_keys')->mutate(function (array &$rows) use ($key): void {
                foreach ($rows as &$row) {
                    if ($row['id'] === $key['id']) {
                        $row['last_used_at'] = now();
                    }
                }
                unset($row);
            });
        }
        return ['user' => $user, 'key' => $key];
    }

    public static function requireScope(array $key, string $scope): void
    {
        if ($scope === 'write' && $key['scope'] !== 'write') {
            throw new CrmError('forbidden', 'Cette clé API est en lecture seule : action non autorisée.', 403);
        }
    }

    // ---------- Quotas ----------

    /**
     * Compte un appel pour l'utilisateur et refuse s'il dépasse son quota (HTTP 429).
     * @return array{per_hour:int, per_day:int, used_hour:int, used_day:int}
     */
    public static function consumeQuota(array $user): array
    {
        $limits = Users::quotas($user);
        $hourKey = date('YmdH');
        $dayKey = date('Ymd');
        $state = null;
        $exceeded = null;
        self::usageStore()->mutate(function (array &$rows) use ($user, $limits, $hourKey, $dayKey, &$state, &$exceeded): void {
            $usage = $rows[$user['id']] ?? [];
            $usage = [
                'hour' => $hourKey,
                'hour_count' => ($usage['hour'] ?? null) === $hourKey ? (int) $usage['hour_count'] : 0,
                'day' => $dayKey,
                'day_count' => ($usage['day'] ?? null) === $dayKey ? (int) $usage['day_count'] : 0,
            ];
            if ($limits['per_hour'] > 0 && $usage['hour_count'] >= $limits['per_hour']) {
                $exceeded = 'hour';
            } elseif ($limits['per_day'] > 0 && $usage['day_count'] >= $limits['per_day']) {
                $exceeded = 'day';
            } else {
                $usage['hour_count']++;
                $usage['day_count']++;
            }
            $rows[$user['id']] = $usage;
            $state = $usage;
        });
        $result = $limits + ['used_hour' => $state['hour_count'], 'used_day' => $state['day_count']];
        if ($exceeded !== null) {
            $retryAfter = $exceeded === 'hour' ? 3600 - (time() % 3600) : strtotime('tomorrow') - time();
            throw new QuotaExceeded($result, $retryAfter, $exceeded);
        }
        return $result;
    }

    /** Consommation actuelle sans compter d'appel. */
    public static function usage(array $user): array
    {
        $usage = self::usageStore()->all()[$user['id']] ?? [];
        return Users::quotas($user) + [
            'used_hour' => ($usage['hour'] ?? null) === date('YmdH') ? (int) $usage['hour_count'] : 0,
            'used_day' => ($usage['day'] ?? null) === date('Ymd') ? (int) $usage['day_count'] : 0,
        ];
    }

    public static function rateLimitHeaders(array $quota): array
    {
        if ($quota['per_hour'] <= 0) {
            return [];
        }
        return [
            'X-RateLimit-Limit' => (string) $quota['per_hour'],
            'X-RateLimit-Remaining' => (string) max(0, $quota['per_hour'] - $quota['used_hour']),
            'X-RateLimit-Reset' => (string) (time() - (time() % 3600) + 3600),
        ];
    }

    private static function usageStore(): JsonStore
    {
        // Objet {user_id: compteurs} et non une liste : les clés doivent être conservées
        static $store = null;
        return $store ??= new JsonStore(CRM_ROOT . '/data/api_usage.json', preserveKeys: true);
    }

    // ---------- Journal ----------

    /**
     * @param string $channel "rest" ou "mcp"
     * @param string $action  ex. "GET /v1/contacts" ou "tools/call search_contacts"
     */
    public static function log(?array $user, ?array $key, string $channel, string $action, int $status, float $startedAt, string $detail = ''): void
    {
        $directory = CRM_ROOT . '/data/api_logs';
        if (!is_dir($directory)) {
            mkdir($directory, 0700, true);
        }
        $line = json_encode([
            'at' => now(),
            'user_id' => $user['id'] ?? null,
            'key_id' => $key['id'] ?? null,
            'key_name' => $key['name'] ?? null,
            'channel' => $channel,
            'action' => $action,
            'status' => $status,
            'ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'ip' => $_SERVER['REMOTE_ADDR'] ?? null,
            'detail' => mb_substr($detail, 0, 300),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        file_put_contents($directory . '/' . date('Y-m') . '.jsonl', $line . "\n", FILE_APPEND | LOCK_EX);
    }

    /** Derniers appels (mois en cours et précédent), les plus récents d'abord. */
    public static function recentLogs(?string $userId = null, int $limit = 50): array
    {
        $entries = [];
        foreach ([date('Y-m'), date('Y-m', strtotime('first day of last month'))] as $month) {
            $file = CRM_ROOT . '/data/api_logs/' . $month . '.jsonl';
            if (!is_file($file)) {
                continue;
            }
            $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            for ($i = count($lines) - 1; $i >= 0 && count($entries) < $limit; $i--) {
                $entry = json_decode($lines[$i], true);
                if (is_array($entry) && ($userId === null || $entry['user_id'] === $userId)) {
                    $entries[] = $entry;
                }
            }
            if (count($entries) >= $limit) {
                break;
            }
        }
        return $entries;
    }
}

final class QuotaExceeded extends RuntimeException
{
    public function __construct(public readonly array $quota, public readonly int $retryAfter, string $period)
    {
        parent::__construct($period === 'hour'
            ? "Quota horaire atteint ({$quota['per_hour']} appels par heure). Réessayez dans " . (int) ceil($retryAfter / 60) . ' min.'
            : "Quota journalier atteint ({$quota['per_day']} appels par jour). Réessayez demain.");
    }
}
