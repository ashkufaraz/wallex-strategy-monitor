<?php
require dirname(__DIR__).'/src/NobitexTrading.php';
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$db->exec('CREATE TABLE alerts(id INTEGER PRIMARY KEY)');NobitexTrading::migrate($db);
function nh(bool $ok,string $why):void {if(!$ok)throw new RuntimeException($why);echo "PASS $why\n";}
NobitexTrading::reserve($db,1,1,'BTCUSDT',[]);$id=(int)$db->lastInsertId();
NobitexTrading::historyAction($db,1,$id,'archive');nh(NobitexTrading::view($db,1)['intents'][0]['archived'],'Archive is persisted');
$blocked=false;try{NobitexTrading::historyAction($db,1,$id,'delete');}catch(InvalidArgumentException $e){$blocked=true;}nh($blocked,'Live intent cannot be deleted');
$blocked=false;try{NobitexTrading::historyAction($db,2,$id,'restore');}catch(InvalidArgumentException $e){$blocked=true;}nh($blocked,'Another owner cannot edit history');
nh(!NobitexTrading::reserve($db,1,2,'BTCUSDT',[]),'Archived active trade keeps its symbol reservation');
NobitexTrading::historyAction($db,1,$id,'restore');nh(!NobitexTrading::view($db,1)['intents'][0]['archived'],'Restore returns it to current list');
$db->exec("UPDATE nobitex_trade_intents SET status='CANCELLED'");NobitexTrading::historyAction($db,1,$id,'delete');nh(NobitexTrading::view($db,1)['intents']===[],'Terminal intent disappears from both lists');
nh(!NobitexTrading::reserve($db,1,1,'BTCUSDT',[]),'Deletion preserves anti-replay ledger');
nh((int)$db->query('SELECT count(*) FROM nobitex_trade_intents')->fetchColumn()===1,'Operational audit record is retained');
