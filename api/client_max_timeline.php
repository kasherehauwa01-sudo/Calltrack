<?php
declare(strict_types=1);
require_once __DIR__.'/max_message_history.php';

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') sendJson(['status'=>'error','message'=>'POST required'],405);
    $pdo = getPdo();
    $user = requireWebUser($pdo);
    $input = readJsonBody();
    foreach (['manager','from','to'] as $field) {
        if (!is_string($input[$field] ?? null) || trim($input[$field]) === '') {
            throw new InvalidArgumentException('Invalid timeline filter');
        }
    }
    sendJson(['status'=>'success','data'=>maxHistoryTimeline($pdo,$user,$input['manager'],$input['from'],$input['to'])]);
} catch (ClientCatalogAccessDenied $error) {
    sendJson(['status'=>'error','message'=>$error->getMessage()],403);
} catch (InvalidArgumentException $error) {
    sendJson(['status'=>'error','message'=>'Некорректный запрос истории MAX'],400);
} catch (Throwable $error) {
    sendJson(['status'=>'error','message'=>'История MAX временно недоступна'],503);
}
