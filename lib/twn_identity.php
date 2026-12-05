<?php
/** Explicit aliases only: never infer identity from a partial name. */
function twnIdentityAliases(string $name): array
{
    $name = trim($name);
    if ($name === '' || !isset($GLOBALS['db'])) return [$name];
    static $cache = [];
    $key = mb_strtolower($name);
    if (isset($cache[$key])) return $cache[$key];
    try {
        $escaped = $GLOBALS['db']->escape($key);
        $rows = $GLOBALS['db']->fetchAll("SELECT alias, canonical_name FROM twn_actor_alias WHERE lower(canonical_name) = COALESCE((SELECT lower(canonical_name) FROM twn_actor_alias WHERE alias='$escaped' LIMIT 1), '$escaped')");
        $names = [$name];
        foreach ($rows as $row) { $names[] = $row['alias']; $names[] = $row['canonical_name']; }
        return $cache[$key] = array_values(array_unique(array_filter($names)));
    } catch (Throwable $e) {
        return [$name];
    }
}

function twnIdentityCanonical(string $name): string
{
    $name = trim($name);
    if ($name === '' || !isset($GLOBALS['db'])) return $name;
    try {
        $key = $GLOBALS['db']->escape(mb_strtolower($name));
        $row = $GLOBALS['db']->fetchOne("SELECT canonical_name FROM twn_actor_alias WHERE alias='$key'");
        return trim((string)($row['canonical_name'] ?? '')) ?: $name;
    } catch (Throwable $e) {
        return $name;
    }
}
