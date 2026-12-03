<?php
declare(strict_types=1);
require_once __DIR__.'/../api/manager_tasks_service.php';
require_once __DIR__.'/../api/manager_tasks_view.php';
require_once __DIR__.'/fixtures/analytics/database.php';
function taskViewClients(array $ids): array {return array_fill_keys($ids,['name'=>'Synthetic client']);}
function manualCheck(bool $ok,string $label): void {if(!$ok)throw new RuntimeException($label);}
function manualReject(callable $fn,string $class): void {try{$fn();}catch(Throwable $e){if($e instanceof $class)return;throw $e;}throw new RuntimeException('Expected '.$class);}
function manualRow(PDO $pdo,string $id): array {$q=$pdo->prepare('SELECT * FROM manager_tasks WHERE id=?');$q->execute([$id]);return $q->fetch(PDO::FETCH_ASSOC);}
$pdo=analyticsTestDatabase();
$pdo->exec("INSERT INTO web_users VALUES(6,'Third Manager','manager',1)");
$admin=['id'=>1,'role'=>'admin'];$boss=['id'=>2,'role'=>'supervisor'];$manager=['id'=>3,'role'=>'manager'];$other=['id'=>4,'role'=>'manager'];
$input=['assignee_ids'=>[3],'description'=>'Связаться с клиентом и согласовать план','due_date'=>'2026-12-10'];
foreach([$admin,$boss] as $actor){
    $result=createManualManagerTasks($pdo,$actor,$input);$id=$result['ids'][0];$row=manualRow($pdo,$id);
    manualCheck($row['client_id']===null&&$row['status']==='OPEN'&&(int)$row['created_by']===$actor['id']&&$row['created_at']!==null,'creator, date, initial status, no client');
    manualCheck($row['family']==='MANUAL'&&$row['source_signal_key']===null&&$row['due_at']==='2026-12-10 20:59:59','manual source and Moscow deadline');
    $detail=taskViewDetail($pdo,$actor,$id);manualCheck($detail['task']['creator_name']!==null&&$detail['client']===null,'author shown without directory lookup');
    updateManagerTask($pdo,$actor,$id,['version'=>1,'description'=>'Обновлённый текст','due_date'=>'2026-12-11']);
    $row=manualRow($pdo,$id);manualCheck($row['description']==='Обновлённый текст'&&$row['due_at']==='2026-12-11 20:59:59'&&(int)$row['assignee_id']===3,'admin/supervisor edit text and deadline only');
    manualReject(fn()=>updateManagerTask($pdo,$actor,$id,['version'=>1,'description'=>'Stale']),TaskConflict::class);
    $history=taskViewDetail($pdo,$actor,$id)['history'];$audit=json_decode($history[0]['data_json'],true);
    manualCheck($audit['old_description']===$input['description']&&$audit['description']==='Обновлённый текст'&&$audit['old_due_at']!==$audit['due_at'],'edit audit old and new values');
    deleteManagerTask($pdo,$actor,$id,2);$deleted=manualRow($pdo,$id);
    manualCheck($deleted['deleted_at']!==null&&(int)$deleted['version']===3,'soft delete retains task');
    manualCheck(taskViewDetail($pdo,$admin,$id)===null&&!in_array($id,array_column(taskViewList($pdo,$admin,[])['items'],'id'),true),'deleted task hidden');
    $q=$pdo->prepare('SELECT * FROM manager_task_events WHERE task_id=? ORDER BY id');$q->execute([$id]);$events=$q->fetchAll();
    manualCheck(count($events)===4&&end($events)['event_type']==='DELETED'&&(int)end($events)['actor_id']===$actor['id']&&end($events)['created_at']!==null,'deleted history and actor retained');
}
foreach([$admin,$boss] as $actor){
    $batch=createManualManagerTasks($pdo,$actor,array_replace($input,['assignee_ids'=>[6,4,3,3]]));
    manualCheck(count($batch['ids'])===3&&count(array_unique($batch['ids']))===3,'three distinct tasks, duplicate selection deduplicated');
    foreach($batch['ids'] as $id){$row=manualRow($pdo,$id);manualCheck($row['status']==='OPEN','independent initial status');}
    $first=$batch['ids'][0];$second=$batch['ids'][1];
    manualCheck(taskViewDetail($pdo,$manager,$first)!==null&&taskViewDetail($pdo,$manager,$second)===null,'detail ownership enforced');
    foreach(['description'=>'Hacked','due_date'=>'2030-01-01','due_at'=>'2030-01-01 00:00:00','assignee_id'=>4,'title'=>'Hacked'] as $key=>$value)
        manualReject(fn()=>updateManagerTask($pdo,$manager,$first,['version'=>1,$key=>$value]),DomainException::class);
    manualReject(fn()=>updateManagerTask($pdo,$manager,$second,['version'=>1,'status'=>'DONE']),DomainException::class);
    manualReject(fn()=>deleteManagerTask($pdo,$manager,$first,1),DomainException::class);
    manualReject(fn()=>updateManagerTask($pdo,$admin,$first,['version'=>1,'assignee_id'=>4]),DomainException::class);
    updateManagerTask($pdo,$manager,$first,['version'=>1,'status'=>'DONE']);
    manualCheck(manualRow($pdo,$first)['result']===''&&manualRow($pdo,$second)['status']==='OPEN','optional result, independent status');
    updateManagerTask($pdo,$manager,$first,['version'=>2,'status'=>'IN_PROGRESS']);
    updateManagerTask($pdo,$admin,$first,['version'=>3,'status'=>'CANCELLED']);
    manualCheck(manualRow($pdo,$first)['result']==='','optional cancellation reason');
    updateManagerTask($pdo,$manager,$first,['version'=>4,'status'=>'OPEN']);
    manualCheck(manualRow($pdo,$first)['status']==='OPEN','reopen cancelled task');
}
manualReject(fn()=>createManualManagerTasks($pdo,$manager,$input),DomainException::class);
foreach([[],[5],[1],[2],[999],['3']] as $ids)manualReject(fn()=>createManualManagerTasks($pdo,$admin,array_replace($input,['assignee_ids'=>$ids])),InvalidArgumentException::class);
foreach([['due_date'=>''],['due_date'=>'2026-02-30'],['description'=>'  '],['family'=>'INACTIVITY']] as $bad)manualReject(fn()=>createManualManagerTasks($pdo,$admin,array_replace($input,$bad)),InvalidArgumentException::class);
$scoped=taskViewList($pdo,$manager,['manager'=>'4']);foreach($scoped['items'] as $row)manualCheck((int)$row['assignee_id']===3,'list cannot escape own scope');
manualCheck($scoped['assignees']===[],'manager cannot enumerate assignees');
manualCheck(count(taskViewList($pdo,$admin,[])['items'])===6&&count(taskViewList($pdo,$boss,[])['items'])===6,'admin and supervisor see all undeleted tasks');
$counts=fn()=>[$pdo->query('SELECT COUNT(*) FROM manager_tasks')->fetchColumn(),$pdo->query('SELECT COUNT(*) FROM manager_task_events')->fetchColumn()];
$before=$counts();
// Failure after at least one task and its events were inserted rolls back both tables.
$pdo->exec("CREATE TRIGGER fail_second_event BEFORE INSERT ON manager_task_events WHEN NEW.event_type='CREATED' AND (SELECT assignee_id FROM manager_tasks WHERE id=NEW.task_id)=4 BEGIN SELECT RAISE(ABORT,'injected batch failure'); END");
manualReject(fn()=>createManualManagerTasks($pdo,$admin,array_replace($input,['assignee_ids'=>[3,4,6]])),PDOException::class);
manualCheck($before===$counts()&&!$pdo->inTransaction(),'full batch and event rollback');
$pdo->beginTransaction();manualReject(fn()=>createManualManagerTasks($pdo,$boss,array_replace($input,['assignee_ids'=>[3,4]])),PDOException::class);manualCheck($counts()===$before&&$pdo->inTransaction(),'nested batch savepoint rollback');$pdo->rollBack();
$pdo->exec('DROP TRIGGER fail_second_event');
manualCheck((int)$pdo->query('SELECT COUNT(*) FROM analytics_open_task_slots')->fetchColumn()===0,'manual creation and lifecycle never allocate analytic slots');
manualCheck((int)$pdo->query('SELECT used_tasks FROM analytics_task_budget')->fetchColumn()===0,'manual tasks do not consume analytics budget');
$clock=new DateTimeImmutable('2026-12-03 12:00:00',new DateTimeZone('Europe/Moscow'));
foreach(['OPEN','IN_PROGRESS','DONE','CANCELLED'] as $status){
    $active=in_array($status,['OPEN','IN_PROGRESS'],true);
    manualCheck(taskViewTiming(['status'=>$status,'due_at'=>'2026-12-02 20:59:59'],$clock)['due_label']===($active?'Просрочено':''),'overdue derived from open status');
    manualCheck(taskViewTiming(['status'=>$status,'due_at'=>'2026-12-03 20:59:59'],$clock)['due_label']===($active?'Сегодня':''),'today derived from open status');
}
$today=(new DateTimeImmutable('today',new DateTimeZone('Europe/Moscow')))->format('Y-m-d');
$todayBatch=createManualManagerTasks($pdo,$admin,array_replace($input,['due_date'=>$today]));
manualCheck(in_array($todayBatch['ids'][0],array_column(taskViewList($pdo,$admin,['due'=>'today'])['items'],'id'),true),'today filter uses Moscow calendar');
manualReject(fn()=>taskViewList($pdo,$admin,['due'=>'invalid']),InvalidArgumentException::class);
echo "manual_manager_tasks_test: PASS (roles, batch, ownership, edits, deletion, history, status reopening, optional results, rollback, dates, no analytics slots/budget)\n";
