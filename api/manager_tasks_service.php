<?php
declare(strict_types=1);
require_once __DIR__.'/web_auth.php';
class TaskConflict extends RuntimeException {}
require_once __DIR__.'/analytics_budget_service.php';
function taskUuid(): string { $h=bin2hex(random_bytes(16));return substr($h,0,8).'-'.substr($h,8,4).'-4'.substr($h,13,3).'-'.dechex((hexdec($h[16])&3)|8).substr($h,17,3).'-'.substr($h,20); }
function taskSlot(string $clientId,string $family): string { return hash('sha256',json_encode(['clientsvr',$clientId,$family],JSON_THROW_ON_ERROR)); }
function taskCanRead(array $actor,array $task): bool { return empty($task['deleted_at']) && (in_array($actor['role']??'',['admin','supervisor'],true)||(($actor['role']??'')==='manager'&&(int)$task['assignee_id']===(int)$actor['id'])); }
function taskEvidenceForViewer(array $task,array $actor):array {
    if(($actor['role']??'')==='admin'||empty($task['evidence_json']))return $task;
    $e=json_decode($task['evidence_json'],true,64,JSON_THROW_ON_ERROR);$signal=$e['signal']??[];
    // Proof bundles include assignments to other managers; only admins audit them.
    $safe=array_intersect_key($signal,array_flip(['source','signal_id','revision','signal_type','family','status','subject','assignment','score','confidence','last_purchase','as_of','calculated_at','metrics','provenance','matching']));
    $task['evidence_json']=json_encode(['signal'=>$safe],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);return $task;
}
function taskIsManual(array $task): bool { return ($task['family']??'')==='MANUAL'&&empty($task['source_signal_key']); }
function taskCanManage(array $actor): bool { return in_array($actor['role']??'',['admin','supervisor'],true); }
function taskAssertWrite(array $actor,array $task): void { if(!taskCanRead($actor,$task)||(($actor['role']??'')==='supervisor'&&!taskIsManual($task)))throw new DomainException('Недостаточно прав'); }
function taskEvent(PDO $pdo,string $id,?int $actor,string $type,array $data): void { $pdo->prepare('INSERT INTO manager_task_events(task_id,actor_id,event_type,data_json) VALUES(?,?,?,?)')->execute([$id,$actor,$type,json_encode($data,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]); }
function taskAssignee(PDO $pdo,int $id): void {
    $s=$pdo->prepare("SELECT id FROM web_users WHERE id=? AND role='manager' AND is_active=1".($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));$s->execute([$id]);
    if(!$s->fetchColumn())throw new InvalidArgumentException('Назначение возможно только активному менеджеру');
}
function taskText(mixed $value,int $max,bool $required=true): string {
    if(!is_string($value))throw new InvalidArgumentException('Ожидается текст');$value=trim($value);
    if(($required&&$value==='')||mb_strlen($value)>$max)throw new InvalidArgumentException('Некорректная длина текста');return $value;
}
function taskDue(mixed $value): ?string {
    if($value===null||$value==='')return null;
    if(!is_string($value))throw new InvalidArgumentException('Некорректный срок');
    $d=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$value,new DateTimeZone('UTC'));
    if(!$d||$d->format('Y-m-d H:i:s')!==$value)throw new InvalidArgumentException('Срок должен быть UTC YYYY-MM-DD HH:MM:SS');return $value;
}
/** Calendar deadlines end at 23:59:59 Moscow time; storage remains UTC. */
function taskCalendarDue(mixed $value): string {
    if(!is_string($value))throw new InvalidArgumentException('Укажите дату выполнения');
    $date=DateTimeImmutable::createFromFormat('!Y-m-d',$value,new DateTimeZone('Europe/Moscow'));
    if(!$date||$date->format('Y-m-d')!==$value||(int)$date->format('Y')<1000)throw new InvalidArgumentException('Некорректная дата выполнения');
    return $date->setTime(23,59,59)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}
