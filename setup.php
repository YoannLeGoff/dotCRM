<?php

declare(strict_types=1);

require_once __DIR__ . '/src/bootstrap.php';
require_once __DIR__ . '/src/Auth.php';

Auth::start();

if (is_configured()) {
    redirect('index.php');
}

$errors = [];
$email = trim((string) ($_POST['email'] ?? ''));
$name = trim((string) ($_POST['name'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $password = (string) ($_POST['password'] ?? '');
    if (!Auth::verify_csrf()) {
        $errors[] = 'Session invalide. Rechargez la page.';
    } elseif (!hash_equals($password, (string) ($_POST['confirmation'] ?? ''))) {
        $errors[] = 'Les mots de passe ne correspondent pas.';
    } else {
        try {
            Users::create($email, $name, 'admin', $password);
            $config = "<?php\n\n// Généré par setup.php. Ne pas versionner.\nreturn " . var_export([
                'created_at' => now(),
                'api_quota_per_hour' => 500,
                'api_quota_per_day' => 5000,
            ], true) . ";\n";
            if (file_put_contents(__DIR__ . '/config.php', $config, LOCK_EX) === false) {
                $errors[] = 'Impossible de créer config.php. Vérifiez les droits du dossier.';
            } else {
                flash('success', 'CRM initialisé. Connectez-vous avec votre email.');
                redirect('index.php?page=login');
            }
        } catch (CrmError $e) {
            $errors[] = $e->getMessage();
        }
    }
}
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Configuration - dotCRM</title>
    <link rel="stylesheet" href="<?= asset_url('assets/app.css') ?>">
</head>
<body class="auth-page">
<main class="auth-card">
    <div class="brand"><?= logo_svg() ?></div>
    <h1>Configurer dotCRM</h1>
    <p>Cette page crée le premier compte administrateur. Il pourra ensuite créer les comptes des autres utilisateurs.</p>
    <?php foreach ($errors as $error): ?>
        <div class="alert alert-error"><?= h($error) ?></div>
    <?php endforeach ?>
    <form method="post">
        <input type="hidden" name="csrf" value="<?= h(Auth::csrf()) ?>">
        <label>Email<input type="email" name="email" value="<?= h($email) ?>" required autofocus autocomplete="username"></label>
        <label>Nom<input name="name" value="<?= h($name) ?>"></label>
        <label>Mot de passe (<?= Users::MIN_PASSWORD_LENGTH ?> caractères min.)
            <input type="password" name="password" minlength="<?= Users::MIN_PASSWORD_LENGTH ?>" required autocomplete="new-password">
        </label>
        <label>Confirmation
            <input type="password" name="confirmation" minlength="<?= Users::MIN_PASSWORD_LENGTH ?>" required autocomplete="new-password">
        </label>
        <button class="button" type="submit">Créer le CRM</button>
    </form>
</main>
</body>
</html>
