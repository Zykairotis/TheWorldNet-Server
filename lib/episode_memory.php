<?php
/** Generate witness memories from closed eventlog episodes. CLI only. */
if (PHP_SAPI !== 'cli' || !in_array($argv[1] ?? '', ['--dry-run', '--once'], true)) {
    fwrite(STDERR, "Usage: php lib/episode_memory.php --dry-run|--once [limit]\n"); exit(1);
}
try {
    $root = dirname(__DIR__) . '/';
    $GLOBALS['ENGINE_ROOT'] = $GLOBALS['ENGINE_PATH'] = $root;
    require_once $root . 'lib/runtime_bootstrap.php';
    chimRuntimeBootstrap($root, ['load_general_settings' => true, 'load_player_name' => true, 'load_narrator' => true]);
    require_once $root . 'lib/logger.php';
    require_once $root . 'lib/core/api_badge.class.php';
    require_once $root . 'lib/core/llm_connector.class.php';
    require_once $root . 'lib/memory_helper_vectordb.php';
    $db = $GLOBALS['db'];
    $dry = $argv[1] === '--dry-run';
    $limit = max(2, min(500, (int)($argv[2] ?? 60)));
    $locked = $db->fetchOne("SELECT pg_try_advisory_lock(hashtext('twn_episode_memory')) AS locked");
    if (($locked['locked'] ?? 'f') !== 't') { echo "Episode worker already running.\n"; exit(0); }
    try {
        $marker = $db->fetchOne("SELECT value FROM conf_opts WHERE id='TWN_EPISODE_LAST_ROWID'");
        $after = max(0, (int)($marker['value'] ?? 0));
        // Oldest-first so a backlog is consumed in order (newest-first skipped older rows).
        $types = "'chat','infoaction','death','infoloc','location','ext_held_item_pickup','ext_held_item_drop','npcspellcast','spellcast','itemfound','itemtransfer','goodnight','goodmorning','combatend','combatendmighty','bounty','levelup','rpg_lvlup','rpg_shout','rpg_word','rpg_soul','lockpicked','shout','book','info_timeforward'";
        $rows = $db->fetchAll("SELECT rowid,type,data,localts,gamets,people,location FROM eventlog WHERE rowid > $after AND (type IN ($types) OR type LIKE 'inputtext%' OR type LIKE 'quest\\_%' ESCAPE '\\') ORDER BY rowid ASC LIMIT $limit");
        $skipTo = 0;
        $episodes = []; $episode = [];
        foreach ($rows as $row) {
            $last = $episode ? end($episode) : null;
            if ($last && abs((int)$row['localts'] - (int)$last['localts']) > 90 && ($row['location'] === '' || $row['location'] !== $last['location'])) {
                $episodes[] = $episode; $episode = [];
            }
            $episode[] = $row;
            if ($row['type'] === 'quest_completed') { $episodes[] = $episode; $episode = []; }
        }
        if ($episode) $episodes[] = $episode;
        $connector = new LLMConnector();
        $config = $connector->getById((int)($GLOBALS['CORE_CONNECTOR_SUMMARY'] ?? 0));
        if (!$config) throw new RuntimeException('Summary connector unavailable');
        $connector->setOldGlobals($config);
        $GLOBALS['CHIM_CORE_CURRENT_CONNECTOR_DATA'] = $config;
        $GLOBALS['CURRENT_CONNECTOR'] = $config['driver'];
        $handler = $connector->getConnector($config);
        $calls = 0;
        foreach ($episodes as $group) {
            $last = end($group);
            if (time() - (int)$last['localts'] < 90 && $last['type'] !== 'quest_completed') break;
            $groupEnd = (int)$last['rowid'];
            $people = [];
            foreach ($group as $event) foreach (explode('|', $event['people'] ?? '') as $name) {
                $name = trim($name);
                if ($name !== '' && strcasecmp($name, $GLOBALS['PLAYER_NAME'] ?? 'Player') !== 0) $people[$name] = true;
            }
            if (count($group) < 2 || !$people) { $skipTo = $groupEnd; continue; }
            $names = array_keys($people);
            $quoted = array_map(static fn($n) => "'" . $db->escape($n) . "'", $names);
            $known = $db->fetchAll('SELECT npc_name FROM core_npc_master WHERE npc_name IN (' . implode(',', $quoted) . ')');
            $people = array_fill_keys(array_column($known, 'npc_name'), true);
            if (!$people) { $skipTo = $groupEnd; continue; }
            if ($calls++ >= 20) break;
            $prompt = [['role'=>'system','content'=>'Return only a JSON array, one object per listed witness: {"npc":"name","memory":"first person, at most 60 words","importance":0.0,"emotion":"word","tags":["word"]}. Events may be speech, deaths, arrivals, spells or item changes; remember only what a witness could perceive; the first person is the witness; no invention.'], ['role'=>'user','content'=>json_encode(['witnesses'=>array_keys($people),'events'=>array_map(static fn($e)=>['type'=>$e['type'],'text'=>$e['data']],$group)], JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE)]];
            $raw = $handler->fast_request($prompt, ['MAX_TOKENS'=>1500], 'summary');
            echo "LLM JSON: " . $raw . "\n";
            $decoded = json_decode(trim(preg_replace('/^```(?:json)?\s*|\s*```$/i', '', (string)$raw)), true);
            if (!is_array($decoded) || !array_is_list($decoded) || !$decoded) throw new RuntimeException('Invalid LLM JSON; episode remains retryable');
            if ($db->execQuery('BEGIN') === false) throw new RuntimeException('Could not start transaction');
            try {
                foreach ($decoded as $item) {
                    if (!is_array($item) || !isset($people[$item['npc'] ?? '']) || !is_string($item['memory'] ?? null) || !is_numeric($item['importance'] ?? null) || !is_array($item['tags'] ?? null)) continue;
                    $text = trim($item['memory']);
                    if ((float)$item['importance'] < 0.35 || (float)$item['importance'] > 1 || $text === '' || count(preg_split('/\s+/u', $text)) > 60) continue;
                    $tags = implode(' ', array_map(static fn($x) => '#' . preg_replace('/[^\pL\pN_]/u', '', (string)$x), array_filter($item['tags'], 'is_string')));
                    $summary = '#Summary: ' . $text . "\n\n#Tags: " . $tags . "\nEmotion: " . (is_string($item['emotion'] ?? null) ? $item['emotion'] : '');
                    echo 'Memory for ' . $item['npc'] . ': ' . $text . "\n";
                    $uid = $db->insertReturningId('memory', ['speaker'=>$item['npc'],'listener'=>$GLOBALS['PLAYER_NAME'] ?? 'Player','message'=>$text,'session'=>'episode:' . $last['rowid'],'gamets'=>(int)$last['gamets'],'event'=>'episode','ts'=>time(),'localts'=>time()], 'uid');
                    if (!$uid) throw new RuntimeException('Memory insert failed');
                    $id = $db->insertReturningId('memory_summary', ['gamets_truncated'=>(int)$last['gamets'],'n'=>count($group),'packed_message'=>$text,'summary'=>$summary,'classifier'=>'episode','uid'=>$uid,'companions'=>'|' . $item['npc'] . '|','scope'=>'global','tags'=>$tags,'location'=>(string)($last['location'] ?? ''),'importance'=>(float)$item['importance']], 'rowid');
                    if (!$id || !storeMemory(null, $summary, (int)$id)) throw new RuntimeException('Memory embedding failed');
                }
                $end = (int)$last['rowid'];
                if ($db->execQuery("INSERT INTO conf_opts(id,value) VALUES ('TWN_EPISODE_LAST_ROWID','$end') ON CONFLICT(id) DO UPDATE SET value=excluded.value") === false) throw new RuntimeException('Marker update failed');
                if ($dry) {
                    if ($db->execQuery('ROLLBACK') === false) throw new RuntimeException('Rollback failed');
                    echo "Dry-run writes rolled back.\n";
                } elseif ($db->execQuery('COMMIT') === false) throw new RuntimeException('Commit failed');
            } catch (Throwable $e) { $db->execQuery('ROLLBACK'); throw $e; }
        }
        if (!$dry && $skipTo > 0) {
            $cur = $db->fetchOne("SELECT value FROM conf_opts WHERE id='TWN_EPISODE_LAST_ROWID'");
            if ($skipTo > (int)($cur['value'] ?? 0)) $db->execQuery("INSERT INTO conf_opts(id,value) VALUES ('TWN_EPISODE_LAST_ROWID','$skipTo') ON CONFLICT(id) DO UPDATE SET value=excluded.value");
        }
    } finally { $db->query("SELECT pg_advisory_unlock(hashtext('twn_episode_memory'))"); }
} catch (Throwable $e) { error_log('Episode memory: ' . $e->getMessage()); exit(1); }
