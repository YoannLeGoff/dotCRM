<?php

declare(strict_types=1);

/**
 * Comptes utilisateurs (data/users.json). Rôles : "admin" (gère les comptes) ou "user".
 * La base contacts/listes est commune à tous les utilisateurs.
 */
final class Users
{
    public const ROLES = ['admin' => 'Administrateur', 'user' => 'Utilisateur'];
    public const MIN_PASSWORD_LENGTH = 10;
    /** Rendu de l'interface choisi par l'utilisateur (auto = suit le réglage du système). */
    public const THEMES = ['auto' => 'Automatique', 'light' => 'Clair', 'dark' => 'Sombre'];

    public static function all(): array
    {
        $users = store('users')->all();
        usort($users, fn($a, $b) => strcasecmp($a['name'] ?: $a['email'], $b['name'] ?: $b['email']));
        return $users;
    }

    public static function find(string $id): ?array
    {
        return store('users')->find($id);
    }

    public static function findByLogin(string $login): ?array
    {
        return store('users')->find_by_email($login);
    }

    public static function count(): int
    {
        return count(store('users')->all());
    }

    public static function create(string $email, string $name, string $role, string $password): array
    {
        $email = self::cleanLogin($email);
        self::assertRole($role);
        self::assertPassword($password);
        $user = [
            'id' => new_id('u'),
            'email' => $email,
            'name' => mb_substr(trim($name), 0, 120),
            'role' => $role,
            'active' => true,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'quota_per_hour' => null, // null = valeur par défaut de config.php
            'quota_per_day' => null,
            'created_at' => now(),
            'updated_at' => now(),
            'last_login_at' => null,
        ];
        store('users')->mutate(function (array &$rows) use ($user): void {
            foreach ($rows as $row) {
                if (normalize_email($row['email']) === $user['email']) {
                    throw new CrmError('email_already_exists', 'Un compte utilise déjà cet email.', 409);
                }
            }
            $rows[] = $user;
        });
        Audit::record('create', 'user', $user['id'], $user['email'], Audit::diff([], $user));
        return $user;
    }

    /** Modifie un compte. Clés acceptées : email, name, role, active, password, theme, quota_per_hour, quota_per_day, last_login_at. */
    public static function update(string $id, array $changes): array
    {
        $updated = $before = null;
        store('users')->mutate(function (array &$rows) use ($id, $changes, &$updated, &$before): void {
            $index = null;
            foreach ($rows as $i => $row) {
                if ($row['id'] === $id) {
                    $index = $i;
                }
            }
            if ($index === null) {
                throw new CrmError('user_not_found', 'Utilisateur introuvable.', 404);
            }
            $user = $before = $rows[$index];
            if (array_key_exists('email', $changes)) {
                $email = self::cleanLogin((string) $changes['email']);
                foreach ($rows as $row) {
                    if ($row['id'] !== $id && normalize_email($row['email']) === $email) {
                        throw new CrmError('email_already_exists', 'Un compte utilise déjà cet email.', 409);
                    }
                }
                $user['email'] = $email;
            }
            if (array_key_exists('name', $changes)) {
                $user['name'] = mb_substr(trim((string) $changes['name']), 0, 120);
            }
            if (array_key_exists('role', $changes)) {
                self::assertRole((string) $changes['role']);
                $user['role'] = $changes['role'];
            }
            if (array_key_exists('active', $changes)) {
                $user['active'] = (bool) $changes['active'];
            }
            if (array_key_exists('theme', $changes)) {
                if (!isset(self::THEMES[(string) $changes['theme']])) {
                    throw new CrmError('validation_error', 'Affichage inconnu.', 422);
                }
                $user['theme'] = (string) $changes['theme'];
            }
            if (array_key_exists('password', $changes)) {
                self::assertPassword((string) $changes['password']);
                $user['password_hash'] = password_hash((string) $changes['password'], PASSWORD_DEFAULT);
            }
            foreach (['quota_per_hour', 'quota_per_day'] as $field) {
                if (array_key_exists($field, $changes)) {
                    $value = $changes[$field];
                    $user[$field] = ($value === null || $value === '') ? null : max(0, (int) $value);
                }
            }
            if (array_key_exists('last_login_at', $changes)) {
                $user['last_login_at'] = $changes['last_login_at'];
            } else {
                $user['updated_at'] = now();
            }
            // Il doit toujours rester au moins un administrateur actif
            $rows[$index] = $user;
            $activeAdmins = array_filter($rows, fn($row) => $row['role'] === 'admin' && $row['active']);
            if (!$activeAdmins) {
                throw new CrmError('last_admin', 'Il doit rester au moins un administrateur actif.', 422);
            }
            $updated = $user;
        });
        Audit::record('update', 'user', $id, $updated['email'], Audit::diff($before, $updated));
        return $updated;
    }

