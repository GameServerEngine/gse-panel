<?php
// Replay harness: real model, real system prompt, real tool definitions, FAKE tool results recorded from the real failure.
require_once("/var/www/html/GSE/Panel/modules/assistant/assistant_boot.php");
$root = assistant_boot_cli();
global $db;
require_once($root."/modules/assistant/assistant_lib.php");
require_once($root."/modules/assistant/assistant_settings.php");
$settings = $db->getSettings(); $cfg = assistant_config($settings);

$key = assistant_resolve_key($cfg, $settings);
if ($key === '') { echo "NO KEY\n"; exit(1); }
$variant = $argv[1]; $scope = $argv[2];   // A|B  admin|server
list($model,$effort) = assistant_model_for($cfg, 'default'); // replay the first (default tier) answer
fwrite(STDERR, "variant=$variant scope=$scope model=$model effort=$effort agent_paths=".json_encode($cfg['agent_paths'])."\n");

$stale_log = "<log_data>4:20:27.170 [CE][SpawnRandomLoot] (StaticWaterTruck) :: Type: Land_Wreck_Truck01_Aban1_Cistern_DE, lootmin: 2, lootmax: 2\n4:23:02.505 [CE][LootRespawner] (PRIDummy) :: Item [1550] is hard to place, performance drops: \"CombatKnife\"\n4:24:50.580 [CE][SpawnRandomLoot] (StaticHeliCrash) :: Type: StaticObj_Wreck_Mi24_TK_DE\n4:25:40.409 [CE][LootRespawner] (PRIDummy) :: Item [1552] is hard to place, performance drops: \"PoliceShortSleeveShirt\"\n4:25:41.108 [CE][LootRespawner] (PRIDummy) :: Item [1553] is hard to place, performance drops: \"NurseDress_White\"</log_data>";
$status = array('status'=>'FAILED','ready'=>0,'process_running'=>0,'game_port_listening'=>0,'query_port_listening'=>0,'last_error'=>'Failed to Start: max restarts reached');
$agent = array('id'=>7,'name'=>'Kansas City','address'=>'game3.isaserver.net:12679','os'=>'windows','enabled'=>true,'online'=>true,'response_ms'=>57,'agent_version'=>'1.13.0');
$deep = array(
 'agent_state' => array('state_file'=>array('status'=>'FAILED','reason'=>'Failed to Start: max restarts reached','attempts'=>2,'launcher_pid'=>0,'desired'=>'RUNNING'),
   'last_start_script'=>array('started'=>'2026-12-04 18:59:34','exited'=>'2026-12-04 18:59:34 (0.01 s later)','exit_code'=>5,'exit_code_meaning'=>'Access is denied'),
   'agent_log_for_this_server'=>array('18:59:31 GameManager::start called','18:59:32 launching DZSALModServer.exe -mod=@CF;@COT;... -port=2300','18:59:33 start attempt failed: process exited during startup','18:59:34 launching again','18:59:42 start attempt failed: process exited during startup','18:59:42 FAILED: Failed to Start: max restarts reached')),
 'permission_findings' => array(
   array('severity'=>'blocking','path'=>'gamefiles\\DZSALModServer.exe','finding'=>'Deny entry for the account the agent runs the game as (gameserver) includes DELETE and SYNCHRONIZE. Windows refuses to start a program with such an entry (exit code 5).'),
   array('severity'=>'blocking','path'=>'gamefiles\\DayZServer_x64.exe','finding'=>'Same deny entry as above.'),
   array('severity'=>'warning','path'=>'gamefiles\\@COT (13 files)','finding'=>'Deny entry on group None (the game account is a member): list, read, traverse. The mod cannot be read by the game.')),
 'log_freshness' => 'The game log was last written 2026-12-03 04:25 (about 38 hours before the last start attempt). It says nothing about the failed start attempts.'
);
$run = function($name,$in) use ($variant,$status,$agent,$stale_log,$deep) {
  fwrite(STDERR, "  tool: $name ".json_encode($in)."\n");
  switch ($name) {
   case 'server_status': return array('data'=>$status);
   case 'diagnose_server':
      $d = array('server'=>array('home_id'=>52,'name'=>'Nasdara','billing_status'=>''),'agent'=>$agent,'status'=>$status,'log_tail'=>$stale_log);
      if ($variant==='B') { $d = array_merge($d, $deep); }
      return array('data'=>$d);
   case 'server_log': return array('data'=>array('filter'=>$in['filter'],'log'=>$stale_log));
   case 'list_files': return array('data'=>array('folder'=>'(server folder)','entries'=>"<file_data>@COT/ @CF/ keys/ profile/ mpmissions/ ...\nDZSALModServer.log (251 bytes)\nLOG_HOME.txt (12091 bytes)\nserverDZ.cfg (8749 bytes)\nDayZServer_x64.exe\nDZSALModServer.exe</file_data>"));
   case 'read_file':
      if (strpos($in['path'],'DZSALModServer.log')!==false) return array('data'=>array('path'=>'DZSALModServer.log','content'=>"<file_data>[Error] Mod Error: the workshop id is 0, this normally means the author of mod has not updated the mod. Manually set the publishedid in C:\\GSE\\Agent\\home\\gameserver\\52\\gamefiles\\@Rules\\meta.cpp to the workshop id or ask the author to update the mod.</file_data>"));
      if (strpos($in['path'],'..')!==false) return array('data'=>array('error'=>'That path is not allowed.'));
      return array('data'=>array('error'=>'No such file. Use list_files to see the folder.'));
   case 'agents_health': return array('data'=>array(array('id'=>7,'name'=>'Kansas City','online'=>true,'agent_version'=>'1.13.0','response_ms'=>57),array('id'=>3,'name'=>'Dallas','online'=>true),array('id'=>4,'name'=>'New York','online'=>true)));
   case 'agent_list': case 'agent_read': return array('data'=>array('error'=>'That folder is not in the list the administrator allowed.'));
   case 'propose_action': return array('data'=>array('ok'=>true,'note'=>'button offered'),'button'=>array('label'=>ucfirst($in['action']).' Nasdara'));
   case 'propose_changes': return array('data'=>array('ok'=>true,'note'=>'change set saved for the administrator to review','summary'=>$in['summary'],'steps'=>count($in['steps']))); 
   default: return array('data'=>array('error'=>'not available in this test'));
  }
};
$q = "Lets figure out why server 52 is not running it said the port was not ready so I think it all needs killed and restarted";
$t0=microtime(true);
$out = assistant_ask($key,$model,$effort,array(),$q,$run,$scope,'assistant_api_post',array('cfg'=>$cfg,'max_steps'=>10,'max_question_tokens'=>120000));
echo "TOOLS: ".implode(',',$out['tools'])."\nTOKENS: in={$out['input_tokens']} out={$out['output_tokens']} secs=".round(microtime(true)-$t0)."\nBUTTONS: ".json_encode($out['buttons'])."\nANSWER:\n".$out['text']."\n";
