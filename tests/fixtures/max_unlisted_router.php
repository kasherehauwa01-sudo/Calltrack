<?php
if(getenv('CALLTRACK_TEST_FIXTURES')!=='1'||getenv('CALLTRACK_DB_NAME')!=='calltrack_max_history_test'){http_response_code(404);exit;}
$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
if(preg_match('~^/vr/calltrack/api/([a-z_]+\\.php)$~D',$path,$m)&&in_array($m[1],['web_auth_api.php','client_max_timeline.php','client_max_history.php','get_calls.php','client_purchases.php'],true)){
 require __DIR__.'/../../api/'.$m[1];return;
}
http_response_code(404);
