<?php

declare(strict_types=1);

/**
 * Import CSV de contacts, en une seule écriture par fichier JSON.
 * Les contacts existants sont retrouvés par email (y compris les doublons dans le CSV).
 *
 * Options : mode (fill = compléter les champs vides, replace = écraser, skip = ignorer les emails existants),
 * list_id (liste ajoutée à tous les contacts du fichier), tags (tags ajoutés à tous).
 *
 * @return array{added:int, updated:int, skipped:int, ignored:int}|array{error:string}
 */
function import_contacts_csv(string $path, JsonStore $contacts, JsonStore $lists, ?string $userId = null, array $options = []): array
{
    $mode = in_array($options['mode'] ?? '', ['fill', 'replace', 'skip'], true) ? $options['mode'] : 'replace';
    $extraTags = split_list((string) ($options['tags'] ?? ''));
    $extraListId = trim((string) ($options['list_id'] ?? ''));
    if ($extraListId !== '' && !$lists->find($extraListId)) {
        return ['error' => 'Liste introuvable.'];
    }
    $handle = fopen($path, 'r');
    if ($handle === false) {
        return ['error' => 'Impossible de lire le fichier CSV.'];
    }
    $firstLine = fgets($handle);
    if ($firstLine === false || trim($firstLine) === '') {
        fclose($handle);
        return ['error' => 'Le fichier CSV est vide.'];
    }
    $firstLine = preg_replace('/^\xEF\xBB\xBF/', '', $firstLine);
    $delimiter = csv_detect_delimiter($firstLine);
    $headers = array_map('csv_header_key', str_getcsv($firstLine, $delimiter));

    $column = fn(string $name): int|false => array_search($name, $headers, true);
    $emailIndex = $column('email');
    if ($emailIndex === false) {
        fclose($handle);
        return ['error' => 'La colonne email est obligatoire.'];
    }
    $fieldIndexes = [];
    foreach (['first_name', 'last_name', 'phone'] as $field) {
        $fieldIndexes[$field] = $column($field);
    }
    $tagsIndex = $column('tags');
    $listsIndex = $column('lists');
    $accountIndex = $column('account');
    $commentIndex = $column('comment'); // ajouté au fil d'activité du contact
    $notes = [];

    $stats = ['added' => 0, 'updated' => 0, 'skipped' => 0, 'ignored' => 0];
    $audit = []; // [avant, après] pour chaque contact créé ou modifié

    $lists->mutate(function (array &$listRows) use ($handle, $delimiter, $contacts, $emailIndex, $fieldIndexes, $tagsIndex, $listsIndex, $accountIndex, $userId, $mode, $extraTags, $extraListId, $commentIndex, &$notes, &$stats, &$audit): void {
        $listIdByName = [];
        foreach ($listRows as $list) {
            $listIdByName[mb_strtolower($list['name'])] = $list['id'];
        }

        $contacts->mutate(function (array &$contactRows) use ($handle, $delimiter, $emailIndex, $fieldIndexes, $tagsIndex, $listsIndex, $accountIndex, $userId, $mode, $extraTags, $extraListId, $commentIndex, &$notes, &$listRows, &$listIdByName, &$stats, &$audit): void {
            $accountIdByName = []; // cache : nom de compte -> id (le compte est créé s'il n'existe pas)
            $indexByEmail = [];
            foreach ($contactRows as $i => $contact) {
                $indexByEmail[normalize_email((string) ($contact['email'] ?? ''))] = $i;
            }

            while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
                if ($row === [null]) {
                    continue; // ligne vide
                }
                $email = normalize_email((string) ($row[$emailIndex] ?? ''));
                if (!validate_email($email)) {
                    $stats['ignored']++;
                    continue;
                }

                $position = $indexByEmail[$email] ?? null;
                if ($position !== null && $mode === 'skip') {
                    $stats['skipped']++;
                    continue;
                }

                $listIds = $extraListId !== '' ? [$extraListId] : [];
                if ($listsIndex !== false) {
                    foreach (split_list((string) ($row[$listsIndex] ?? '')) as $listName) {
                        $key = mb_strtolower($listName);
                        if (!isset($listIdByName[$key])) {
                            $newList = ['id' => new_id('l'), 'name' => $listName, 'description' => '',
                                'created_at' => now(), 'updated_at' => now(), 'created_by' => $userId, 'updated_by' => $userId];
                            $listRows[] = $newList;
                            $listIdByName[$key] = $newList['id'];
                        }
                        $listIds[] = $listIdByName[$key];
                    }
                }
                $tags = $tagsIndex !== false ? split_list((string) ($row[$tagsIndex] ?? '')) : [];

                $existing = $position !== null ? $contactRows[$position] : null;
                $contact = [
                    'id' => $existing['id'] ?? new_id('c'),
                    'email' => $email,
                ];
                foreach ($fieldIndexes as $field => $index) {
                    $value = $index !== false ? trim((string) ($row[$index] ?? '')) : '';
                    $current = (string) ($existing[$field] ?? '');
                    // Compléter : on ne touche pas à un champ déjà rempli ; remplacer : une cellule vide ne vide pas le champ
                    $contact[$field] = ($value === '' || ($mode === 'fill' && $current !== '')) ? $current : $value;
                }
                $accountId = $existing['account_id'] ?? null;
                if ($accountIndex !== false && !($mode === 'fill' && $accountId)) {
                    $accountName = trim((string) ($row[$accountIndex] ?? ''));
                    if ($accountName !== '') {
                        $accountId = $accountIdByName[mb_strtolower($accountName)] ??= crm()->accountIdForName($accountName, $userId);
                    }
                }
                $contact += [
                    'account_id' => $accountId,
                    // Remplacer : les tags du fichier remplacent ceux du contact ; compléter : ils s'ajoutent
                    'tags' => array_values(array_unique(array_merge(
                        $mode === 'replace' && $tags ? $tags : array_merge($existing['tags'] ?? [], $tags), $extraTags))),
                    'list_ids' => array_values(array_unique(array_merge($existing['list_ids'] ?? [], $listIds))),
                    'created_at' => $existing['created_at'] ?? now(),
                    'updated_at' => now(),
                    'created_by' => $existing['created_by'] ?? $userId,
                    'updated_by' => $userId,
                ];

                $comment = $commentIndex !== false ? trim((string) ($row[$commentIndex] ?? '')) : '';
                if ($comment !== '') {
                    $notes[] = ['entity' => 'contact', 'entity_id' => $contact['id'], 'type' => 'comment', 'text' => mb_substr($comment, 0, 4000)];
                }
                if ($existing && !Audit::diff($existing, $contact)) {
                    $stats['skipped']++;
                    continue; // rien de nouveau pour ce contact
                }
                $audit[] = [$existing ?? [], $contact];
                if ($position !== null) {
                    $contactRows[$position] = $contact;
                    $stats['updated']++;
                } else {
                    $contactRows[] = $contact;
                    $indexByEmail[$email] = array_key_last($contactRows);
                    $stats['added']++;
                }
            }
        });
    });

    fclose($handle);
    Audit::withChannel('import', function () use ($audit, $notes, $userId): void {
        foreach ($audit as [$before, $after]) {
            Audit::record($before ? 'update' : 'create', 'contact', $after['id'], $after['email'], Audit::diff($before, $after));
        }
        crm()->addNotes($notes, $userId);
    });
    return $stats;
}