    public static function delete(string $id): void
    {
        $user = self::find($id) ?? throw new CrmError('user_not_found', 'Utilisateur introuvable.', 404);
        store('users')->mutate(function (array &$rows) use ($id): void {
            $rows = array_values(array_filter($rows, fn($row) => $row['id'] !== $id));
            if (!array_filter($rows, fn($row) => $row['role'] === 'admin' && $row['active'])) {
                throw new CrmError('last_admin', 'Il doit rester au moins un administrateur actif.', 422);
            }
        });
        Audit::record('delete', 'user', $id, $user['email'], Audit::diff($user, []));
        ApiAccess::revokeAllKeys($id);
    }

    public static function verifyPassword(?array $user, string $password): bool
    {
        // On vérifie même sans compte, pour ne pas révéler par le temps de réponse qu'un email existe
        $hash = $user['password_hash'] ?? password_hash('compte-inexistant', PASSWORD_DEFAULT);
        return password_verify($password, $hash) && $user !== null && $user['active'];
    }

    /** Effective quotas d'un utilisateur (0 = illimité). */
    public static function quotas(array $user): array
    {
        return [
            'per_hour' => $user['quota_per_hour'] ?? (int) config()['api_quota_per_hour'],
            'per_day' => $user['quota_per_day'] ?? (int) config()['api_quota_per_day'],
        ];
    }

    public static function label(?array $user): string
    {
        return $user ? ($user['name'] !== '' ? $user['name'] : $user['email']) : 'inconnu';
    }

    /**
     * Ancienne installation (un seul mot de passe admin dans config.php) : crée le compte « admin »
     * avec ce mot de passe, pour pouvoir se connecter avec l'identifiant admin.
     */
    public static function migrateLegacyAdmin(): void
    {
        $hash = config()['admin_password_hash'] ?? null;
        if (!$hash || self::count() > 0) {
            return;
        }
        store('users')->mutate(function (array &$rows) use ($hash): void {
            if ($rows) {
                return;
            }
            $rows[] = [
                'id' => new_id('u'), 'email' => 'admin', 'name' => 'Administrateur', 'role' => 'admin', 'active' => true,
                'password_hash' => $hash, 'quota_per_hour' => null, 'quota_per_day' => null,
                'created_at' => now(), 'updated_at' => now(), 'last_login_at' => null,
            ];
        });
    }

    private static function cleanLogin(string $email): string
    {
        $email = normalize_email($email);
        if (!validate_email($email)) {
            throw new CrmError('invalid_email', 'Adresse email invalide.', 422);
        }
        return $email;
    }

    private static function assertRole(string $role): void
    {
        if (!isset(self::ROLES[$role])) {
            throw new CrmError('validation_error', 'Rôle inconnu.', 422);
        }
    }

    private static function assertPassword(string $password): void
    {
        if (mb_strlen($password) < self::MIN_PASSWORD_LENGTH) {
            throw new CrmError('weak_password', 'Le mot de passe doit contenir au moins ' . self::MIN_PASSWORD_LENGTH . ' caractères.', 422);
        }
    }
}
