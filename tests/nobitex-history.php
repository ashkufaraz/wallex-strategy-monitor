<?php
require dirname(__DIR__).'/src/NobitexTrading.php';
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$db->exec('CREATE TABLE alerts(id INTEGER PRIMARY KEY)');NobitexTrading::migrate($db);
function nh(bool $ok,string $why):void {if(!$ok)throw new RuntimeException($why);echo "PASS $why\n";}
NobitexTrading::reserve($db,1,1,'BTCUSDT',[]);$id=(int)$db->lastInsertId();
NobitexTrading::historyAction($db,1,$id,'archive');nh(!NobitexTrading::view($db,1)['intents'][0]['archived'],'Active archive stays visible while closing');
$blocked=false;try{NobitexTrading::historyAction($db,1,$id,'delete');}catch(InvalidArgumentException $e){$blocked=true;}nh($blocked,'Live intent cannot be deleted');
$blocked=false;try{NobitexTrading::historyAction($db,2,$id,'restore');}catch(InvalidArgumentException $e){$blocked=true;}nh($blocked,'Another owner cannot edit history');
nh(!NobitexTrading::reserve($db,1,2,'BTCUSDT',[]),'Closing trade retains reservation until confirmed');
$blocked=false;try{NobitexTrading::historyAction($db,1,$id,'restore');}catch(InvalidArgumentException $e){$blocked=true;}nh($blocked,'Restore cannot cancel a pending close');
$row=$db->query('SELECT * FROM nobitex_trade_intents')->fetch(PDO::FETCH_ASSOC);
$api=new NobitexPrivateClient([],function(){throw new RuntimeException('An unsent reservation must not call the exchange');});
NobitexAutoTrader::advance($db,$row,$api,time());nh($row['status']==='CANCELLED'&&NobitexTrading::view($db,1)['intents'][0]['archived'],'Unsubmitted reservation is cancelled and archived');
nh(!NobitexTrading::view($db,1)['execution_blocked'],'Completed archive releases the account blocker');
NobitexTrading::historyAction($db,1,$id,'restore');nh(!NobitexTrading::view($db,1)['intents'][0]['archived'],'Restore returns a closed trade without reopening');
$db->exec("UPDATE nobitex_trade_intents SET status='CANCELLED'");NobitexTrading::historyAction($db,1,$id,'delete');nh(NobitexTrading::view($db,1)['intents']===[],'Terminal intent disappears from both lists');
nh(!NobitexTrading::reserve($db,1,1,'BTCUSDT',[]),'Deletion preserves anti-replay ledger');
nh((int)$db->query('SELECT count(*) FROM nobitex_trade_intents')->fetchColumn()===1,'Operational audit record is retained');
