<?php

declare(strict_types=1);

/**
 * Jeu de données de test pour le développement local (80 à 150 contacts par liste).
 *
 *   php tools/seed.php          ajoute les données (sans doublon, relançable)
 *   php tools/seed.php --reset  supprime d'abord les données de test, puis les recrée
 *   php tools/seed.php --purge  supprime les données de test sans les recréer
 *
 * Tout est fictif : villes inventées, domaines en .test (réservés, jamais routables),
 * téléphones en 01 99 00 xx xx (plage réservée à la fiction par l'ARCEP).
 * Chaque contact porte le tag "jeu-de-test", chaque liste finit par "(test)" et chaque compte
 * a pour description « Compte fictif (jeu de test). ».
 * Le tirage aléatoire a une graine fixe : chaque exécution produit les mêmes contacts.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/src/helpers.php';
require_once dirname(__DIR__) . '/src/JsonStore.php';

const SEED_TAG = 'jeu-de-test';
const SEED_ACCOUNT_DESCRIPTION = 'Compte fictif (jeu de test).';

$listDefinitions = [
    'media' => ['name' => 'Media/Presse (test)', 'description' => 'Journalistes et rédactions fictifs (jeu de test).', 'count' => 95],
    'asso' => ['name' => 'Associations (test)', 'description' => 'Associations fictives (jeu de test).', 'count' => 118],
    'public' => ['name' => 'Entitée publique (test)', 'description' => 'Collectivités et établissements publics fictifs (jeu de test).', 'count' => 108],
];

// Contacts partagés : 1 contact média sur 12 et 1 contact public sur 15 sont aussi dans « Associations »
$alsoInAsso = ['media' => 12, 'public' => 15];

$places = [
    'Saint-Exemple', 'Villefictive', 'Bourg-sur-Test', 'Val-Imaginaire', 'Port-Fictif',
    'Beaulieu-les-Essais', 'Haut-Pré-Lointain', 'Montfictif', 'La Roche-Inventée', 'Sainte-Maquette',
];

// [modèle d'organisation, tags de l'organisation] ; {lieu} est remplacé par une ville fictive
$templates = [
    'media' => [
        ['La Gazette de {lieu}', ['presse-ecrite', 'presse-locale']],
        ['Radio {lieu} FM', ['radio']],
        ['Télé {lieu}', ['tv']],
        ['Le Courrier de {lieu}', ['presse-ecrite', 'presse-regionale']],
        ['{lieu} Webmag', ['web']],
        ['L\'Hebdo de {lieu}', ['presse-ecrite', 'presse-locale']],
        ['Podcast Voix de {lieu}', ['podcast']],
        ['Agence Info {lieu}', ['agence-de-presse']],
    ],
    'asso' => [
        ['Les Amis du Jardin de {lieu}', ['environnement']],
        ['Union Sportive de {lieu}', ['sport']],
        ['Comité des Fêtes de {lieu}', ['culture', 'evenementiel']],
        ['Solidarité {lieu}', ['social']],
        ['Collectif Vélo {lieu}', ['mobilite', 'environnement']],
        ['Lire à {lieu}', ['education', 'culture']],
        ['Harmonie Musicale de {lieu}', ['culture']],
        ['Entraide Seniors {lieu}', ['social', 'seniors']],
        ['Association des Parents d\'Élèves de {lieu}', ['education']],
        ['Club Photo de {lieu}', ['culture', 'loisirs']],
    ],
    'public' => [
        ['Mairie de {lieu}', ['mairie']],
        ['CCAS de {lieu}', ['social', 'etablissement-public']],
        ['Communauté de communes de {lieu}', ['intercommunalite']],
        ['Office de Tourisme de {lieu}', ['tourisme', 'etablissement-public']],
        ['Médiathèque de {lieu}', ['culture', 'etablissement-public']],
        ['Conseil départemental, antenne de {lieu}', ['departement']],
        ['Sous-préfecture de {lieu}', ['etat']],
    ],
];

$roles = [
    'media' => ['journaliste', 'journaliste', 'journaliste', 'redacteur-en-chef', 'photographe', 'chef-d-edition', 'pigiste', 'directeur-de-publication'],
    'asso' => ['president', 'tresorier', 'secretaire', 'benevole', 'benevole', 'coordinateur', 'charge-de-communication'],
    'public' => ['service-communication', 'elu', 'directeur-general-des-services', 'charge-de-mission', 'service-presse', 'vie-associative', 'accueil'],
];

$firstNames = [
    'Claire', 'Thomas', 'Sophie', 'Karim', 'Julie', 'Antoine', 'Léa', 'Mamadou', 'Hélène', 'Nicolas',
    'Inès', 'Martine', 'Paul', 'Yann', 'Camille', 'Hugo', 'Fatima', 'Romain', 'Anne', 'Lucas',
    'Emma', 'Bernard', 'Isabelle', 'Olivier', 'Patrick', 'Nathalie', 'François', 'Sandrine', 'Didier', 'Laura',
    'Vincent', 'Christine', 'Gwenaëlle', 'Jean-Baptiste', 'Chloé', 'Mehdi', 'Aurélie', 'Loïc', 'Zoé', 'Marie-Hélène',
];
$lastNames = [
    'Morvan', 'Le Bihan', 'Garnier', 'Benali', 'Fontaine', 'Moreau', 'Dubois', 'Diallo', 'Rousseau', 'Perrin',
    'Charpentier', 'Lefèvre', 'Girard', 'Kerjean', 'Bertrand', 'Lambert', 'Haddad', 'Faure', 'Marchand', 'Robin',
    'Gauthier', 'Mercier', 'Lemoine', 'Caron', 'Renaud', 'Blanc', 'Michel', 'Roux', 'Fournier', 'Henry',
    'Muller', 'André', 'Nguyen', 'Da Silva', 'Le Goff', 'Bouvier-Delacroix', 'Ferreira', 'Guérin', 'Boyer', 'Texier',
];

function seed_slug(string $value): string
{
    $value = strtr(mb_strtolower($value), [
        'à' => 'a', 'â' => 'a', 'ä' => 'a', 'ç' => 'c', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ö' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'œ' => 'oe',
    ]);
    return trim((string) preg_replace('/[^a-z0-9]+/', '-', $value), '-');
}

$reset = in_array('--reset', $argv, true);
$purge = in_array('--purge', $argv, true);

$dataDir = dirname(__DIR__) . '/data';
$contacts = new JsonStore($dataDir . '/contacts.json');
$lists = new JsonStore($dataDir . '/lists.json');
$accounts = new JsonStore($dataDir . '/accounts.json');
$testListNames = array_column($listDefinitions, 'name');

if ($reset || $purge) {
    $removedListIds = [];
    $lists->mutate(function (array &$rows) use ($testListNames, &$removedListIds): void {
        foreach ($rows as $index => $row) {
            if (in_array($row['name'], $testListNames, true)) {
                $removedListIds[] = $row['id'];
                unset($rows[$index]);
            }
        }
    });
    $removedAccountIds = [];
    $accounts->mutate(function (array &$rows) use (&$removedAccountIds): void {
        foreach ($rows as $index => $row) {
            if (($row['description'] ?? '') === SEED_ACCOUNT_DESCRIPTION) {
                $removedAccountIds[] = $row['id'];
                unset($rows[$index]);
            }
        }
    });
    $removedContacts = 0;
    $contacts->mutate(function (array &$rows) use ($removedListIds, $removedAccountIds, &$removedContacts): void {
        foreach ($rows as $index => &$row) {
            if (in_array(SEED_TAG, $row['tags'] ?? [], true)) {
                unset($rows[$index]);
                $removedContacts++;
                continue;
            }
            // contact réel rangé dans une liste de test : on le garde, on le retire de la liste
            $row['list_ids'] = array_values(array_diff($row['list_ids'] ?? [], $removedListIds));
            if (in_array($row['account_id'] ?? null, $removedAccountIds, true)) {
                $row['account_id'] = null;
            }
        }
        unset($row);
    });
    echo "Supprimé : {$removedContacts} contact(s), " . count($removedAccountIds) . ' compte(s), ' . count($removedListIds) . " liste(s) de test.\n";
    if ($purge) {
        exit(0);
    }
}

// Listes : réutilisées si elles existent déjà (même nom), sinon créées
$listIds = [];
$createdLists = 0;
$lists->mutate(function (array &$rows) use ($listDefinitions, &$listIds, &$createdLists): void {
    $byName = array_column($rows, 'id', 'name');
    foreach ($listDefinitions as $key => $definition) {
        if (!isset($byName[$definition['name']])) {
            $row = ['id' => new_id('l'), 'name' => $definition['name'], 'description' => $definition['description'],
                'created_at' => now(), 'updated_at' => now(), 'created_by' => null, 'updated_by' => null];
            $rows[] = $row;
            $byName[$row['name']] = $row['id'];
            $createdLists++;
        }
        $listIds[$key] = $byName[$definition['name']];
    }
});

// Génération déterministe des contacts
mt_srand(20261128);
$pick = fn(array $items) => $items[mt_rand(0, count($items) - 1)];
$generated = [];
$usedEmails = [];
$sequence = 0;
$accountDefinitions = [];

foreach ($listDefinitions as $key => $definition) {
    // Environ 2 contacts par organisation
    $organisationCount = (int) ceil($definition['count'] / 2);
    $organisations = [];
    for ($i = 0; $i < $organisationCount; $i++) {
        [$template, $orgTags] = $templates[$key][$i % count($templates[$key])];
        $place = $places[intdiv($i, count($templates[$key])) % count($places)];
        $name = str_replace('{lieu}', $place, $template);
        $organisations[] = ['name' => $name, 'domain' => seed_slug($name) . '.test', 'tags' => $orgTags, 'city' => $place];
        $accountDefinitions[$name] = ['name' => $name, 'city' => $place, 'website' => 'https://www.' . seed_slug($name) . '.test'];
    }

    for ($i = 0; $i < $definition['count']; $i++) {
        $sequence++;
        $organisation = $organisations[$i % $organisationCount];
        $firstName = $pick($firstNames);
        $lastName = $pick($lastNames);
        $role = $pick($roles[$key]);

        // Quelques adresses génériques sans nom, pour tester l'affichage des champs vides
        if (mt_rand(1, 100) <= 6) {
            $local = $pick(['contact', 'accueil', 'info', 'redaction', 'communication']);
            $firstName = '';
            $lastName = '';
        } else {
            $local = seed_slug($firstName) . '.' . seed_slug($lastName);
        }
        $email = $local . '@' . $organisation['domain'];
        for ($n = 2; isset($usedEmails[$email]); $n++) {
            $email = $local . $n . '@' . $organisation['domain'];
        }
        $usedEmails[$email] = true;

        $contactLists = [$listIds[$key]];
        if (isset($alsoInAsso[$key]) && $i % $alsoInAsso[$key] === 0) {
            $contactLists[] = $listIds['asso'];
        }
        $tags = array_merge([SEED_TAG, $role], $organisation['tags']);
        if (mt_rand(1, 100) <= 15) {
            $tags[] = 'vip';
        }
        if (mt_rand(1, 100) <= 10) {
            $tags[] = 'a-relancer';
        }

        $date = (new DateTimeImmutable('2026-11-28T10:00:00+01:00'))
            ->modify('-' . mt_rand(0, 365) . ' days')
            ->modify('-' . mt_rand(0, 600) . ' minutes')
            ->format(DATE_ATOM);
        $generated[] = [
            'id' => new_id('c'),
            'email' => $email,
            'first_name' => $firstName,
            'last_name' => $lastName,
            // un contact sur quatre sans téléphone
            'phone' => mt_rand(1, 4) === 1 ? '' : sprintf('01 99 00 %02d %02d', intdiv($sequence, 100) % 100, $sequence % 100),
            'account_id' => $organisation['name'], // remplacé par l'identifiant du compte plus bas
            'tags' => array_values(array_unique($tags)),
            'list_ids' => $contactLists,
            'created_at' => $date,
            'updated_at' => $date,
        ];
    }
}

// Deux contacts hors listes, pour tester le filtre « Toutes les listes »
foreach ([['Marc', 'Petit', 'marc.petit@exemple-perso.test'], ['', '', 'anonyme@exemple-perso.test']] as [$firstName, $lastName, $email]) {
    $generated[] = [
        'id' => new_id('c'), 'email' => $email, 'first_name' => $firstName, 'last_name' => $lastName,
        'phone' => '', 'account_id' => null, 'tags' => [SEED_TAG, 'sans-liste'], 'list_ids' => [],
        'created_at' => '2026-11-20T09:00:00+01:00', 'updated_at' => '2026-11-20T09:00:00+01:00',
    ];
}

// Comptes : réutilisés s'ils existent déjà (même nom), sinon créés
$createdAccounts = 0;
$accountIds = [];
$accounts->mutate(function (array &$rows) use ($accountDefinitions, &$accountIds, &$createdAccounts): void {
    $byName = [];
    foreach ($rows as $row) {
        $byName[mb_strtolower($row['name'])] = $row['id'];
    }
    foreach ($accountDefinitions as $name => $definition) {
        $key = mb_strtolower($name);
        if (!isset($byName[$key])) {
            $id = new_id('a');
            $rows[] = ['id' => $id, 'name' => $definition['name'], 'website' => $definition['website'], 'phone' => '',
                'city' => $definition['city'], 'description' => SEED_ACCOUNT_DESCRIPTION,
                'created_at' => now(), 'updated_at' => now(), 'created_by' => null, 'updated_by' => null];
            $byName[$key] = $id;
            $createdAccounts++;
        }
        $accountIds[$name] = $byName[$key];
    }
});
foreach ($generated as &$contact) {
    $contact['account_id'] = $contact['account_id'] !== null ? $accountIds[$contact['account_id']] : null;
    $contact['created_by'] = null;
    $contact['updated_by'] = null;
}
unset($contact);

$added = 0;
$skipped = 0;
$contacts->mutate(function (array &$rows) use ($generated, &$added, &$skipped): void {
    $known = [];
    foreach ($rows as $row) {
        $known[normalize_email((string) ($row['email'] ?? ''))] = true;
    }
    foreach ($generated as $contact) {
        if (isset($known[$contact['email']])) {
            $skipped++;
            continue;
        }
        $rows[] = $contact;
        $known[$contact['email']] = true;
        $added++;
    }
});

echo "Comptes : {$createdAccounts} créé(s). Listes : {$createdLists} créée(s). Contacts : {$added} ajouté(s), {$skipped} déjà présent(s).\n";
foreach ($listDefinitions as $key => $definition) {
    $count = count(array_filter($contacts->all(), fn($row) => in_array($listIds[$key], $row['list_ids'] ?? [], true)));
    echo "  - {$definition['name']} : {$count} contact(s)\n";
}
