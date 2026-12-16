<?php
declare(strict_types=1);
namespace ONCF\WordPress\Protocol;

// Keep the isolated protocol snapshot usable on PHP 8.2 and 8.3 as well.
function array_any(array $values, callable $predicate): bool {
    foreach ($values as $key => $value) { if ($predicate($value, $key)) { return true; } }
    return false;
}