/** One existing task per assignee, one transaction and a shared audit batch reference. */
function createManualManagerTasks(PDO $pdo,array $actor,array $input): array {
    if(!taskCanManage($actor))throw new DomainException('Создание доступно администратору и руководителю');
    $ids=$input['assignee_ids']??null;
    if(!is_array($ids)||!array_is_list($ids)||!$ids||count($ids)>100)throw new InvalidArgumentException('Выберите от 1 до 100 менеджеров');
    foreach($ids as $id)if(!is_int($id)||$id<1)throw new InvalidArgumentException('Некорректный менеджер');
    $ids=array_values(array_unique($ids));sort($ids,SORT_NUMERIC);
    $text=taskText($input['description']??null,10000);$due=taskCalendarDue($input['due_date']??null);
    foreach(['client_id','family','source_signal_key','evidence_json','status','created_by','assignee_id','priority','title'] as $field)
        if(array_key_exists($field,$input))throw new InvalidArgumentException('Недопустимое поле: '.$field);
    $batch=taskUuid();$own=!$pdo->inTransaction();if($own)$pdo->beginTransaction();else $pdo->exec('SAVEPOINT manual_task_batch');
    try{
        foreach($ids as $id)taskAssignee($pdo,$id);
        $tasks=[];
        foreach($ids as $id){
            $created=createManagerTask($pdo,$actor,['assignee_id'=>$id,'title'=>mb_substr($text,0,255),'description'=>$text,'due_at'=>$due,'family'=>'MANUAL']);
            $tasks[]=$created['task']['id'];
            taskEvent($pdo,$created['task']['id'],(int)$actor['id'],'BATCH_CREATED',['batch_id'=>$batch]);
        }
        if($own)$pdo->commit();else $pdo->exec('RELEASE SAVEPOINT manual_task_batch');
        return ['status'=>'success','ids'=>$tasks,'batch_id'=>$batch];
    }catch(Throwable $e){if($own&&$pdo->inTransaction())$pdo->rollBack();elseif(!$own){$pdo->exec('ROLLBACK TO SAVEPOINT manual_task_batch');$pdo->exec('RELEASE SAVEPOINT manual_task_batch');}throw $e;}
}
function automaticTaskSlot(string $client,string $family,?array $automatic):string {
 $m=$automatic['evidence']['signal']['matching']??null;
 if(is_array($m)&&($m['status']??null)==='PRELIMINARY_MATCH'){if(!preg_match('/^[a-f0-9]{64}$/D',(string)($m['group_key']??'')))throw new DomainException('Invalid matching group');return hash('sha256',json_encode(['clientsvr-group',$m['group_key'],$family],JSON_THROW_ON_ERROR));}
 return taskSlot($client,$family);
}
function findOpenTaskInSlot(PDO $pdo,string $slot): ?array {
    $s=$pdo->prepare('SELECT t.* FROM analytics_open_task_slots s JOIN manager_tasks t ON t.id=s.task_id WHERE s.slot_key=? OR s.reopened_slot_key=? ORDER BY t.created_at,t.id LIMIT 1');
    $s->execute([$slot,$slot]);
    return $s->fetch(PDO::FETCH_ASSOC)?:null;
}
function findAutomaticManagerTask(PDO $pdo,string $client,array $automatic):?array {
    $s=$pdo->prepare('SELECT * FROM manager_tasks WHERE source_signal_key=?');$s->execute([$automatic['signal_key']]);if($found=$s->fetch(PDO::FETCH_ASSOC))return $found;
    $anchor=$automatic['evidence']['signal']['last_purchase']??null;
    if(!is_string($anchor)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$anchor))throw new DomainException('Purchase episode anchor required');
    $peers=$automatic['evidence']['identity_peer_ids']??[];
    if(!is_array($peers)||count($peers)>1000||array_filter($peers,fn($v)=>!is_string($v)))throw new DomainException('Reviewed identity peers invalid');
    $ids=array_values(array_unique(array_merge([$client],$peers)));
    $s=$pdo->prepare('SELECT * FROM manager_tasks WHERE client_namespace=\'clientsvr\' AND client_id IN ('.implode(',',array_fill(0,count($ids),'?')).') AND family=\'INACTIVITY\' AND source_signal_key IS NOT NULL ORDER BY created_at DESC LIMIT 1001');$s->execute($ids);$history=$s->fetchAll(PDO::FETCH_ASSOC);
    if(count($history)>1000)throw new DomainException('Historical task review bound exceeded');
    foreach($history as $prior){$e=json_decode((string)$prior['evidence_json'],true,64,JSON_THROW_ON_ERROR);$previousAnchor=$e['signal']['last_purchase']??null;
        if(!is_string($previousAnchor))throw new DomainException('Historical automatic task lacks episode evidence');
        if($previousAnchor===$anchor){return $prior;}}
    return findOpenTaskInSlot($pdo,automaticTaskSlot($client,'INACTIVITY',$automatic));
}

