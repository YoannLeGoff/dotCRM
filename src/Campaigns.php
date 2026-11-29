<?php

declare(strict_types=1);

/**
 * Campagnes (data/campaigns.json) : une sélection de contacts, distincte des vues.
 * Une campagne est alimentée à la demande (« Ajouter à une campagne ») depuis une ou plusieurs vues,
 * une recherche de contacts ou contact par contact. Les contacts ajoutés sont figés : si la vue change
 * ensuite, la campagne ne bouge pas. Chaque membre garde sa provenance (date, auteur, source).
 */
final class Campaigns
{
    public const STATUSES = ['draft' => 'Brouillon', 'active' => 'En cours', 'closed' => 'Terminée'];

    /** Campagnes : en cours, puis brouillons, puis terminées ; les plus récentes d'abord. */
    public static function all(): array
    {
        $rank = ['active' => 0, 'draft' => 1, 'closed' => 2];
        $campaigns = store('campaigns')->all();
        usort($campaigns, fn($a, $b) => [$rank[$a['status']] ?? 3, $b['updated_at']] <=> [$rank[$b['status']] ?? 3, $a['updated_at']]);
        return $campaigns;
    }

    public static function get(string $id): array
    {
        return store('campaigns')->find($id) ?? throw new CrmError('campaign_not_found', 'Campagne introuvable.', 404);
    }

    /** Campagnes auxquelles on peut encore ajouter des contacts. */
    public static function open(): array
    {
        return array_values(array_filter(self::all(), fn($campaign) => $campaign['status'] !== 'closed'));
    }

    public static function canDelete(array $campaign, array $user): bool
    {
        return $campaign['owner_id'] === $user['id'] || $user['role'] === 'admin';
    }

    /** Crée ($id null) ou modifie le nom, la description et le statut. */
    public static function save(?string $id, array $data, array $user): array
    {
        $name = mb_substr(trim((string) ($data['name'] ?? '')), 0, 120);
        if ($name === '') {
            throw new CrmError('validation_error', 'Le nom de la campagne est obligatoire.', 422);
        }
        $status = (string) ($data['status'] ?? 'draft');
        if (!isset(self::STATUSES[$status])) {
            throw new CrmError('validation_error', 'Statut inconnu.', 422);
        }
        $fields = ['name' => $name, 'description' => mb_substr(trim((string) ($data['description'] ?? '')), 0, 2000), 'status' => $status];
        $before = $after = null;
        store('campaigns')->mutate(function (array &$rows) use ($id, $fields, $user, &$before, &$after): void {
            foreach ($rows as $row) {
                if ($row['id'] !== $id && mb_strtolower($row['name']) === mb_strtolower($fields['name'])) {
                    throw new CrmError('campaign_already_exists', "Une campagne porte déjà ce nom : {$fields['name']}", 409);
                }
            }
            if ($id === null) {
                $after = ['id' => new_id('k')] + $fields + ['owner_id' => $user['id'], 'members' => [], 'sources' => [],
                    'created_at' => now(), 'updated_at' => now(), 'updated_by' => $user['id']];
                $rows[] = $after;
                return;
            }
            foreach ($rows as $i => $row) {
                if ($row['id'] === $id) {
                    $before = $row;
                    $rows[$i] = $after = array_merge($row, $fields, ['updated_at' => now(), 'updated_by' => $user['id']]);
                    return;
                }
            }
            throw new CrmError('campaign_not_found', 'Campagne introuvable.', 404);
        });
        $strip = fn(array $campaign) => array_diff_key($campaign, ['members' => 1, 'sources' => 1]);
        Audit::record($before ? 'update' : 'create', 'campaign', $after['id'], $after['name'], Audit::diff($before ? $strip($before) : [], $strip($after)));
        return $after;
    }