function csv_detect_delimiter(string $line): string
{
    $counts = [';' => substr_count($line, ';'), ',' => substr_count($line, ','), "\t" => substr_count($line, "\t")];
    arsort($counts);
    $best = array_key_first($counts);
    return $counts[$best] > 0 ? $best : ';';
}

/** Ramène un en-tête de colonne à un nom de champ connu (accepte les variantes françaises et anglaises). */
function csv_header_key(?string $header): string
{
    $key = strtolower(trim((string) $header));
    $key = strtr($key, ['é' => 'e', 'è' => 'e', 'ê' => 'e', 'É' => 'e', ' ' => '_', '-' => '_']);
    $aliases = [
        'e_mail' => 'email', 'mail' => 'email', 'courriel' => 'email',
        'firstname' => 'first_name', 'prenom' => 'first_name',
        'lastname' => 'last_name', 'nom' => 'last_name',
        'telephone' => 'phone', 'tel' => 'phone', 'sms' => 'phone',
        'company' => 'account', 'societe' => 'account', 'entreprise' => 'account', 'compte' => 'account',
        'organisation' => 'account', 'organization' => 'account', 'structure' => 'account',
        'commentaire' => 'comment', 'commentaires' => 'comment', 'notes' => 'comment', 'note' => 'comment', 'remarque' => 'comment',
        'tag' => 'tags', 'listes' => 'lists', 'list' => 'lists', 'liste' => 'lists',
    ];
    return $aliases[$key] ?? $key;
}

