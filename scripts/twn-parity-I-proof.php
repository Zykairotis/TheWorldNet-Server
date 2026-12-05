<?php
$root='/var/www/html/HerikaServer/';
$GLOBALS['ENGINE_ROOT']=$GLOBALS['ENGINE_PATH']=$root;
require_once $root.'lib/runtime_bootstrap.php';
chimRuntimeBootstrap($root,['load_general_settings'=>true,'load_player_name'=>true,'load_narrator'=>true]);
require_once $root.'prompts/command_prompt.php';
require_once $root.'lib/chat_helper_functions.php';
require_once $root.'lib/data_functions.php';
require_once $root.'lib/dynamic_update_util.php';
require_once $root.'lib/core/npc_master.class.php';
require_once $root.'lib/core/core_profiles.class.php';
require_once $root.'lib/core/llm_connector.class.php';
require_once $root.'lib/core/tts_connector.class.php';
require_once $root.'lib/dynamic_profile_scheduler.php';
$db=$GLOBALS['db'];
$clock=dps_state(ptp_connect(),'DYNAMIC_PROFILE_CLOCK');
if (($argv[1] ?? '') === 'scheduler') {
 echo json_encode(['scheduler'=>dps_run('Camilla Valerius'),'clock_age_seconds'=>time()-(int)($clock['seen']??0)])."\n";
 exit;
}
if (($argv[1] ?? '') === 'thought') {
 require_once $root.'lib/npc_private_thoughts.php';
 $npc=(new NpcMaster())->getById(2194); $profile=(new CoreProfile())->getById(1);
 $manager=new LLMConnector(); $connector=$manager->getById((int)$profile['llm_primary_id']);
 $manager->setOldGlobals($connector); $GLOBALS['CHIM_CORE_CURRENT_CONNECTOR_DATA']=$connector;
 $GLOBALS['CHIM_CORE_CURRENT_PROFILE_DATA']=$profile; $GLOBALS['CHIM_CORE_CURRENT_NPC_DATA']=$npc;
 $GLOBALS['HERIKA_NAME']='Camilla Valerius'; $GLOBALS['gameRequest']=['inputtext',time(),(int)$clock['gamets'],'proof'];
 chimBeginPrivateThoughts();
 $db->query('BEGIN');
 try {
  $event=$db->fetchOne("INSERT INTO eventlog (type,data,gamets,localts,ts,people,delivery_state,dynamic_profile_pending) VALUES ('chat','proof',".(int)$clock['gamets'].",".time().",".time().",'Camilla Valerius','spoken',false) RETURNING rowid");
  $GLOBALS['CHIM_PRIVATE_THOUGHT_TURN']['event_id']=(int)$event['rowid'];
  $handler=$manager->getConnector($connector);
  $raw=$handler->fast_request([['role'=>'system','content'=>'You are Camilla Valerius. Reply as JSON with string fields message and internal_thought. '.chimPrivateThoughtInstructions()],['role'=>'user','content'=>'The traveler has returned the Golden Claw to your family. Respond briefly.']],['MAX_TOKENS'=>512],'private_thought_proof');
  chimStorePrivateThoughtResponse($raw);
  $stored=$db->fetchOne('SELECT private_thought FROM eventlog WHERE rowid='.(int)$event['rowid']);
  echo json_encode(['gate'=>chimPrivateThoughtResponseEnabled(),'event_id'=>$event['rowid'],'stored'=>!empty($stored['private_thought']),'response_valid'=>is_array(json_decode($raw,true))])."\n";
 } finally { $db->query('ROLLBACK'); }
 exit;
}
if (($argv[1] ?? '') === 'relationship') {
 require_once $root.'lib/relationship_manager.php';
 require_once $root.'ext/relationship_system/relationship_llm.php';
 $db->query('BEGIN');
 try { $result=(new RelationshipLLM())->evaluateContext(2194,'Thank you for returning the Golden Claw.', ['dialogue'=>['The traveler returned the Golden Claw to Lucan and Camilla.']]); echo json_encode(['relationship_result'=>$result])."\n"; }
 finally { $db->query('ROLLBACK'); }
 exit;
}
$GLOBALS['HERIKA_NAME']='Camilla Valerius';
$GLOBALS['gameRequest']=['diary',time(),(int)$clock['gamets'],''];
if (($argv[1] ?? '') === 'follower') {
 $db->query('BEGIN');
 try {
  $ok=generateFollowerDiary('Camilla Valerius',$GLOBALS['gameRequest'],'proof');
  $row=$db->fetchOne("SELECT rowid,content FROM diarylog WHERE people='Camilla Valerius' AND topic LIKE '%proof%' ORDER BY rowid DESC LIMIT 1");
  echo json_encode(['follower_ok'=>$ok,'row_id'=>$row['rowid']??null,'characters'=>mb_strlen($row['content']??'')])."\n";
 } finally { $db->query('ROLLBACK'); }
 exit;
}
$db->query('BEGIN');
try {
 $ok=generateNearbyDiary('Camilla Valerius',$GLOBALS['gameRequest'],'proof');
 $row=$db->fetchOne("SELECT rowid,content FROM diarylog WHERE people='Camilla Valerius' AND topic LIKE '%proof%' ORDER BY rowid DESC LIMIT 1");
 $profile=(new CoreProfile())->getById(1);
 $block=chimBuildLatestDiaryContextBlock('Camilla Valerius',$profile);
 echo json_encode(['nearby_ok'=>$ok,'row_id'=>$row['rowid']??null,'characters'=>mb_strlen($row['content']??''),'readback_matches'=>!empty($row['content']) && strpos($block,htmlspecialchars($row['content'],ENT_QUOTES|ENT_XML1|ENT_SUBSTITUTE,'UTF-8'))!==false],JSON_UNESCAPED_SLASHES)."\n";
} finally { $db->query('ROLLBACK'); }