    public static function delete(string $id, array $user): void
    {
        $campaign = self::get($id);
        if (!self::canDelete($campaign, $user)) {
            throw new CrmError('forbidden', 'Seul l\'auteur de la campagne ou un administrateur peut la supprimer.', 403);
        }
        store('campaigns')->delete($id);
        Audit::record('delete', 'campaign', $id, $campaign['name'], [], count($campaign['members']) . ' contact(s) dans la campagne');
    }

    /**
     * Ajoute des contacts (sans doublon). $source : ['type' => view|search|manual, 'label' => texte, 'view_id' => ?].
     * @return array{added:int, already:int}
     */
    public static function addContacts(string $id, array $contactIds, array $source, array $user): array
    {
        $known = array_flip(array_column(store('contacts')->all(), 'id'));
        $contactIds = array_values(array_unique(array_filter(array_map('strval', $contactIds), fn($cid) => isset($known[$cid]))));
        $result = ['added' => 0, 'already' => 0];
        $campaign = null;
        store('campaigns')->mutate(function (array &$rows) use ($id, $contactIds, $source, $user, &$result, &$campaign): void {
            foreach ($rows as $i => $row) {
                if ($row['id'] !== $id) {
                    continue;
                }
                if ($row['status'] === 'closed') {
                    throw new CrmError('campaign_closed', 'Cette campagne est terminée : on ne peut plus y ajouter de contacts.', 422);
                }
                $members = array_flip(array_column($row['members'], 'contact_id'));
                $sourceLabel = mb_substr((string) ($source['label'] ?? ''), 0, 200);
                foreach ($contactIds as $contactId) {
                    if (isset($members[$contactId])) {
                        $result['already']++;
                        continue;
                    }
                    $row['members'][] = ['contact_id' => $contactId, 'added_at' => now(), 'added_by' => $user['id'], 'source' => $sourceLabel];
                    $members[$contactId] = true;
                    $result['added']++;
                }
                $row['sources'][] = ['type' => (string) ($source['type'] ?? 'manual'), 'label' => $sourceLabel, 'view_id' => $source['view_id'] ?? null,
                    'added' => $result['added'], 'at' => now(), 'by' => $user['id']];
                $row['updated_at'] = now();
                $row['updated_by'] = $user['id'];
                $rows[$i] = $campaign = $row;
                return;
            }
            throw new CrmError('campaign_not_found', 'Campagne introuvable.', 404);
        });
        Audit::record('update', 'campaign', $id, $campaign['name'], [],
            "{$result['added']} contact(s) ajouté(s)" . (($source['label'] ?? '') !== '' ? ' depuis ' . $source['label'] : '') . ($result['already'] ? " ({$result['already']} déjà présent(s))" : ''));
        return $result;
    }

    public static function removeContact(string $id, string $contactId, array $user): void
    {
        $campaign = null;
        $removed = false;
        store('campaigns')->mutate(function (array &$rows) use ($id, $contactId, $user, &$campaign, &$removed): void {
            foreach ($rows as $i => $row) {
                if ($row['id'] === $id) {
                    $count = count($row['members']);
                    $row['members'] = array_values(array_filter($row['members'], fn($member) => $member['contact_id'] !== $contactId));
                    $removed = count($row['members']) < $count;
                    $row['updated_at'] = now();
                    $row['updated_by'] = $user['id'];
                    $rows[$i] = $campaign = $row;
                    return;
                }
            }
            throw new CrmError('campaign_not_found', 'Campagne introuvable.', 404);
        });
        if ($removed) {
            $contact = store('contacts')->find($contactId);
            Audit::record('update', 'campaign', $id, $campaign['name'], ['member' => [$contactId, null]], 'Contact retiré : ' . ($contact['email'] ?? $contactId));
        }
    }

    /** Campagnes dont le contact est membre, avec la date et la source de son ajout. */
    public static function membershipsOf(string $contactId): array
    {
        $memberships = [];
        foreach (store('campaigns')->all() as $campaign) {
            foreach ($campaign['members'] as $member) {
                if ($member['contact_id'] === $contactId) {
                    $memberships[] = ['campaign' => $campaign, 'member' => $member];
                }
            }
        }
        return $memberships;
    }
}
