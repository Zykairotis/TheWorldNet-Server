<?php
$root='/var/www/html/HerikaServer/';
$GLOBALS['ENGINE_ROOT']=$GLOBALS['ENGINE_PATH']=$root;
require_once $root.'lib/runtime_bootstrap.php';
chimRuntimeBootstrap($root,['load_general_settings'=>true,'load_player_name'=>true,'load_narrator'=>true]);
require_once $root.'lib/memory_ranking.php';
$db=$GLOBALS['db'];
$clock=json_decode($db->fetchOne("SELECT value FROM conf_opts WHERE id='DYNAMIC_PROFILE_CLOCK'")['value'] ?? '{}',true);
foreach (['did you get the claw back','who are you','how is Lucan','tell me about the rain','what happened in Whiterun'] as $query) {
    $url=$GLOBALS['FEATURES']['MEMORY_EMBEDDING']['TXTAI_URL'].'/embed';
    $ctx=stream_context_create(['http'=>['method'=>'POST','header'=>"Content-Type: application/json\r\n",'content'=>json_encode(['text'=>$query]),'timeout'=>60]]);
    $response=json_decode(file_get_contents($url,false,$ctx),true);
    if (empty($response['embedding'])) throw new RuntimeException('Embedding failed');
    $vector="'[".implode(',',array_map('floatval',$response['embedding']))."]'";
    $terms=preg_split('/\s+/',strtolower($query));
    $ts=$db->escape(implode(' | ',$terms));
    $rows=$db->fetchAll("SELECT s.rowid,s.classifier,s.gamets_truncated,s.companions,s.tags,s.location,s.importance,s.emotion_score,s.summary, s.embedding <-> $vector distance,ts_rank(s.native_vec,to_tsquery('$ts')) rank_fts,(SELECT m.speaker FROM memory m WHERE m.uid=s.uid ORDER BY m.rowid DESC LIMIT 1) memory_speaker,(SELECT m.listener FROM memory m WHERE m.uid=s.uid ORDER BY m.rowid DESC LIMIT 1) memory_listener FROM memory_summary s WHERE s.embedding IS NOT NULL AND (position('|camilla valerius|' in lower(s.companions))>0 OR position('|camilla|' in lower(s.companions))>0) AND (s.scope IS NULL OR s.scope='global') ORDER BY (s.embedding <-> $vector)-ts_rank(s.native_vec,to_tsquery('$ts')),distance,s.gamets_truncated DESC,s.rowid DESC");
    $before=[]; $eligible=[];
    foreach ($rows as $row) { $row=chimSelectBestHybridMemoryCandidate([$row]); $eligible[]=$row; if ((($row['rank_all']+$row['rank_any'])/2 > .25 || $row['rank_any']>.50) && count($before)<3) $before[]=(int)$row['rowid']; }
    $ranked=chimRankMemoryCandidates($eligible,['speaker'=>'Camilla Valerius','listener'=>$GLOBALS['PLAYER_NAME']??'','gamets'=>(int)($clock['gamets']??0),'query'=>$query,'location'=>'']);
    $after=[]; foreach(array_slice($ranked,0,3) as $r) $after[]=['id'=>(int)$r['rowid'],'score'=>round($r['twn_score'],4),'signals'=>$r['twn_components'],'importance_boost'=>$r['twn_importance_boost']];
    echo json_encode(['query'=>$query,'before'=>$before,'after'=>$after],JSON_UNESCAPED_SLASHES)."\n";
}
