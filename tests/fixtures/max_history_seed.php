<?php
// Local integration fixture only. Refuse any database other than the explicitly isolated one.
if(getenv('CALLTRACK_TEST_FIXTURES')!=='1')exit("Fixture disabled\n");
if(getenv('CALLTRACK_DB_NAME')!=='calltrack_max_history_test')throw new RuntimeException('Isolated DB required');
$pdo=new PDO('mysql:host='.getenv('CALLTRACK_DB_HOST').';dbname=calltrack_max_history_test','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
if($pdo->query('SELECT DATABASE()')->fetchColumn()!=='calltrack_max_history_test')throw new RuntimeException('Isolated DB required');
$pdo->exec(file_get_contents(__DIR__.'/../../database/create_calls_table.sql'));
$pdo->exec(file_get_contents(__DIR__.'/../../database/20261016_create_max_messages.sql'));
require __DIR__.'/client-workspace/seed.php';
$pdo->exec("INSERT INTO calls(id_db,call_date,call_time,phone,call_type,duration,manager,user_phone,client,call_id)
    VALUES(91,'2026-10-16','10:00:00','+79992223344','Исходящий','60',' TWO ','79005550002','','fixture-max-legacy-owner'),
          (92,'2026-10-15','10:00:00','+79992223344','Исходящий','60','Two','web-user-2','','fixture-max-web-owner')");
// This seed is run once in a fresh disposable database.
$insert=$pdo->prepare('INSERT INTO max_messages(source_event_id,direction,phone,occurred_at,user_phone,manager) VALUES(?,?,?,?,?,?)');
for($i=0;$i<6;$i++)$insert->execute(['fixture-max-in-'.$i,'incoming','9992223344','2026-10-17 21:30:00','web-user-1','One']);
for($i=0;$i<4;$i++)$insert->execute(['fixture-max-out-'.$i,'outgoing','9992223355','2026-10-17 21:40:00','web-user-1','One']);
$insert->execute(['fixture-other-owner','incoming','9992223344','2026-10-17 21:30:00','web-user-2','Two']);
$insert->execute(['fixture-missing-phone','incoming',null,'2026-10-17 21:30:00','web-user-1','One']);
$insert->execute(['fixture-blank-phone','incoming','','2026-10-17 21:30:00','web-user-1','One']);
$insert->execute(['fixture-max-without-call','outgoing','+7 (900) 555-01-98','2026-11-01 09:00:00','web-user-1','One']);
$insert->execute(['fixture-max-without-call-other-owner','incoming','9005550198','2026-11-01 09:05:00','web-user-2','Two']);
$clients = iterator_to_array(clientsCacheRowsForEmailLookup(), false);
$clients[] = normalizeClientsPayload([['id'=>'fixture-max-only','Наименование'=>'Клиент только MAX','Телефоны'=>'+79005550198']])[0];
writeClientsCache($clients);
echo "MAX history fixture ready\n";
