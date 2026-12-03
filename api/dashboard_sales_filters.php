<?php
declare(strict_types=1);
require_once __DIR__.'/client_catalog.php';
require_once __DIR__.'/manager_bindings_service.php';

/** Read the same saved bindings as the user editor, independently of analytics rollout flags. */
function dashboardSalesManagerDirectory(PDO $pdo): array
{
    $managers=$pdo->query("SELECT id,display_name FROM web_users WHERE role='manager' AND is_active=1 ORDER BY display_name,id")->fetchAll(PDO::FETCH_ASSOC);
    $bindings=managerBindingRows($pdo);
    if($managers)$managers[0]['clientsvr_bindings']=$bindings;
    return $managers;
}

/** Use the same explicit ownership rules as the Clients catalogue. */
function dashboardSalesManagers(array $selected,array $directory): array
{
    $keys=array_fill_keys(array_map('managerNameKey',$selected),true);
    $ownerIndex=clientCatalogOwnerIndex($directory);
    $labels=$selected;
    $explicitKeys=[];
    foreach($directory[0]['clientsvr_bindings']??[] as $binding){
        $labels[]=(string)$binding['designation'];
        $key=managerNameKey((string)$binding['designation']);
        $owner=(($binding['role']??'')==='manager'&&(int)($binding['is_active']??0)===1)?managerNameKey((string)$binding['display_name']):null;
        // The upstream normalizes word order, so conflicting equivalent labels
        // cannot safely be sent as independent aliases.
        if(array_key_exists($key,$explicitKeys)&&$explicitKeys[$key]!==$owner)$explicitKeys[$key]=null;
        else $explicitKeys[$key]=$owner;
    }
    $result=[];
    foreach(array_unique($labels) as $label){
        $key=managerNameKey($label);
        if(array_key_exists($key,$explicitKeys)){
            if($explicitKeys[$key]!==null&&isset($keys[$explicitKeys[$key]]))$result[]=$label;
            continue;
        }
        $owner=clientCatalogOwner(['manager'=>$label],$directory,$ownerIndex);
        $explicit=array_key_exists(clientManagerDesignationKey($label),$ownerIndex['__explicit_bindings']);
        if($owner ? isset($keys[managerNameKey($owner['display_name'])]) : (!$explicit&&isset($keys[managerNameKey($label)])))$result[]=$label;
    }
    return array_values($result);
}

function dashboardSalesPeriod(array $input): array
{
    $from=$input['date_from']??null;$to=$input['date_to']??null;
    if($from===null&&$to===null)return [];
    foreach([$from,$to] as $value){
        if(!is_string($value)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$value))throw new InvalidArgumentException('Укажите начало и конец периода');
        $date=DateTimeImmutable::createFromFormat('!Y-m-d',$value);
        if(!$date||$date->format('Y-m-d')!==$value)throw new InvalidArgumentException('Некорректная дата');
    }
    if($from>$to||$from<'2000-01-01'||$to>'2100-12-31')throw new InvalidArgumentException('Некорректный период');
    return ['date_from'=>$from,'date_to'=>$to];
}
