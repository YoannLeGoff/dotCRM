<?php

declare(strict_types=1);

/**
 * Mini base NoSQL : un fichier JSON contenant un tableau d'objets ayant un champ "id".
 *
 * Concurrence : on verrouille un fichier séparé (<fichier>.lock) et non le JSON lui-même,
 * car le JSON est remplacé par rename() à chaque écriture (écriture atomique). Verrouiller
 * le JSON ferait attendre les autres requêtes sur l'ancien fichier, qu'elles reliraient
 * ensuite périmé (perte de modifications).
 */
final class JsonStore
{
    private string $file;
    private string $lockFile;

    /** @param bool $preserveKeys garder les clés (fichier objet {clé: valeur}) au lieu de renuméroter une liste */
    public function __construct(string $file, private bool $preserveKeys = false)
    {
        $this->file = $file;
        $this->lockFile = $file . '.lock';
        $directory = dirname($file);
        if (!is_dir($directory)) {
            mkdir($directory, 0700, true);
        }
    }

    public function all(): array
    {
        return $this->withLock(LOCK_SH, fn(): array => $this->read());
    }

    public function find(string $id): ?array
    {
        foreach ($this->all() as $row) {
            if (($row['id'] ?? null) === $id) {
                return $row;
            }
        }
        return null;
    }

    public function find_by_email(string $email): ?array
    {
        $email = normalize_email($email);
        foreach ($this->all() as $row) {
            if (normalize_email((string) ($row['email'] ?? '')) === $email) {
                return $row;
            }
        }
        return null;
    }

    public function insert(array $row): array
    {
        $this->mutate(function (array &$rows) use ($row): void {
            $rows[] = $row;
        });
        return $row;
    }

    public function update(string $id, array $row): bool
    {
        $found = false;
        $this->mutate(function (array &$rows) use ($id, $row, &$found): void {
            foreach ($rows as $index => $current) {
                if (($current['id'] ?? null) === $id) {
                    $rows[$index] = $row;
                    $found = true;
                    return;
                }
            }
        });
        return $found;
    }

    public function delete(string $id): bool
    {
        $found = false;
        $this->mutate(function (array &$rows) use ($id, &$found): void {
            foreach ($rows as $index => $row) {
                if (($row['id'] ?? null) === $id) {
                    array_splice($rows, $index, 1);
                    $found = true;
                    return;
                }
            }
        });
        return $found;
    }

    /**
     * Lit, modifie puis réécrit toutes les lignes sous verrou exclusif.
     * À utiliser pour les traitements en masse (une seule écriture au lieu d'une par ligne).
     */
    public function mutate(callable $callback): void
    {
        $this->withLock(LOCK_EX, function () use ($callback): void {
            $rows = $this->read();
            $callback($rows);
            $this->write($this->preserveKeys ? $rows : array_values($rows));
        });
    }

    private function withLock(int $mode, callable $callback): mixed
    {
        $handle = fopen($this->lockFile, 'c');
        if ($handle === false) {
            throw new RuntimeException('Impossible d\'ouvrir le verrou de la base JSON.');
        }
        try {
            if (!flock($handle, $mode)) {
                throw new RuntimeException('Impossible de verrouiller la base JSON.');
            }
            return $callback();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private function read(): array
    {
        if (!file_exists($this->file)) {
            return [];
        }
        $json = file_get_contents($this->file);
        if ($json === false) {
            throw new RuntimeException('Impossible de lire la base JSON.');
        }
        $data = json_decode($json ?: '[]', true);
        if (!is_array($data)) {
            throw new RuntimeException('Le fichier JSON est invalide : ' . basename($this->file));
        }
        return $data;
    }

    private function write(array $rows): void
    {
        $json = json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new RuntimeException('Impossible d\'encoder les données en JSON.');
        }
        $temporary = tempnam(dirname($this->file), '.json-');
        if ($temporary === false) {
            throw new RuntimeException('Impossible de créer un fichier temporaire.');
        }
        if (file_put_contents($temporary, $json . PHP_EOL) === false) {
            @unlink($temporary);
            throw new RuntimeException('Impossible d\'écrire la base JSON.');
        }
        if (!rename($temporary, $this->file)) {
            @unlink($temporary);
            throw new RuntimeException('Impossible de remplacer la base JSON.');
        }
    }
}
