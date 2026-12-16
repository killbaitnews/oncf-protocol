<?php
declare(strict_types=1);
namespace ONCF\WordPress\Protocol;

/** Versioned single-row commits work with MySQL and WordPress's SQLite adapter. */
final class Store
{
    private string $table;
    private bool $inside = false;
    public function __construct(string $filename) {
        global $wpdb;
        $this->table = $wpdb->prefix . 'oncf_state';
    }
    public function transaction(callable $action): mixed {
        global $wpdb;
        if ($this->inside) { throw new \RuntimeException('Nested ONCF transactions are not supported.'); }
        $this->inside = true;
        try {
            for ($attempt = 0; $attempt < 20; $attempt++) {
                $row = $wpdb->get_row("SELECT revision, document FROM {$this->table} WHERE id=1");
                if (!$row) { throw new \RuntimeException('ONCF state is unavailable. Reactivate the plugin to install its tables.'); }
                $state = Json::parse($row->document, 128);
                $result = $action($state);
                $changed = $wpdb->query($wpdb->prepare("UPDATE {$this->table} SET document=%s, revision=revision+1 WHERE id=1 AND revision=%d", Json::encode($state), (int) $row->revision));
                if ($changed === false) { throw new \RuntimeException('Cannot commit ONCF state.'); }
                if ($changed === 1) { return $result; }
                usleep(random_int(1000, 10000));
            }
            throw new \RuntimeException('ONCF state is busy. Please retry.');
        } finally { $this->inside = false; }
    }
    public static function section(object $state, string $name): \stdClass { return $state->{$name} ??= new \stdClass(); }
    public static function entry(object $state, string $section, string $key): \stdClass {
        $map = self::section($state, $section);
        return $map->{$key} ??= new \stdClass();
    }
}
