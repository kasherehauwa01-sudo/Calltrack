<?php
declare(strict_types=1);

function taskViewTiming(array $task,?DateTimeImmutable $now=null): array {
    $zone=new DateTimeZone('Europe/Moscow');$now=($now??new DateTimeImmutable('now',$zone))->setTimezone($zone);
    $date=empty($task['due_at'])?null:(new DateTimeImmutable($task['due_at'],new DateTimeZone('UTC')))->setTimezone($zone)->format('Y-m-d');
    $active=in_array($task['status'],['OPEN','IN_PROGRESS'],true);
    $label=$active&&$date?($date<$now->format('Y-m-d')?'Просрочено':($date===$now->format('Y-m-d')?'Сегодня':'')):'';
    return ['due_date'=>$date,'due_label'=>$label];
}
function taskViewDetail(PDO $pdo,array $user,string $id): ?array {
    $q=$pdo->prepare('SELECT t.*,u.display_name AS assignee_name,c.display_name AS creator_name FROM manager_tasks t JOIN web_users u ON u.id=t.assignee_id LEFT JOIN web_users c ON c.id=t.created_by WHERE t.id=?');$q->execute([$id]);$task=$q->fetch(PDO::FETCH_ASSOC);
    if(!$task||!taskCanRead($user,$task))return null;
    $q=$pdo->prepare('SELECT e.id,e.actor_id,e.event_type,e.data_json,e.created_at,u.display_name AS actor_name FROM manager_task_events e LEFT JOIN web_users u ON u.id=e.actor_id WHERE e.task_id=? ORDER BY e.id DESC LIMIT 100');$q->execute([$id]);
    $clients=empty($task['client_id'])?[]:taskViewClients([(string)$task['client_id']]);
    $client=empty($task['client_id'])?null:($clients[(string)$task['client_id']]??null);
    return ['status'=>'success','task'=>taskEvidenceForViewer(array_replace($task,['description'=>taskViewDescription($task)],taskViewTiming($task)),$user),'history'=>$q->fetchAll(PDO::FETCH_ASSOC),'client'=>$client?['id'=>$task['client_id'],'name'=>$client['name']]:null,'role'=>$user['role']];
}

