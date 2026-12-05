<?php
/** Ingest plugin quest observations once, independently of authored quest definitions. */
function chimWorldEventsDispatch(array $envelope): array
{
    // The plugin never sends game writes while its session is blocked.
    if (($_SERVER['HTTP_X_CHIM_PLAYTHROUGH'] ?? '') === 'blocked') {
        return ['ok' => false, 'error' => 'playthrough session blocked'];
    }
    $type = $envelope['event_type'] ?? '';
    $payload = $envelope['payload'] ?? $envelope;
    $types = ['quest_stage', 'quest_started', 'quest_completed', 'quest_failed', 'quest_stopped'];
    // Other quest-engine events use this endpoint too; preserve their existing behavior.
    if (!is_string($type)) return ['ok' => false, 'error' => 'invalid event type'];
    if (!in_array($type, $types, true)) {
        return chimQuestEngineHandleEvent($type, is_array($payload) ? $payload : []);
    }
    // The pre-existing stage reporter carries form IDs and aliases, but no witness snapshot.
    if ($type === 'quest_stage' && is_array($payload) && !isset($payload['quest_editor_id'])
        && !array_key_exists('witnesses', $payload) && isset($payload['quest_form_id'], $payload['quest_plugin'])) {
        return chimQuestEngineHandleEvent($type, $payload);
    }
    $clean = static function ($value, int $max): ?string {
        if (!is_string($value) || strlen($value) > $max || !preg_match('//u', $value)) return null;
        $value = strip_tags($value);
        $value = preg_replace('/[\x00-\x1f\x7f|\/]+/u', ' ', $value);
        return trim(preg_replace('/\s+/u', ' ', $value) ?? '');
    };
    if (is_array($payload)) {
        if (!array_key_exists('location_name', $payload)) $payload['location_name'] = '';
        if (!array_key_exists('witnesses', $payload)) $payload['witnesses'] = [];
    }
    if (!is_array($payload) || !isset($payload['quest_editor_id'], $payload['quest_name'], $payload['stage'], $payload['gamets'], $payload['location_name'], $payload['witnesses'])
        || !is_string($payload['quest_editor_id']) || !preg_match('/\A[A-Za-z0-9_]{1,128}\z/D', $payload['quest_editor_id'])
        || !is_int($payload['stage']) || $payload['stage'] < 0 || $payload['stage'] > 65535
        || !is_int($payload['gamets']) || $payload['gamets'] < 1
        || (isset($payload['load_seq']) && (!is_int($payload['load_seq']) || $payload['load_seq'] < 0))
        || (isset($payload['snapshot']) && !is_bool($payload['snapshot']))
        || !is_array($payload['witnesses']) || !array_is_list($payload['witnesses']) || count($payload['witnesses']) > 8) {
        return ['ok' => false, 'error' => 'invalid quest observation'];
    }
    $name = $clean($payload['quest_name'], 256);
    $location = $clean($payload['location_name'], 256);
    if ($name === null || $name === '' || $location === null) return ['ok' => false, 'error' => 'invalid quest observation'];
    $people = [];
    foreach (array_merge($payload['witnesses'], [$GLOBALS['PLAYER_NAME'] ?? 'Player']) as $person) {
        $person = $clean($person, 128);
        if ($person === null || $person === '') return ['ok' => false, 'error' => 'invalid witness'];
        if (!in_array(mb_strtolower($person, 'UTF-8'), array_map(static fn($p) => mb_strtolower($p, 'UTF-8'), $people), true)) $people[] = $person;
    }
    $db = $GLOBALS['db'];
    $id = $payload['quest_editor_id'];
    $stage = $payload['stage'];
    $gamets = $payload['gamets'];
    $marker = 'quest_observation:' . strtolower($id) . ':' . $stage
        . ':seq:' . (isset($payload['load_seq']) ? (string)$payload['load_seq'] : 'legacy')
        . ':snapshot:' . (!empty($payload['snapshot']) ? '1' : '0');
    $markerSql = $db->escape($marker);
    $typeSql = $db->escape($type);
    // Serialize observations and coordinate with the quest engine's instance locks.
    $lock = "hashtext('world_quest_observation'), hashtext('" . $db->escape(strtolower($id)) . "')";
    $db->query("SELECT pg_advisory_lock($lock)");
    $started = false;
    try {
        if ($db->execQuery('BEGIN') === false) throw new RuntimeException('begin failed');
        $started = true;
        $idSql = $db->escape($id);
        $rows = $db->fetchAll("SELECT quest_key FROM skyrim_quest_instances WHERE lower(quest_editor_id)=lower('$idSql') ORDER BY quest_key");
        foreach ($rows as $row) {
            $key = $db->escape(chimQuestEngineNormalizeQuestKey($row['quest_key']));
            $db->query("SELECT pg_advisory_xact_lock(hashtext('chim_quest_instance'), hashtext('$key'))");
        }
        $instances = $db->fetchAll("SELECT quest_key,last_gamets,state_json::text AS state_json FROM skyrim_quest_instances WHERE lower(quest_editor_id)=lower('$idSql') FOR UPDATE");
        $seq = $payload['load_seq'] ?? null;
        foreach ($instances as $instance) {
            $state = json_decode($instance['state_json'] ?? '{}', true);
            $oldSeq = is_array($state) && isset($state['load_seq']) && is_numeric($state['load_seq']) ? (int)$state['load_seq'] : 0;
            if (($seq !== null && $seq < $oldSeq) || (empty($payload['snapshot']) && ($seq === null || $seq === $oldSeq) && $instance['last_gamets'] !== null && $gamets < (int)$instance['last_gamets'])) {
                $db->execQuery('ROLLBACK'); $started = false;
                return ['ok' => true, 'event_type' => $type, 'stale' => true];
            }
        }
        $now = time();
        $duplicate = $db->fetchOne("SELECT rowid FROM eventlog WHERE type='$typeSql' AND sess='$markerSql' AND localts >= " . ($now - 5) . " LIMIT 1");
        if ($duplicate) {
            $db->execQuery('ROLLBACK'); $started = false;
            return ['ok' => true, 'duplicate' => true, 'event_type' => $type];
        }
        $verbs = ['quest_stage' => 'stage reached', 'quest_started' => 'started', 'quest_completed' => 'completed', 'quest_failed' => 'failed', 'quest_stopped' => 'stopped'];
        $line = 'Quest ' . $verbs[$type] . ': ' . $name . ' (' . $id . ')' . ($type === 'quest_stage' ? ', stage ' . $stage : '') . '.';
        $inserted = $db->insertReturningId('eventlog', [
            'ts' => $now, 'gamets' => $gamets, 'type' => $type, 'data' => $line,
            'sess' => $marker, 'localts' => $now, 'people' => '|' . implode('|', $people) . '|',
            'location' => $location === '' ? '' : '(Context location: ' . $location . ')', 'party' => ''
        ], 'rowid');
        if (!$inserted) throw new RuntimeException('could not record quest observation');

        // Never call chimQuestEngineHandleEvent here: it can roll back all quests on an older save.
        $states = ['quest_started' => 'running', 'quest_completed' => 'completed', 'quest_failed' => 'failed', 'quest_stopped' => 'stopped'];
        foreach ($instances as $instance) {
            $key = $db->escape($instance['quest_key']);
            $stateUpdate = isset($states[$type]) ? ", run_state='" . $db->escape($states[$type]) . "'" : '';
            $oldState = json_decode($instance['state_json'] ?? '{}', true);
            $oldSeq = is_array($oldState) && isset($oldState['load_seq']) && is_numeric($oldState['load_seq']) ? (int)$oldState['load_seq'] : 0;
            $reset = !empty($payload['snapshot']) || ($seq !== null && $seq > $oldSeq);
            $stateFields = "jsonb_build_object('current_stage', $stage, 'observed_stage', $stage)";
            if ($seq !== null) $stateFields .= " || jsonb_build_object('load_seq', $seq::bigint)";
            elseif ($reset && $oldSeq > 0) $stateFields .= " || jsonb_build_object('load_seq', $oldSeq::bigint)";
            $baseState = $reset ? "'{}'::jsonb" : "(CASE WHEN jsonb_typeof(state_json)='object' THEN state_json ELSE '{}'::jsonb END)";
            $stateJson = "$baseState || $stateFields";
            if ($db->execQuery("UPDATE skyrim_quest_instances SET current_stage=$stage, last_gamets=$gamets$stateUpdate, state_json=$stateJson WHERE quest_key='$key'") === false) throw new RuntimeException('quest state update failed');
        }
        if ($db->execQuery('COMMIT') === false) throw new RuntimeException('commit failed');
        $started = false;
        return ['ok' => true, 'event_type' => $type, 'instances' => count($instances)];
    } catch (Throwable $e) {
        if ($started) $db->execQuery('ROLLBACK');
        error_log('World quest observation failed: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'quest observation failed'];
    } finally {
        $db->query("SELECT pg_advisory_unlock($lock)");
    }
}
