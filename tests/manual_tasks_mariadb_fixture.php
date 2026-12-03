<?php
declare(strict_types=1);
// Dedicated disposable database only; never uses the application's connection configuration.
if(getenv('CALLTRACK_TEST_FIXTURES')!=='1')throw new RuntimeException('Fixture opt-in required');
$db=new PDO('mysql:host=analytics-test-mariadb;dbname=analytics_http_test','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
require_once __DIR__.'/../api/manager_tasks_service.php';
function verify(bool $ok,string $label):void {if(!$ok)throw new RuntimeException($label);}
$action=$argv[1]??'';
if($action==='catalog'){
 verify(getenv('CALLTRACK_STORAGE_DIR')==='/tmp/calltrack-manual-fixture','Temporary catalog required');
 require_once __DIR__.'/../api/client_directory.php';
 writeClientsCache([['id'=>'legacy-client','name'=>'Synthetic existing customer','phones'=>[],'fields'=>['id'=>'legacy-client']]]);
}elseif($action==='setup'){
 verify((int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()")->fetchColumn()===0,'Fresh database required');
 ensureWebAuthTables($db);
 foreach([[1,'Admin','admin'],[2,'Supervisor','supervisor'],[3,'Manager A','manager'],[4,'Manager B','manager'],[6,'Manager C','manager']] as [$id,$name,$role])
  $db->prepare('INSERT INTO web_users(id,display_name,role,is_active,login,pin_hash) VALUES(?,?,?,1,?,?)')->execute([$id,$name,$role,"fixture$id@example.test",'disabled']);
 foreach(['20261020_manager_bindings.sql','20261020_analytics_tasks.sql','20261020_analytics_task_policy.sql'] as $file)$db->exec(file_get_contents(__DIR__.'/../database/'.$file));
 $db->exec('ALTER TABLE manager_tasks ADD COLUMN deleted_at TIMESTAMP NULL DEFAULT NULL');
 $db->exec('ALTER TABLE analytics_open_task_slots ADD COLUMN reopened_slot_key CHAR(64) NULL');
 $db->exec('CREATE INDEX ix_analytics_reopened_slot ON analytics_open_task_slots(reopened_slot_key)');
 $task=createManagerTask($db,['id'=>1,'role'=>'admin'],['client_id'=>'legacy-client','assignee_id'=>3,'title'=>'Existing task','description'=>'Preserve me'])['task'];
 $db->prepare("UPDATE manager_tasks SET family='INACTIVITY',source_signal_key=?,evidence_json=? WHERE id=?")->execute([hash('sha256','legacy-signal'),json_encode(['signal'=>['last_purchase'=>'2026-01-01','signal_type'=>'CHURN_RISK']]),$task['id']]);
 $db->prepare('INSERT INTO analytics_open_task_slots(slot_key,task_id) VALUES(?,?)')->execute([taskSlot('legacy-client','INACTIVITY'),$task['id']]);
 $before=[$db->query('SELECT * FROM manager_tasks')->fetchAll(),$db->query('SELECT * FROM manager_task_events')->fetchAll()];
 for($run=1;$run<=2;$run++){
  $db->exec(file_get_contents(__DIR__.'/../database/20261203_manual_manager_tasks.sql'));
  verify($before===[$db->query('SELECT * FROM manager_tasks')->fetchAll(),$db->query('SELECT * FROM manager_task_events')->fetchAll()],"Data preserved after migration $run");
  echo "Migration $run: PASS; existing tasks/events unchanged\n";
 }
 $columns=$db->query("SELECT TABLE_NAME,COLUMN_NAME,IS_NULLABLE,DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND ((TABLE_NAME='manager_tasks' AND COLUMN_NAME='client_id') OR (TABLE_NAME='manager_task_events' AND COLUMN_NAME='data_json')) ORDER BY TABLE_NAME")->fetchAll();
 $columns=array_column($columns,null,'COLUMN_NAME');
 verify($columns['data_json']['DATA_TYPE']==='mediumtext'&&$columns['client_id']['IS_NULLABLE']==='YES','Column definitions');
 echo 'Version: '.$db->query('SELECT VERSION()')->fetchColumn()."\n";
 foreach(['manager_tasks','manager_task_events'] as $table)echo $db->query('SHOW CREATE TABLE '.$table)->fetch(PDO::FETCH_NUM)[1].";\n";
 updateManagerTask($db,['id'=>3,'role'=>'manager'],$task['id'],['version'=>1,'status'=>'DONE']);
 updateManagerTask($db,['id'=>3,'role'=>'manager'],$task['id'],['version'=>2,'status'=>'OPEN']);
 verify((int)$db->query('SELECT COUNT(*) FROM analytics_open_task_slots')->fetchColumn()===1,'Existing analytic task reopens');
 echo "Existing analytic task: completion/reopen PASS\n";
}elseif($action==='snapshot'){
 echo json_encode(['tasks'=>$db->query('SELECT * FROM manager_tasks ORDER BY id')->fetchAll(),'events'=>$db->query('SELECT * FROM manager_task_events ORDER BY id')->fetchAll(),'slots'=>$db->query('SELECT * FROM analytics_open_task_slots ORDER BY slot_key')->fetchAll(),'analytic_count'=>(int)$db->query('SELECT COUNT(*) FROM manager_tasks WHERE source_signal_key IS NOT NULL')->fetchColumn()],JSON_THROW_ON_ERROR);
}elseif($action==='fail-on'){
 $db->exec("CREATE TRIGGER manual_batch_failure BEFORE INSERT ON manager_task_events FOR EACH ROW BEGIN IF NEW.event_type='CREATED' AND EXISTS(SELECT 1 FROM manager_tasks WHERE id=NEW.task_id AND assignee_id=4 AND family='MANUAL') THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Injected batch failure'; END IF; END");
}elseif($action==='fail-off'){$db->exec('DROP TRIGGER manual_batch_failure');}
else throw new RuntimeException('Unknown fixture action');
