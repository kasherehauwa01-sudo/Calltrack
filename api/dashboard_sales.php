<?php
declare(strict_types=1);
require_once __DIR__.'/sales_journal.php';
require_once __DIR__.'/dashboard_sales_filters.php';
try {
    $pdo=getPdo(); $user=requireWebUser($pdo);
    $input=($_SERVER['REQUEST_METHOD']??'GET')==='POST'?readJsonBody():$_GET;
    $year=filter_var($input['year']??'', FILTER_VALIDATE_INT);
    if(!$year||$year<2000||$year>2100)throw new InvalidArgumentException('Некорректный год');
    $managers=$input['managers']??[];
    if(is_string($managers))$managers=json_decode($managers,true);
    if(!is_array($managers)||count($managers)>500)throw new InvalidArgumentException('Некорректные менеджеры');
    foreach($managers as $manager)if(!is_string($manager)||mb_strlen($manager)>512)throw new InvalidArgumentException('Некорректный менеджер');
    $managers=array_values(array_unique(array_filter(array_map('strval',$managers))));
    $scope=webManagerScope($user);
    if($scope)$managers=in_array($scope['manager'],$managers,true)?[$scope['manager']]:[];
    $period=dashboardSalesPeriod($input);
    $managers=dashboardSalesManagers($managers,dashboardSalesManagerDirectory($pdo));
    $result=salesJournalRequest('POST','/api/integrations/calltrack/dashboard-sales',['year'=>$year,'managers'=>$managers]+$period);
    $count=$period?((int)substr($period['date_to'],0,4)-(int)substr($period['date_from'],0,4))*12+(int)substr($period['date_to'],5,2)-(int)substr($period['date_from'],5,2)+1:12;
    if($period&&(($result['date_from']??null)!==$period['date_from']||($result['date_to']??null)!==$period['date_to']))throw new RuntimeException('Для фильтра периода требуется обновление журнала продаж');
    if(!isset($result['items'])||!is_array($result['items'])||count($result['items'])!==$count)throw new RuntimeException('Некорректный ответ dashboard-sales');
    if(!isset($result['previous_items'],$result['year'],$result['previous_year'],$result['as_of']))throw new RuntimeException('Для сравнения лет требуется обновление backend журнала продаж');
    if(!is_array($result['previous_items'])||count($result['previous_items'])!==$count||(int)$result['year']!==$year||(int)$result['previous_year']!==$year-1)throw new RuntimeException('Некорректный ответ dashboard-sales');
    sendJson(['status'=>'success','items'=>$result['items'],'previous_items'=>$result['previous_items'],'year'=>$result['year'],'previous_year'=>$result['previous_year'],'as_of'=>$result['as_of']]+$period);
} catch(InvalidArgumentException $e) {
    sendJson(['status'=>'error','message'=>$e->getMessage()],400);
} catch(Throwable $e) {
    error_log('Dashboard sales unavailable: '.$e->getMessage());
    $message=in_array($e->getMessage(),['Sales Journal HTTP 404','Для фильтра периода требуется обновление журнала продаж','Для сравнения лет требуется обновление backend журнала продаж'],true)
        ?'Для диаграммы продаж требуется обновление backend журнала продаж'
        :'Продажи временно недоступны';
    sendJson(['status'=>'error','message'=>$message],503);
}
