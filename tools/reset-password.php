<?php

declare(strict_types=1);

/**
 * Redéfinit le mot de passe d'un utilisateur, en ligne de commande (accès au serveur requis).
 *
 *   php tools/reset-password.php            liste les comptes puis demande lequel
 *   php tools/reset-password.php admin      compte « admin » (ou une adresse email)
 *
 * Le mot de passe est saisi sans être affiché. Le compte est aussi réactivé s'il était désactivé.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/src/bootstrap.php';

function ask(string $question, bool $hidden = false): string
{
    echo $question;
    if ($hidden) {
        shell_exec('stty -echo');
    }
    $answer = trim((string) fgets(STDIN));
    if ($hidden) {
        shell_exec('stty echo');
        echo "\n";
    }
    return $answer;
}

Users::migrateLegacyAdmin();
$login = $argv[1] ?? '';
if ($login === '') {
    echo "Comptes :\n";
    foreach (Users::all() as $user) {
        echo '  - ' . $user['email'] . ' (' . Users::ROLES[$user['role']] . ($user['active'] ? '' : ', désactivé') . ")\n";
    }
    $login = ask('Identifiant du compte : ');
}

$user = Users::findByLogin($login);
if ($user === null) {
    fwrite(STDERR, "Aucun compte avec l'identifiant « {$login} ».\n");
    exit(1);
}

$password = ask('Nouveau mot de passe (' . Users::MIN_PASSWORD_LENGTH . ' caractères min.) : ', true);
if ($password !== ask('Confirmation : ', true)) {
    fwrite(STDERR, "Les deux mots de passe ne correspondent pas. Rien n'a été modifié.\n");
    exit(1);
}

try {
    Users::update($user['id'], ['password' => $password, 'active' => true]);
} catch (CrmError $e) {
    fwrite(STDERR, $e->getMessage() . " Rien n'a été modifié.\n");
    exit(1);
}
echo "Mot de passe modifié pour « {$user['email']} ». Vous pouvez vous connecter.\n";
