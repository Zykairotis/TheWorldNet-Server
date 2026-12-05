<?php

/** Compact actor-scoped quest state; dialogue and recalled memories are injected elsewhere. */
function chimWorldAwarenessBlock($db, string $actor, string $location, string $memory = ''): string
{
    $actor = trim($actor);
    if ($actor === '' || strcasecmp($actor, 'The Narrator') === 0) return '';
    $clean = static function ($value, int $limit): string {
        $value = trim(preg_replace('/\s+/u', ' ', strip_tags((string)$value)) ?? '');
        return function_exists('mb_strimwidth') ? mb_strimwidth($value, 0, $limit, '…', 'UTF-8') : substr($value, 0, $limit);
    };
    try {
        $npc = $db->escape($actor);
        $rows = $db->fetchAll("SELECT i.quest_editor_id, d.title, i.run_state, i.current_stage, i.state_json::text AS state_json FROM skyrim_quest_instances i JOIN skyrim_quest_definitions d ON d.quest_key=i.quest_key WHERE EXISTS (SELECT 1 FROM jsonb_object_keys((CASE WHEN jsonb_typeof(d.skeleton::jsonb->'npc_facts')='object' THEN d.skeleton::jsonb->'npc_facts' ELSE '{}'::jsonb END)) n WHERE lower(n)=lower('$npc')) AND lower(i.run_state) IN ('active','running','completed','complete','finished') ORDER BY CASE WHEN lower(i.run_state) IN ('completed','complete','finished') THEN 0 ELSE 1 END, i.updated_at DESC, i.quest_key LIMIT 4");
        $quests = [];
        foreach ($rows as $row) {
            $state = strtolower((string)$row['run_state']);
            $stage = $row['current_stage'];
            $json = json_decode($row['state_json'] ?? '', true) ?: [];
            $line = $clean($row['title'] ?: $row['quest_editor_id'], 80) . ': ' . $clean($state, 20) . ($stage !== null ? ', stage ' . (int)$stage : '');
            foreach (['objective', 'current_objective', 'summary'] as $key) {
                if (isset($json[$key]) && is_string($json[$key]) && trim($json[$key]) !== '') { $line .= ' — ' . $clean($json[$key], 100); break; }
            }
            $quests[] = $line;
        }
        return $quests ? "\n<recent_world_state>\nQuests (current progress overrides older biography and memories):\n- " . implode("\n- ", $quests) . "\n</recent_world_state>\n" : '';
    } catch (Throwable $e) {
        if (class_exists('Logger')) Logger::warn('World awareness quest lookup failed: ' . $e->getMessage());
        else error_log('World awareness quest lookup failed: ' . $e->getMessage());
        return '';
    }
}
