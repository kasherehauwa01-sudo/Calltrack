<?php
declare(strict_types=1);
// Synthetic data only: never load this fixture against the application database.
if(getenv('CALLTRACK_TEST_FIXTURES')!=='1'||getenv('CALLTRACK_DB_NAME')!=='calltrack_max_history_test')throw new RuntimeException('Isolated fixture required');
require_once __DIR__.'/../../api/config.php';
require_once __DIR__.'/../../api/client_directory.php';
$p=getPdo();
if($p->query('SELECT DATABASE()')->fetchColumn()!=='calltrack_max_history_test')throw new RuntimeException('Isolated DB required');
$p->exec("UPDATE web_users SET display_name='Василий Коляев' WHERE id=1");
$clients=iterator_to_array(clientsCacheRowsForEmailLookup(),false);
foreach(['amb-a','amb-b'] as $id)$clients[]=normalizeClientsPayload([['id'=>$id,'Наименование'=>$id,'Телефоны'=>'+79093938497']])[0];
writeClientsCache($clients);
$insert=$p->prepare('INSERT INTO max_messages(source_event_id,direction,phone,occurred_at,user_phone,manager) VALUES(?,?,?,?,?,?)');
foreach(['incoming','incoming','outgoing','outgoing'] as $i=>$direction)$insert->execute(['unlisted-example-'.$i,$direction,$i%2?'9093938495':'+7 (909) 393-84-95','2026-12-03 09:00:00','web-user-1','Василий Коляев']);
foreach([
 ['foreign','incoming','9093938495','2026-12-03 10:00:00','web-user-2','Two'],
 ['next-day','incoming','9093938495','2026-12-03 21:00:00','web-user-1','Василий Коляев'],
 ['previous-day','incoming','9093938495','2026-12-02 20:59:59','web-user-1','Василий Коляев'],
 ['different-number','outgoing','9093938496','2026-12-03 09:00:00','web-user-1','Василий Коляев'],
 ['ambiguous','incoming','9093938497','2026-12-03 09:00:00','web-user-1','Василий Коляев'],
 ['private','incoming','9093938498','2026-12-03 09:00:00','web-user-1','Василий Коляев'],
 ['private-other-owner','incoming','9093938498','2026-12-03 09:00:00','web-user-2','Two'],
 ['known-a','incoming','9992223344','2026-12-03 09:00:00','web-user-1','Василий Коляев'],
 ['known-b','outgoing','9992223355','2026-12-03 09:30:00','web-user-1','Василий Коляев'],
] as $row)$insert->execute($row);
$p->exec("INSERT INTO personal_contacts(user_phone,manager,contact_phone,personal_flag,updated_at) VALUES('web-user-1','Василий Коляев','+79093938498',1,NOW())");
if(readClientMatchesCache('9093938495')!==[])throw new RuntimeException('Example must remain absent from directory');
echo "Unlisted MAX synthetic fixture ready; no production access\n";
