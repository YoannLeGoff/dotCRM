<?php

declare(strict_types=1);

final class Auth
{
    private const LOCAL_SESSION_LIFETIME = 60 * 60 * 24 * 365; // 1 an

    /** Vrai quand le navigateur tourne sur la même machine que le serveur (développement local). */
    public static function is_local(): bool
    {
        return in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
    }

    public static function start(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            // En local, session quasi permanente ; ailleurs, comportement PHP par défaut.
            $lifetime = self::is_local() ? self::LOCAL_SESSION_LIFETIME : 0;
            $cookie = [
                'lifetime' => $lifetime,
                'path' => '/',
                'httponly' => true,
                'samesite' => 'Lax',
                'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            ];
            if ($lifetime > 0) {
                // Fichiers de session dans data/sessions (protégé), pour que le ménage
                // automatique de PHP (24 min par défaut) ne les supprime pas.
                $directory = dirname(__DIR__) . '/data/sessions';
                if (!is_dir($directory)) {
                    mkdir($directory, 0700, true);
                }
                session_save_path($directory);
                ini_set('session.gc_maxlifetime', (string) $lifetime);
            }
            session_set_cookie_params($cookie);
            session_start();
            if ($lifetime > 0 && isset($_COOKIE[session_name()])) {
                // Repousse l'expiration du cookie à chaque visite (expiration glissante).
                unset($cookie['lifetime']);
                setcookie(session_name(), session_id(), ['expires' => time() + $lifetime] + $cookie);
            }
        }
        if (empty($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
        }
    }

    public static function csrf(): string
    {
        return (string) $_SESSION['csrf'];
    }

    public static function verify_csrf(): bool
    {
        return isset($_POST['csrf']) && hash_equals(self::csrf(), (string) $_POST['csrf']);
    }

    public static function logged_in(): bool
    {
        return self::user() !== null;
    }

    /** Utilisateur connecté (relu à chaque requête : un compte désactivé est déconnecté aussitôt). */
    public static function user(): ?array
    {
        static $user = false;
        if ($user === false) {
            if (isset($_SESSION['impersonator_id'])) {
                self::impersonator(); // coupe l'impersonation si l'administrateur n'est plus valide
            }
            $id = $_SESSION['user_id'] ?? null;
            $found = is_string($id) ? Users::find($id) : null;
            $user = $found && $found['active'] ? $found : null;
        }
        return $user;
    }

    /**
     * Administrateur qui agit « en tant que » l'utilisateur connecté, ou null.
     * Relu à chaque requête : s'il n'est plus administrateur actif, l'impersonation s'arrête.
     */
    public static function impersonator(): ?array
    {
        static $admin = false;
        if ($admin === false) {
            $id = $_SESSION['impersonator_id'] ?? null;
            $found = is_string($id) ? Users::find($id) : null;
            $admin = $found && $found['active'] && $found['role'] === 'admin' ? $found : null;
            if ($id !== null && $admin === null) {
                unset($_SESSION['impersonator_id']); // l'admin a été désactivé entre-temps
                $_SESSION['user_id'] = null;
            }
        }
        return $admin;
    }

    public static function is_impersonating(): bool
    {
        return self::impersonator() !== null;
    }

    /** Un administrateur prend la place d'un utilisateur (jamais d'un autre administrateur). */
    public static function start_impersonation(array $target): void
    {
        $admin = self::user();
        if (!$admin || $admin['role'] !== 'admin' || self::is_impersonating()) {
            throw new CrmError('forbidden', 'Seul un administrateur peut agir en tant qu\'un autre utilisateur.', 403);
        }
        if ($target['role'] === 'admin' || !$target['active'] || $target['id'] === $admin['id']) {
            throw new CrmError('forbidden', 'Impossible d\'agir en tant que ce compte (administrateur, désactivé ou vous-même).', 403);
        }
        session_regenerate_id(true);
        $_SESSION['impersonator_id'] = $admin['id'];
        $_SESSION['user_id'] = $target['id'];
        Audit::setContext($target['id'], 'web', $admin['id']);
        Audit::record('impersonate_start', 'session', $target['id'], $target['email'], [], Users::label($admin) . ' agit en tant que ' . Users::label($target));
    }

    /** Fin de l'impersonation : retour au compte de l'administrateur. */
    public static function stop_impersonation(): void
    {
        $admin = self::impersonator();
        $target = self::user();
        if (!$admin) {
            return;
        }
        Audit::record('impersonate_stop', 'session', $target['id'] ?? null, $target['email'] ?? '', [], Users::label($admin) . ' revient à son compte');
        session_regenerate_id(true);
        $_SESSION['user_id'] = $admin['id'];
        unset($_SESSION['impersonator_id']);
    }

    public static function id(): ?string
    {
        return self::user()['id'] ?? null;
    }

    public static function is_admin(): bool
    {
        return (self::user()['role'] ?? null) === 'admin';
    }

    public static function login(array $user): void
    {
        session_regenerate_id(true);
        $_SESSION['user_id'] = $user['id'];
        unset($_SESSION['auth'], $_SESSION['impersonator_id']); // ancien format de session (compte unique)
        Users::update($user['id'], ['last_login_at' => now()]);
        Audit::setContext($user['id'], 'web');
        Audit::record('login', 'session', $user['id'], $user['email']);
    }

    public static function require_login(): void
    {
        if (!self::logged_in()) {
            redirect('?page=login');
        }
    }

    public static function require_admin(): void
    {
        self::require_login();
        if (!self::is_admin()) {
            http_response_code(403);
            flash('error', 'Cette page est réservée aux administrateurs.');
            redirect('?page=contacts');
        }
    }

    public static function logout(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        session_destroy();
    }
}
