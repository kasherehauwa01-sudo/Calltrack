<?php
declare(strict_types=1);
require_once __DIR__.'/config.php';
require_once __DIR__.'/analytics_integration.php';
require_once __DIR__.'/manager_tasks_view.php';
require_once __DIR__.'/manager_tasks_clients.php';
try{
    $pdo=getPdo();$method=$_SERVER['REQUEST_METHOD'];
    // Reading tasks does not need telemetry schema initialization on every poll.
    $user=requireWebUser($pdo,true,$method!=='GET');
    if($method==='GET'){
        // Authentication is complete; do not serialize other requests from this browser.
        if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
        $id=(string)($_GET['id']??'');
        if($id!==''){
            $detail=taskViewDetail($pdo,$user,$id);
            if(!$detail)sendJson(['status'=>'error','message'=>'Задача недоступна'],404);
            sendJson($detail);
        }
        sendJson(taskViewList($pdo,$user,$_GET));
    }
    if($method==='POST'){
        $body=readJsonBody();
        if(array_key_exists('assignee_ids',$body))sendJson(createManualManagerTasks($pdo,$user,$body),201);
        if($user['role']!=='admin')throw new DomainException('Создание доступно администратору');
        $clientId=taskText($body['client_id']??null,255);
        $client=analyticsDirectoryRecords([$clientId])[$clientId]??null;
        if(!$client||in_array($client['status'],['archived','Архивный'],true))throw new InvalidArgumentException('Клиент ClientsVR не найден или недоступен');
        // Browser cannot supply an automation grant, signal ID, namespace or evidence.
        $created=createManagerTask($pdo,$user,$body);
        sendJson(['status'=>'success','id'=>$created['task']['id'],'existing'=>$created['existing']],$created['existing']?200:201);
    }
    if($method==='PATCH'){
        $body=readJsonBody();$id=taskText($body['id']??null,36);sendJson(updateManagerTask($pdo,$user,$id,$body));
    }
    if($method==='DELETE'){
        $body=readJsonBody();$id=taskText($body['id']??null,36);sendJson(deleteManagerTask($pdo,$user,$id,$body['version']??null));
    }
    sendJson(['status'=>'error','message'=>'Метод не разрешён'],405);
}catch(TaskConflict $e){sendJson(['status'=>'error','message'=>$e->getMessage()],409);
}catch(DomainException $e){sendJson(['status'=>'error','message'=>$e->getMessage()],403);
}catch(InvalidArgumentException $e){sendJson(['status'=>'error','message'=>$e->getMessage()],422);
}catch(Throwable $e){error_log('manager_tasks: '.get_class($e));sendJson(['status'=>'error','message'=>'Задачи недоступны. Проверьте миграцию модуля.'],503);}