/** Automatic caller supplies trusted gate result; API cannot set source/evidence. */
function createManagerTask(PDO $pdo,array $actor,array $input,?array $automatic=null): array {
    if($automatic===null&&!taskCanManage($actor))throw new DomainException('Создание и назначение задач доступно администратору и руководителю');
    $client=isset($input['client_id'])?taskText($input['client_id'],255):null;$title=taskText($input['title']??null,255);$description=taskText($input['description']??'',10000,false);
    $priority=$input['priority']??'NORMAL';if(!in_array($priority,['LOW','NORMAL','HIGH','URGENT'],true))throw new InvalidArgumentException('Некорректный приоритет');
    $family=$input['family']??'MANUAL';if(!in_array($family,['MANUAL','INACTIVITY'],true))throw new InvalidArgumentException('Некорректная категория');
    if($automatic!==null&&$family!=='INACTIVITY')throw new DomainException('Automatic tasks require INACTIVITY category');
    if(($automatic!==null||$family!=='MANUAL')&&$client===null)throw new InvalidArgumentException('Укажите клиента');
    if($automatic===null&&($actor['role']??'')==='supervisor'&&$family!=='MANUAL')throw new DomainException('Руководитель создаёт только ручные задачи');
    $due=taskDue($input['due_at']??null);$assignee=$input['assignee_id']??null;if(!is_int($assignee)||$assignee<=0)throw new InvalidArgumentException('Укажите менеджера');
    if($automatic!==null&&(($automatic['allowed']??false)!==true||empty($automatic['signal_key'])))throw new DomainException('Автоматизация не разрешена');
    $own=!$pdo->inTransaction();if($own)$pdo->beginTransaction();
    try {
        if($automatic!==null){
            // Defense in depth: a direct internal caller cannot bypass persisted revocation.
            require_once __DIR__.'/analytics_task_policy.php';
            $policy=analyticsTaskPolicyGateConfig(analyticsTaskPolicy($pdo,true));
            $signal=$automatic['evidence']['signal']??[];
            if(($policy['policy_approved']??false)!==true||!in_array('CHURN_RISK',$policy['enabled_types'],true)
                ||($signal['signal_type']??null)!=='CHURN_RISK'||($signal['mode']??null)!=='AUTOMATION_APPROVED'
                ||($signal['automation_allowed']??false)!==true||($signal['status']??null)!=='ACTIVE'
                ||($signal['subject']['kind']??null)!=='external_id'||($signal['subject']['key']??null)!==$client
                ||($signal['assignment']['client_id']??null)!==$client||($signal['assignment']['manager_id']??null)!==$assignee){
                throw new DomainException('Persisted CHURN policy and approved assignment required');
            }
        }
        taskAssignee($pdo,$assignee);
        if($automatic!==null&&($existing=findAutomaticManagerTask($pdo,$client,$automatic))){if($own)$pdo->commit();return ['task'=>$existing,'existing'=>true];}
        if($family==='INACTIVITY'&&($existing=findOpenTaskInSlot($pdo,automaticTaskSlot($client,$family,$automatic)))){
            if($own)$pdo->commit();return ['task'=>$existing,'existing'=>true];
        }
        if($automatic!==null){
            $createdAt=new DateTimeImmutable('now',new DateTimeZone('UTC'));
            if(isset($signal['permanent_policy'])){
                require_once __DIR__.'/analytics_permanent.php';
                analyticsPermanentBudget($pdo,$signal,true,$automatic['evidence']['identity_peer_ids']??[]);
            }else{
            require_once __DIR__.'/analytics_manager_pilot_budget.php';
            assertAnalyticsManagerPilotBudget($pdo, $assignee);
            reserveAnalyticsBudget($pdo);
            analyticsDailyBudgetPolicy($pdo);
            $createdAt=new DateTimeImmutable('now',new DateTimeZone('UTC'));
            reserveAnalyticsDailyBudget($pdo,$createdAt,$automatic['signal_key']);
            }
            if(($signal['generator_version']??null)==='inactivity/aviator-churn-pilot/1'){
                if(($policy['due_days_by_type']['CHURN_RISK']??null)!==3)throw new DomainException('Pilot requires three calendar days');
                $due=analyticsPilotDue($createdAt,3);
            }
        }
        $id=taskUuid();$evidence=$automatic?json_encode($automatic['evidence'],JSON_THROW_ON_ERROR):null;
        $pdo->prepare('INSERT INTO manager_tasks(id,client_id,assignee_id,title,description,priority,due_at,result,family,source_signal_key,evidence_json,created_by,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$id,$client,$assignee,$title,$description,$priority,$due,'',$family,$automatic['signal_key']??null,$evidence,$automatic?null:(int)$actor['id'],isset($createdAt)?$createdAt->format('Y-m-d H:i:s'):gmdate('Y-m-d H:i:s')]);
        if($family==='INACTIVITY')$pdo->prepare('INSERT INTO analytics_open_task_slots(slot_key,task_id) VALUES(?,?)')->execute([automaticTaskSlot($client,$family,$automatic),$id]);
        taskEvent($pdo,$id,$automatic?null:(int)$actor['id'],'CREATED',['assignee_id'=>$assignee,'priority'=>$priority,'source'=>$automatic?'ANALYTICS':'MANUAL']);
        $s=$pdo->prepare('SELECT * FROM manager_tasks WHERE id=?');$s->execute([$id]);$task=$s->fetch(PDO::FETCH_ASSOC);
        if($own)$pdo->commit();return ['task'=>$task,'existing'=>false];
    } catch(Throwable $e){if($own&&$pdo->inTransaction())$pdo->rollBack();throw $e;}
}
function updateManagerTask(PDO $pdo,array $actor,string $id,array $input): array {
    $pdo->beginTransaction();
    try{
        $s=$pdo->prepare('SELECT * FROM manager_tasks WHERE id=?'.($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));$s->execute([$id]);$task=$s->fetch(PDO::FETCH_ASSOC);
        if(!$task||!taskCanRead($actor,$task))throw new DomainException('Задача недоступна');taskAssertWrite($actor,$task);
        if(!is_int($input['version']??null)||(int)$task['version']!==$input['version'])throw new TaskConflict('Задача изменилась. Обновите карточку.');
        $manual=taskIsManual($task);
        foreach(['assignee_id','client_id','family','source_signal_key','evidence_json','created_by','title'] as $field)
            if(array_key_exists($field,$input))throw new DomainException('Поле задачи изменять нельзя: '.$field);
        if(array_key_exists('description',$input)&&(!$manual||!taskCanManage($actor)))throw new DomainException('Текст ручной задачи меняет администратор или руководитель');
        if($actor['role']==='supervisor'&&(array_key_exists('status',$input)||array_key_exists('result',$input)||array_key_exists('priority',$input)))throw new DomainException('Руководитель может менять только текст и срок ручной задачи');
        if(array_key_exists('due_date',$input)&&(!$manual||!taskCanManage($actor)))throw new DomainException('Срок ручной задачи меняет администратор или руководитель');
        $status=$input['status']??$task['status'];
        if(!in_array($status,['OPEN','IN_PROGRESS','DONE','CANCELLED'],true))throw new InvalidArgumentException('Некорректный статус');
        if($status==='CANCELLED'&&$task['status']!=='CANCELLED'&&$actor['role']!=='admin')throw new DomainException('Отмена доступна администратору');
        $result=taskText($input['result']??$task['result'],10000,false);
        $assignee=(int)$task['assignee_id'];$priority=$task['priority'];$due=$task['due_at'];
        if($actor['role']!=='admin'&&(array_key_exists('priority',$input)||(array_key_exists('due_at',$input)&&!($manual&&taskCanManage($actor)))))throw new DomainException('Срок и приоритет меняет администратор');
        if($actor['role']==='admin'){
            $priority=$input['priority']??$priority;if(!in_array($priority,['LOW','NORMAL','HIGH','URGENT'],true))throw new InvalidArgumentException('Некорректный приоритет');
            $due=array_key_exists('due_at',$input)?taskDue($input['due_at']):$due;
        }
        if($manual&&taskCanManage($actor)){
            if(array_key_exists('due_at',$input)){$due=taskDue($input['due_at']);if($due===null)throw new InvalidArgumentException('Укажите срок выполнения');}
            if(array_key_exists('due_date',$input))$due=taskCalendarDue($input['due_date']);
        }
        $description=array_key_exists('description',$input)?taskText($input['description'],10000):$task['description'];
        $title=array_key_exists('description',$input)?mb_substr($description,0,255):$task['title'];
        $s=$pdo->prepare('UPDATE manager_tasks SET status=?,result=?,priority=?,due_at=?,description=?,title=?,version=version+1,updated_at=CURRENT_TIMESTAMP WHERE id=? AND version=?');$s->execute([$status,$result,$priority,$due,$description,$title,$id,$input['version']]);if($s->rowCount()!==1)throw new TaskConflict('Задача изменилась');
        if(in_array($status,['DONE','CANCELLED'],true))$pdo->prepare('DELETE FROM analytics_open_task_slots WHERE task_id=?')->execute([$id]);
        elseif($task['family']==='INACTIVITY'&&in_array($task['status'],['DONE','CANCELLED'],true)){
            $evidence=json_decode($task['evidence_json']??'null',true,64,JSON_THROW_ON_ERROR);
            $slot=automaticTaskSlot($task['client_id'],$task['family'],['evidence'=>$evidence]);
            // Reopening is allowed even when another task now occupies the original slot.
            $key=hash('sha256','reopened-task:'.$id);
            $pdo->prepare('INSERT INTO analytics_open_task_slots(slot_key,task_id,reopened_slot_key) VALUES(?,?,?)')->execute([$key,$id,$slot]);
        }
        $changes=['from_status'=>$task['status'],'to_status'=>$status,'old_assignee'=>(int)$task['assignee_id'],'assignee_id'=>$assignee,'priority'=>$priority,'due_at'=>$due,'result'=>$result];
        if($due!==$task['due_at'])$changes['old_due_at']=$task['due_at'];
        if($description!==$task['description']){$changes['old_description']=$task['description'];$changes['description']=$description;}
        taskEvent($pdo,$id,(int)$actor['id'],'UPDATED',$changes);
        $pdo->commit();return ['status'=>'success'];
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}

function deleteManagerTask(PDO $pdo,array $actor,string $id,mixed $version): array {
    if(!in_array($actor['role']??'',['admin','supervisor'],true))throw new DomainException('Недостаточно прав');
    if(!is_int($version)||$version<1)throw new InvalidArgumentException('Некорректная версия задачи');

    $pdo->beginTransaction();
    try{
        $s=$pdo->prepare('UPDATE manager_tasks SET deleted_at=CURRENT_TIMESTAMP,version=version+1,updated_at=CURRENT_TIMESTAMP WHERE id=? AND version=? AND deleted_at IS NULL');
        $s->execute([$id,$version]);
        if($s->rowCount()!==1)throw new TaskConflict('Задача была изменена или удалена. Обновите список задач.');
        $pdo->prepare('DELETE FROM analytics_open_task_slots WHERE task_id=?')->execute([$id]);
        taskEvent($pdo,$id,(int)$actor['id'],'DELETED',[]);
        $pdo->commit();
        return ['status'=>'success'];
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
