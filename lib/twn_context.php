<?php
/** Small, observation-based context. Missing values are deliberately omitted. */
function twnContextBlock($npcName, $db): string
{
    $npcName = trim((string)$npcName);
    if ($npcName === '' || strcasecmp($npcName, 'The Narrator') === 0) return '';
    $clean = static function ($value, int $limit = 100): string {
        if (!is_scalar($value)) return '';
        $s = trim(preg_replace('/\s+/u', ' ', strip_tags((string)$value)) ?? '');
        return function_exists('mb_substr') ? mb_substr($s, 0, $limit, 'UTF-8') : substr($s, 0, $limit);
    };
    $row = $db->fetchOne('SELECT metadata::text, extended_data::text FROM core_npc_master WHERE lower(npc_name)=lower(' . $db->escapeLiteral($npcName) . ') LIMIT 1');
    $metadata = json_decode($row['metadata'] ?? '', true) ?: [];
    $extended = json_decode($row['extended_data'] ?? '', true) ?: [];
    $playerRows = $db->fetchAll("SELECT id, value FROM core_player WHERE id IN ('player_name','transformation_state','inventory','gender')");
    $player = [];
    foreach ($playerRows as $r) $player[$r['id']] = $r['value'];
    $playerName = $clean($GLOBALS['PLAYER_NAME'] ?? ($player['player_name'] ?? ''), 60);
    $transformation = json_decode($player['transformation_state'] ?? '', true) ?: [];
    $identity = array_filter([$playerName, $clean($transformation['race_name'] ?? '', 40), $clean($player['gender'] ?? '', 30)], static fn($v) => $v !== '');
    $lines = [];
    if ($identity) $lines[] = 'Player: ' . implode(', ', $identity);
    $gear = [];
    foreach (json_decode($player['inventory'] ?? '', true) ?: [] as $item) {
        if (($item['equipped'] ?? false) === true && ($name = $clean($item['name'] ?? '', 55)) !== '') $gear[] = $name;
    }
    if ($gear) $lines[] = 'Player equipped (last observed): ' . implode(', ', array_slice(array_unique($gear), 0, 6));
    $relations = is_array($extended['relationships'] ?? null) ? $extended['relationships'] : [];
    $people = (string)($GLOBALS['CACHE_PEOPLE'] ?? '');
    if ($people === '' && function_exists('DataBeingsInCloseRange')) $people = (string)DataBeingsInCloseRange();
    $nearby = [];
    foreach (preg_split('/[|,\/]+/', $people) ?: [] as $person) {
        $person = $clean($person, 65);
        if ($person === '' || strcasecmp($person, $npcName) === 0 || ($playerName !== '' && strcasecmp($person, $playerName) === 0)) continue;
        $lookup = trim(preg_replace('/\s*\(far away\)$/i', '', $person));
        foreach ($relations as $name => $relation) {
            if (strcasecmp($name, $lookup) === 0 && is_array($relation)) {
                $detail = $clean($relation['relation'] ?? '', 50);
                if ($detail !== '') $person .= ' (' . $detail . ')';
                break;
            }
        }
        $nearby[] = $person;
    }
    if ($nearby) $lines[] = 'Nearby: ' . implode(', ', array_slice(array_unique($nearby), 0, 5));
    foreach ($relations as $name => $relation) {
        if ($playerName === '' || strcasecmp($name, $playerName) !== 0 || !is_array($relation)) continue;
        $parts = [];
        foreach (['relation', 'note'] as $key) if (($v = $clean($relation[$key] ?? '', 100)) !== '') $parts[] = $v;
        if (isset($relation['aff']) && is_numeric($relation['aff'])) $parts[] = 'affinity ' . $relation['aff'];
        if ($parts) $lines[] = 'Relationship to player: ' . implode('; ', $parts);
    }
    $activity = $metadata['activity_status'] ?? [];
    if (is_array($activity)) {
        $parts = [];
        if (($activity['is_sleeping'] ?? false) === true) $parts[] = 'sleeping';
        elseif (($activity['is_sitting'] ?? false) === true) $parts[] = 'sitting';
        if (($v = $clean($activity['current_action'] ?? '', 35)) !== '') $parts[] = $v;
        if (($v = $clean($activity['furniture_name'] ?? '', 55)) !== '') $parts[] = 'furniture: ' . $v;
        if ($parts) $lines[] = 'NPC activity (last observed' . (isset($activity['gamets']) && is_numeric($activity['gamets']) ? ' at game timestamp ' . $activity['gamets'] : '') . '): ' . implode(', ', $parts);
    }
    $location = (string)($GLOBALS['CACHE_LOCATION'] ?? '');
    if (preg_match('/Context location:\s*([^,\)]+)/i', $location, $m)) $lines[] = 'Location: ' . $clean($m[1], 80);
    $request = $GLOBALS['gameRequest'] ?? [];
    $context = is_array($request) ? implode(' ', array_filter($request, 'is_scalar')) : '';
    if (preg_match('/current date\s+(.+?)(?:,\s*current weather:|\)|$)/i', $context, $m)) {
        $date = $clean($m[1], 100);
        $lines[] = 'Date/time: ' . $date;
    }
    if (preg_match('/current weather:\s*([^\)\n]+)/i', $context, $m)) $lines[] = 'Weather: ' . $clean($m[1], 80);
    $party = $GLOBALS['CACHE_PARTY'] ?? null;
    if ($party === null && function_exists('DataGetCurrentPartyConf')) $party = DataGetCurrentPartyConf();
    if ($party === null) {
        $partyRow = $db->fetchOne("SELECT value FROM conf_opts WHERE id='CurrentParty' LIMIT 1");
        $rawParty = trim((string)($partyRow['value'] ?? ''));
        $party = $rawParty === '' ? [] : json_decode('[' . rtrim($rawParty, ',') . ']', true);
    }
    $party = is_string($party) ? json_decode($party, true) : $party;
    if (is_array($party)) {
        $names = [];
        foreach ($party as $key => $member) {
            $name = is_string($key) ? $key : (is_array($member) ? ($member['name'] ?? '') : '');
            $name = $clean($name, 60);
            if ($name !== '' && strcasecmp($name, $playerName) !== 0) $names[] = $name;
        }
        if ($names) $lines[] = 'Party: ' . implode(', ', array_slice(array_unique($names), 0, 5));
    }
    $bounty = $db->fetchOne("SELECT data FROM eventlog WHERE lower(type)='bounty' ORDER BY rowid DESC LIMIT 1");
    if (($v = $clean($bounty['data'] ?? '', 120)) !== '') {
        $lines[] = 'Bounty (last reported): ' . $v;
    } else {
        $bounties = $db->fetchAll("SELECT id, value FROM conf_opts WHERE id ~ ' Bounty$' AND value ~ '^[0-9]+$' ORDER BY id LIMIT 5");
        $values = [];
        foreach ($bounties as $b) $values[] = $clean($b['id'], 50) . ': ' . $clean($b['value'], 15);
        if ($values) $lines[] = 'Bounties (stored): ' . implode(', ', $values);
    }
    $mood = $db->fetchOne('SELECT mood FROM moods_issued WHERE lower(speaker)=lower(' . $db->escapeLiteral($npcName) . ") AND localts > " . (time() - 600) . ' AND localts <= ' . time() . " AND coalesce(mood,'') <> '' ORDER BY localts DESC, rowid DESC LIMIT 1");
    if (($v = $clean($mood['mood'] ?? '', 40)) !== '') $lines[] = 'Current mood: ' . $v;
    $inputs = $db->fetchAll("SELECT data FROM eventlog WHERE type IN ('inputtext','inputtext_s','ginputtext','ginputtext_s') AND position(lower(" . $db->escapeLiteral('(Talking to ' . $npcName . ')') . ") in lower(data)) > 0 ORDER BY rowid DESC LIMIT 30");
    $topics = [];
    foreach ($inputs as $input) {
        $text = preg_replace('/\s*\(talking to ' . preg_quote($npcName, '/') . '\)\s*$/i', '', (string)($input['data'] ?? ''));
        if ($playerName !== '') $text = preg_replace('/^' . preg_quote($playerName, '/') . '\s*:\s*/i', '', $text);
        $text = $clean($text, 60);
        if ($text !== '' && !in_array(strtolower($text), array_map('strtolower', $topics), true)) $topics[] = $text;
        if (count($topics) === 3) break;
    }
    if ($topics) $lines[] = 'Recently discussed (player inputs): ' . implode('; ', $topics);
    if (!$lines) return '';
    $out = "<situation>\n";
    foreach ($lines as $line) {
        if (strlen($out . $line . "\n</situation>") > 900) continue;
        $out .= $line . "\n";
    }
    return $out . '</situation>';
}
