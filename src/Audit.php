<?php

declare(strict_types=1);

/**
 * Journal d'audit : qui a modifié quoi, quand, par quel canal, avec le détail avant / après.
 *
 * Stockage : data/audit/AAAA-MM.jsonl, une ligne JSON par événement, en ajout seul (jamais réécrit).
 * Le contexte (auteur, canal, administrateur en impersonation) est fixé une fois par requête
 * par le point d'entrée (index.php, api.php, mcp.php, outils en ligne de commande).
 */
final class Audit
{
    public const ENTITIES = [
        'contact' => 'Contact', 'account' => 'Compte', 'list' => 'Liste', 'tag' => 'Tag',
        'user' => 'Utilisateur', 'api_key' => 'Clé API', 'settings' => 'Réglages', 'session' => 'Session', 'view' => 'Vue', 'note' => 'Fil d\'activité', 'campaign' => 'Campagne',
    ];
    public const CHANNELS = ['web' => 'Interface', 'rest' => 'API REST', 'mcp' => 'Claude (MCP)', 'import' => 'Import CSV', 'cli' => 'Ligne de commande'];
    public const ACTIONS = [
        'create' => 'Création', 'update' => 'Modification', 'delete' => 'Suppression',
        'login' => 'Connexion', 'impersonate_start' => 'Début d\'impersonation', 'impersonate_stop' => 'Fin d\'impersonation',
        'revoke' => 'Révocation',
    ];
    /** Champs jamais recopiés dans le journal (on note seulement qu'ils ont changé). */
    private const SECRET_FIELDS = ['password', 'password_hash', 'hash'];
    /** Champs techniques ignorés dans les différences. */
    private const IGNORED_FIELDS = ['updated_at', 'updated_by', 'created_at', 'created_by', 'contact_count', 'last_login_at', 'last_used_at'];

    private static array $context = ['actor_id' => null, 'channel' => 'cli', 'impersonator_id' => null, 'via' => null];

    /** @param string|null $via précision libre (ex. nom de la clé API utilisée) */
    public static function setContext(?string $actorId, string $channel, ?string $impersonatorId = null, ?string $via = null): void
    {
        self::$context = ['actor_id' => $actorId, 'channel' => $channel, 'impersonator_id' => $impersonatorId, 'via' => $via];
    }

    /** Exécute $callback avec un autre canal (ex. « import »), puis rétablit le contexte. */
    public static function withChannel(string $channel, callable $callback): mixed
    {
        $saved = self::$context;
        self::$context['channel'] = $channel;
        try {
            return $callback();
        } finally {
            self::$context = $saved;
        }
    }

    public static function channel(): string
    {
        return self::$context['channel'];
    }

    /**
     * Enregistre un événement.
     * @param array $changes [champ => [avant, après]] ; voir diff()
     */
    public static function record(string $action, string $entity, ?string $entityId, string $label, array $changes = [], string $detail = ''): void
    {
        if ($action === 'update' && !$changes && $detail === '') {
            return; // rien n'a réellement changé
        }
        $directory = CRM_ROOT . '/data/audit';
        if (!is_dir($directory)) {
            mkdir($directory, 0700, true);
        }
        $line = json_encode(self::$context + [
            'at' => now(),
            'action' => $action,
            'entity' => $entity,
            'entity_id' => $entityId,
            'label' => mb_substr($label, 0, 200),
            'changes' => $changes ?: new stdClass(),
            'detail' => mb_substr($detail, 0, 500),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        file_put_contents($directory . '/' . date('Y-m') . '.jsonl', $line . "\n", FILE_APPEND | LOCK_EX);
    }

    /**
     * Différences entre deux versions d'une fiche : [champ => [avant, après]].
     * Création : $before = [] ; suppression : $after = [].
     */
    public static function diff(array $before, array $after): array
    {
        $changes = [];
        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $field) {
            if (in_array($field, self::IGNORED_FIELDS, true) || $field === 'id') {
                continue;
            }
            $old = $before[$field] ?? null;
            $new = $after[$field] ?? null;
            if (is_array($old) && is_array($new) && array_is_list($old) && array_is_list($new)) {
                sort($old);
                sort($new);
            }
            if ($old === $new || (($old === null || $old === '' || $old === []) && ($new === null || $new === '' || $new === []))) {
                continue;
            }
            $changes[$field] = in_array($field, self::SECRET_FIELDS, true) ? ['•••', '•••'] : [$old, $new];
        }
        return $changes;
    }

    /**
     * Événements les plus récents d'abord.
     * @param array{entity?:string, entity_id?:string, actor_id?:string, channel?:string} $filters
     */
    public static function find(array $filters = [], int $limit = 100, int $offset = 0): array
    {
        $files = glob(CRM_ROOT . '/data/audit/*.jsonl') ?: [];
        rsort($files);
        $entries = [];
        $skipped = 0;
        foreach ($files as $file) {
            $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            for ($i = count($lines) - 1; $i >= 0; $i--) {
                $entry = json_decode($lines[$i], true);
                if (!is_array($entry) || !self::matches($entry, $filters)) {
                    continue;
                }
                if ($skipped < $offset) {
                    $skipped++;
                    continue;
                }
                $entries[] = $entry;
                if (count($entries) >= $limit) {
                    return $entries;
                }
            }
        }
        return $entries;
    }

    private static function matches(array $entry, array $filters): bool
    {
        foreach (['entity', 'entity_id', 'channel'] as $field) {
            if (($filters[$field] ?? '') !== '' && ($entry[$field] ?? null) !== $filters[$field]) {
                return false;
            }
        }
        // Un utilisateur : ses actions, y compris celles faites par un admin en son nom, et celles qu'il a faites en impersonation
        if (($filters['actor_id'] ?? '') !== '' && ($entry['actor_id'] ?? null) !== $filters['actor_id'] && ($entry['impersonator_id'] ?? null) !== $filters['actor_id']) {
            return false;
        }
        // Contact retiré d'une campagne (fil d'activité du contact)
        if (($filters['campaign_member'] ?? '') !== '') {
            if (($entry['entity'] ?? null) !== 'campaign' || ($entry['changes']['member'][0] ?? null) !== $filters['campaign_member']) {
                return false;
            }
        }
        // Contacts rattachés à un compte ou détachés de ce compte (fil d'activité du compte)
        if (($filters['account_link'] ?? '') !== '') {
            $change = $entry['changes']['account_id'] ?? null;
            if (($entry['entity'] ?? null) !== 'contact' || !is_array($change) || !in_array($filters['account_link'], $change, true)) {
                return false;
            }
        }
        return true;
    }
}