function taskViewSignal(array $task): array {
    $e = json_decode((string)($task['evidence_json'] ?? ''), true);
    return is_array($e['signal'] ?? null) ? $e['signal'] : [];
}
function taskViewType(array $task): array {
    $signal = taskViewSignal($task);
    $key = (string)($signal['signal_type'] ?? $task['family'] ?? 'MANUAL');
    $labels = ['CHURN_RISK'=>'Риск ухода клиента', 'PURCHASE_OVERDUE'=>'Просрочена ожидаемая покупка', 'INACTIVITY'=>'Отсутствие покупок', 'MANUAL'=>'Общая'];
    return ['key'=>$key, 'label'=>$labels[$key] ?? $key];
}
function taskViewDescription(array $task): string {
    $signal = taskViewSignal($task);
    if (empty($signal['last_purchase'])) return (string)($task['description'] ?? '');
    $metrics = $signal['metrics'] ?? [];
    $interval = $metrics['median_interval'] ?? null;
    $gap = $metrics['days_without_purchase'] ?? null;
    $frequency = is_numeric($interval) && (float)$interval > 0 ? 'каждые '.$interval.' дней' : 'не определена';
    return 'Частота покупок: '.$frequency.'. Последняя покупка: '.$signal['last_purchase'].'. Без покупок: '.(is_numeric($gap) ? $gap.' дн.' : 'неизвестно.').' Связаться с клиентом, выяснить причину отсутствия заказов и зафиксировать результат.';
}
/** Scope is applied before counts, types, manager filtering and pagination. */
function taskViewScope(array $user): array {
    if (($user['role'] ?? '') === 'manager') return ['t.assignee_id=?', [(int)$user['id']]];
    if (in_array($user['role'] ?? '', ['admin','supervisor'], true)) return ['1=1', []];
    throw new DomainException('Недостаточно прав');
}
function taskViewList(PDO $pdo, array $user, array $input): array {
    [$scope,$params] = taskViewScope($user);
    $scope .= ' AND t.deleted_at IS NULL';
    $q=$pdo->prepare("SELECT COUNT(*) FROM manager_tasks t WHERE $scope AND t.status IN ('OPEN','IN_PROGRESS')");
    $q->execute($params); $count=(int)$q->fetchColumn();
    if (($input['count_only'] ?? '') === '1') return ['status'=>'success','unfinished_count'=>$count];
    $manager = (string)($input['manager'] ?? '');
    if ($manager !== '' && $user['role'] !== 'manager') {
        if (!ctype_digit($manager) || (int)$manager < 1) throw new InvalidArgumentException('Некорректный менеджер');
        $scope.=' AND t.assignee_id=?'; $params[]=(int)$manager;
    }
    $mode=(string)($input['completed'] ?? '0');
    if (!in_array($mode,['0','1'],true)) throw new InvalidArgumentException('Некорректный фильтр');
    $status=(string)($input['status'] ?? '');
    if (!in_array($status,['','OPEN','IN_PROGRESS','CANCELLED','DONE'],true)) throw new InvalidArgumentException('Некорректный статус');
    $scope .= $mode==='1' ? " AND t.status='DONE'" : " AND t.status<>'DONE'";
    if ($status !== '') {$scope.=' AND t.status=?';$params[]=$status;}
    $due=(string)($input['due']??'');
    if(!in_array($due,['','overdue','today','upcoming','none'],true))throw new InvalidArgumentException('Некорректный фильтр срока');
    $today=new DateTimeImmutable('today',new DateTimeZone('Europe/Moscow'));
    $start=$today->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    $end=$today->modify('+1 day')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    if($due==='none')$scope.=' AND t.due_at IS NULL';
    elseif($due!==''){
        $scope.=" AND t.status IN ('OPEN','IN_PROGRESS')";
        if($due==='overdue'){$scope.=' AND t.due_at<?';$params[]=$start;}
        elseif($due==='today'){$scope.=' AND t.due_at>=? AND t.due_at<?';array_push($params,$start,$end);}
        else{$scope.=' AND t.due_at>=?';$params[]=$end;}
    }
    // Only the page crosses the DB/PHP boundary; evidence bundles stay in the DB.
    $typeSql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
        ? "CASE WHEN json_valid(t.evidence_json) THEN CASE WHEN json_type(t.evidence_json,'$.signal.signal_type')='text' THEN json_extract(t.evidence_json,'$.signal.signal_type') END END"
        : "CASE WHEN JSON_VALID(t.evidence_json) THEN CASE WHEN JSON_TYPE(JSON_EXTRACT(t.evidence_json,'$.signal.signal_type'))='STRING' THEN JSON_UNQUOTE(JSON_EXTRACT(t.evidence_json,'$.signal.signal_type')) END END";
    $typeSql="COALESCE(($typeSql),t.family,'MANUAL')";
    $from=" FROM manager_tasks t JOIN web_users u ON u.id=t.assignee_id LEFT JOIN web_users c ON c.id=t.created_by WHERE $scope";
    $q=$pdo->prepare("SELECT DISTINCT $typeSql AS type_key".$from);
    $q->execute($params);$types=[];
    while($key=$q->fetch(PDO::FETCH_ASSOC)) {
        $tag=taskViewType(['family'=>$key['type_key']]);$types[$tag['key']]=$tag;
    }
    $after=(string)($input['after'] ?? '');$type=(string)($input['type'] ?? '');
    if($type!==''){$from.=" AND $typeSql=?";$params[]=$type;}
    if($after!==''){
        $cursor=json_decode((string)base64_decode($after,true),true);
        if(!is_array($cursor)||count($cursor)!==2||!is_string($cursor[0]??null)||!is_string($cursor[1]??null)
            ||!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',$cursor[0]))throw new InvalidArgumentException('Обновите список задач: некорректный курсор');
        $from.=' AND (t.created_at<? OR (t.created_at=? AND t.id<?))';
        array_push($params,$cursor[0],$cursor[0],$cursor[1]);
    }
    $q=$pdo->prepare("SELECT t.id,t.created_at,t.created_by,c.display_name AS creator_name,t.client_id,t.title,t.assignee_id,t.status,t.priority,t.due_at,t.version,t.family,$typeSql AS type_key,u.display_name AS assignee_name".$from.' ORDER BY t.created_at DESC,t.id DESC LIMIT 51');
    $q->execute($params);$items=$q->fetchAll(PDO::FETCH_ASSOC);
    $more=count($items)>50;$items=array_slice($items,0,50);
    foreach($items as &$row){$row['task_type']=taskViewType(['family'=>$row['type_key']]);$row+=taskViewTiming($row);unset($row['type_key']);}unset($row);
    $clients=taskViewClients(array_values(array_filter(array_unique(array_column($items,'client_id')),static fn($id)=>$id!==null&&$id!=='')));
    foreach($items as &$row)$row['client_name']=$clients[(string)$row['client_id']]['name'] ?? (string)$row['client_id'];
    unset($row);ksort($types);
    $assignees=$user['role']==='manager'?[]:$pdo->query("SELECT id,display_name,is_active FROM web_users WHERE role='manager' ORDER BY display_name,id")->fetchAll(PDO::FETCH_ASSOC);
    return ['status'=>'success','items'=>$items,'types'=>array_values($types),'unfinished_count'=>$count,'next_after'=>$more?base64_encode(json_encode([end($items)['created_at'],end($items)['id']],JSON_THROW_ON_ERROR)):null,'role'=>$user['role'],'assignees'=>$assignees];
}
