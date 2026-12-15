<?php
declare(strict_types=1);

namespace Oncf;

/** SQLite BEGIN IMMEDIATE serializes protocol transitions across processes. */
final class Store
{
    private \PDO $db;

    public function __construct(string $filename)
    {
        if ($filename !== ':memory:' && !is_dir(dirname($filename)) && !mkdir(dirname($filename), 0700, true) && !is_dir(dirname($filename))) {
            throw new \RuntimeException('Cannot create the database directory.');
        }
        $this->db = new \PDO('sqlite:' . $filename, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('PRAGMA busy_timeout=10000; PRAGMA journal_mode=WAL; PRAGMA synchronous=FULL; PRAGMA secure_delete=ON');
        $this->db->exec("CREATE TABLE IF NOT EXISTS state (id INTEGER PRIMARY KEY, document TEXT NOT NULL); INSERT OR IGNORE INTO state VALUES(1, '{}')");
    }

    public function transaction(callable $action): mixed
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $raw = $this->db->query('SELECT document FROM state WHERE id=1')->fetchColumn();
            try {
                $state = json_decode($raw, false, 128, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                if ($e->getCode() !== JSON_ERROR_INVALID_PROPERTY_NAME) {
                    throw $e;
                }
                $state = Json::parse($raw, 128);
            }
            $result = $action($state);
            $statement = $this->db->prepare('UPDATE state SET document=? WHERE id=1');
            $statement->execute([Json::encode($state)]);
            $this->db->exec('COMMIT');
            return $result;
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    public static function section(object $state, string $name): \stdClass
    {
        return $state->{$name} ??= new \stdClass();
    }

    public static function entry(object $state, string $section, string $key): \stdClass
    {
        $map = self::section($state, $section);
        return $map->{$key} ??= new \stdClass();
    }
}
