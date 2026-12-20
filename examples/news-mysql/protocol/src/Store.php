<?php
declare(strict_types=1);

namespace Oncf;

/** Serializes protocol transitions using SQLite or an InnoDB row lock. */
final class Store
{
    private \PDO $db;
    private bool $mysql = false;

    public function __construct(string $filename, ?\PDO $connection = null)
    {
        if ($connection !== null) {
            if ($connection->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                throw new \InvalidArgumentException('The supplied connection must use PDO MySQL.');
            }
            $this->db = $connection;
            $this->mysql = true;
            $this->db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $this->db->exec('CREATE TABLE IF NOT EXISTS oncf_state (id INTEGER PRIMARY KEY, document LONGTEXT NOT NULL) ENGINE=InnoDB');
            $this->db->exec("INSERT IGNORE INTO oncf_state VALUES(1, '{}')");
            return;
        }
        if ($filename !== ':memory:' && !is_dir(dirname($filename)) && !mkdir(dirname($filename), 0700, true) && !is_dir(dirname($filename))) {
            throw new \RuntimeException('Cannot create the database directory.');
        }
        $this->db = new \PDO('sqlite:' . $filename, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('PRAGMA busy_timeout=10000; PRAGMA journal_mode=WAL; PRAGMA synchronous=FULL; PRAGMA secure_delete=ON');
        $this->db->exec("CREATE TABLE IF NOT EXISTS state (id INTEGER PRIMARY KEY, document TEXT NOT NULL); INSERT OR IGNORE INTO state VALUES(1, '{}')");
    }

    public function transaction(callable $action): mixed
    {
        $this->mysql ? $this->db->beginTransaction() : $this->db->exec('BEGIN IMMEDIATE');
        try {
            $raw = $this->db->query($this->mysql ? 'SELECT document FROM oncf_state WHERE id=1 FOR UPDATE' : 'SELECT document FROM state WHERE id=1')->fetchColumn();
            try {
                $state = json_decode($raw, false, 128, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                if ($e->getCode() !== JSON_ERROR_INVALID_PROPERTY_NAME) {
                    throw $e;
                }
                $state = Json::parse($raw, 128);
            }
            $result = $action($state);
            $statement = $this->db->prepare($this->mysql ? 'UPDATE oncf_state SET document=? WHERE id=1' : 'UPDATE state SET document=? WHERE id=1');
            $statement->execute([Json::encode($state)]);
            $this->mysql ? $this->db->commit() : $this->db->exec('COMMIT');
            return $result;
        } catch (\Throwable $e) {
            $this->mysql ? $this->db->rollBack() : $this->db->exec('ROLLBACK');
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
