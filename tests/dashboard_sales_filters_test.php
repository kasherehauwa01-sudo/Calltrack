<?php
declare(strict_types=1);
require_once __DIR__.'/../api/dashboard_sales_filters.php';
function verifySales(bool $ok,string $label): void {if(!$ok)throw new RuntimeException($label);}
$binding=static fn($label,$id,$name,$active=1)=>['designation'=>$label,'designation_key'=>clientManagerDesignationKey($label),'web_user_id'=>$id,'display_name'=>$name,'role'=>'manager','is_active'=>$active];
$directory=[['id'=>1,'display_name'=>'Alice Smith','clientsvr_bindings'=>[
    $binding('Alice',1,'Alice Smith'),$binding('Legacy A',1,'Alice Smith'),
    $binding('Bob',2,'Bob Jones'),$binding('Inactive',1,'Alice Smith',0),
    $binding('Alice Smith',2,'Bob Jones')]],['id'=>2,'display_name'=>'Bob Jones']];
$result=dashboardSalesManagers(['Smith Alice'],$directory);
verifySales(in_array('Alice',$result,true)&&in_array('Legacy A',$result,true),'selected manager aliases included');
verifySales(!in_array('Bob',$result,true)&&!in_array('Inactive',$result,true),'other/inactive aliases excluded');
verifySales(!in_array('Alice Smith',dashboardSalesManagers(['Alice Smith'],$directory),true),'explicit reassignment wins');
verifySales(dashboardSalesManagers([],$directory)===[],'empty selection stays empty');
// Reproduce the five saved user mappings, with the analytics rollout flag off.
putenv('CALLTRACK_MANAGER_BINDINGS_ENABLED=0');
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE web_users(id INTEGER PRIMARY KEY,display_name TEXT,role TEXT,is_active INTEGER)');
$pdo->exec("INSERT INTO web_users VALUES(1,'Пашута Марина Сергеевна','manager',1),(2,'Домнина Яна','manager',1),(3,'Селянкина Татьяна','manager',1)");
$pdo->exec('CREATE TABLE client_manager_bindings(designation TEXT,designation_key TEXT,web_user_id INTEGER)');
$save=$pdo->prepare('INSERT INTO client_manager_bindings VALUES(?,?,?)');
foreach(['Пашута - сети'=>1,'Пашута М.С.'=>1,'Пашута М.С. (Ростов)'=>1,'Селянкина Татьяна'=>3,'Шакулова Екатерина'=>2] as $label=>$id)$save->execute([$label,clientManagerDesignationKey($label),$id]);
$saved=dashboardSalesManagerDirectory($pdo);
verifySales(count($saved[0]['clientsvr_bindings'])===5,'load saved settings without analytics flag');
$marina=dashboardSalesManagers(['Пашута Марина Сергеевна'],$saved);
foreach(['Пашута - сети','Пашута М.С.','Пашута М.С. (Ростов)'] as $label)verifySales(in_array($label,$marina,true),'all Marina aliases');
$yana=dashboardSalesManagers(['Домнина Яна'],$saved);
verifySales(in_array('Шакулова Екатерина',$yana,true)&&!in_array('Пашута М.С.',$yana,true),'Yana uses saved designation only');
$withoutTatyana=dashboardSalesManagers(['Пашута Марина Сергеевна','Домнина Яна'],$saved);
verifySales(in_array('Шакулова Екатерина',$withoutTatyana,true)&&in_array('Пашута М.С.',$withoutTatyana,true)&&!in_array('Селянкина Татьяна',$withoutTatyana,true),'excluding Tatyana retains other managers');
$pdo->exec("UPDATE client_manager_bindings SET web_user_id=1 WHERE designation='Шакулова Екатерина'");
verifySales(!in_array('Шакулова Екатерина',dashboardSalesManagers(['Домнина Яна'],dashboardSalesManagerDirectory($pdo)),true),'changed settings take effect on next request');
putenv('CALLTRACK_MANAGER_BINDINGS_ENABLED');
verifySales(dashboardSalesPeriod([])===[],'all dates');
verifySales(dashboardSalesPeriod(['date_from'=>'2024-02-29','date_to'=>'2025-01-03'])['date_from']==='2024-02-29','cross-year/leap range');
foreach([['date_from'=>'2026-02-30','date_to'=>'2026-03-01'],['date_from'=>'2026-01-01'],['date_from'=>'2026-02-02','date_to'=>'2026-01-01']] as $bad){
    try{dashboardSalesPeriod($bad);throw new RuntimeException('invalid range accepted');}catch(InvalidArgumentException $expected){}
}
echo "dashboard_sales_filters_test: PASS\n";