/**
 * Import CSV de comptes. Colonne obligatoire : nom (name, compte, organisation, société…).
 * $mode pour un compte du même nom : fill, replace ou skip (voir Crm::importAccounts()).
 *
 * @return array{added:int, updated:int, skipped:int, ignored:int}|array{error:string}
 */
function import_accounts_csv(string $path, string $mode, ?string $userId = null): array
{
    $handle = fopen($path, 'r');
    if ($handle === false) {
        return ['error' => 'Impossible de lire le fichier CSV.'];
    }
    $firstLine = fgets($handle);
    if ($firstLine === false || trim($firstLine) === '') {
        fclose($handle);
        return ['error' => 'Le fichier CSV est vide.'];
    }
    $firstLine = preg_replace('/^\xEF\xBB\xBF/', '', $firstLine);
    $delimiter = csv_detect_delimiter($firstLine);
    $headers = array_map('csv_account_header_key', str_getcsv($firstLine, $delimiter));
    if (!in_array('name', $headers, true)) {
        fclose($handle);
        return ['error' => 'La colonne du nom du compte est obligatoire (nom, compte, organisation…).'];
    }
    $rows = [];
    $comments = []; // nom du compte -> commentaires (ajoutés au fil d'activité)
    while (($line = fgetcsv($handle, 0, $delimiter)) !== false) {
        if ($line === [null]) {
            continue;
        }
        $data = [];
        foreach ($headers as $index => $field) {
            if (in_array($field, [...Crm::ACCOUNT_FIELDS, 'comment'], true) && !isset($data[$field])) {
                $data[$field] = trim((string) ($line[$index] ?? ''));
            }
        }
        if (($data['comment'] ?? '') !== '' && ($data['name'] ?? '') !== '') {
            $comments[mb_strtolower($data['name'])][] = mb_substr($data['comment'], 0, 4000);
        }
        unset($data['comment']);
        $rows[] = $data;
    }
    fclose($handle);
    $crm = crm();
    $stats = $crm->importAccounts($rows, $mode, $userId);
    $notes = [];
    foreach ($comments as $name => $texts) {
        if ($account = $crm->findAccountByName($name)) {
            foreach ($texts as $text) {
                $notes[] = ['entity' => 'account', 'entity_id' => $account['id'], 'type' => 'comment', 'text' => $text];
            }
        }
    }
    $crm->addNotes($notes, $userId);
    return $stats;
}

/** En-tête de colonne d'un CSV de comptes -> champ de compte. */
function csv_account_header_key(?string $header): string
{
    $key = strtolower(trim((string) $header));
    $key = strtr($key, ['é' => 'e', 'è' => 'e', 'ê' => 'e', 'É' => 'e', ' ' => '_', '-' => '_']);
    $aliases = [
        'nom' => 'name', 'compte' => 'name', 'account' => 'name', 'organisation' => 'name', 'organization' => 'name',
        'societe' => 'name', 'company' => 'name', 'entreprise' => 'name', 'structure' => 'name', 'raison_sociale' => 'name',
        'site' => 'website', 'site_web' => 'website', 'url' => 'website', 'web' => 'website',
        'telephone' => 'phone', 'tel' => 'phone',
        'ville' => 'city', 'commune' => 'city',
        'commentaire' => 'comment', 'commentaires' => 'comment', 'notes' => 'comment', 'note' => 'comment', 'remarque' => 'comment',
    ];
    return $aliases[$key] ?? $key;
}

/** Modèles CSV proposés au téléchargement (en-têtes + une ligne d'exemple). */
const CSV_TEMPLATES = [
    'contacts' => [['email', 'prenom', 'nom', 'telephone', 'compte', 'tags', 'listes', 'commentaire'],
        ['marie.durand@exemple.fr', 'Marie', 'Durand', '01 23 45 67 89', 'Association Exemple', 'benevole,culture', 'Newsletter', 'Rencontrée au salon 2026']],
    'accounts' => [['nom', 'site', 'telephone', 'ville', 'description', 'commentaire'],
        ['Association Exemple', 'https://exemple.fr', '01 23 45 67 89', 'Rennes', 'Association culturelle', 'Partenaire depuis 2024']],
];

