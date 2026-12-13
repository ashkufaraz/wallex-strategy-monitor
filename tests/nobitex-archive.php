<?php
require dirname(__DIR__).'/src/NobitexTrading.php';require dirname(__DIR__).'/src/NobitexAutoTrader.php';
function ar(bool $ok,string $label):void {if(!$ok)throw new RuntimeException('FAIL '.$label);echo "PASS $label\n";}
function archiveFixture(string $state='OCO_PROTECTED'):array {
 $db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$db->exec('CREATE TABLE alerts(id INTEGER PRIMARY KEY,created INTEGER,payload TEXT); CREATE TABLE alert_owners(alert_id INTEGER,user_id INTEGER)');NobitexTrading::migrate($db);
 $db->exec("INSERT INTO nobitex_trading_settings VALUES(1,30,2,'synthetic',0); INSERT INTO nobitex_trading_control VALUES(1,0,0,0,NULL)");
 $p=['symbol'=>'BTCUSDT','side'=>'sell','submitted_at'=>time()-300,'entry_client_id'=>'wm-e-1-1361','entry_order_id'=>10,'position_id'=>9,'take_profit_order_id'=>11,'stop_order_id'=>12];
 $db->prepare('INSERT INTO nobitex_trade_intents(user_id,alert_id,symbol,status,payload,created) VALUES(1,1361,?,?,?,?)')->execute(['BTCUSDT',$state,json_encode($p),time()-300]);
 return [$db,$db->query('SELECT * FROM nobitex_trade_intents')->fetch(PDO::FETCH_ASSOC)];
}
function archiveRow(PDO $db):array {return $db->query('SELECT * FROM nobitex_trade_intents ORDER BY id LIMIT 1')->fetch(PDO::FETCH_ASSOC);}
function archiveApi(array &$remote):NobitexPrivateClient {
 return new NobitexPrivateClient(['public_key'=>'test','private_key'=>base64_encode(str_repeat('x',32))],function($method,$path,$body)use(&$remote){
  $body=json_decode($body,true)??[];$remote['calls'][]=[$method,$path,$body];
  if(str_starts_with($path,'/market/orders/list')){parse_str(parse_url($path,PHP_URL_QUERY),$query);$orders=array_values(array_filter($remote['orders'],fn($o)=>$query['status']==='all'||!NobitexAutoTrader::done($o)));$d=['status'=>'ok','orders'=>$orders,'hasNext'=>false];}
  elseif($path==='/market/orders/status'){$d=['status'=>'ok','order'=>$remote['orders'][$body['id']]];}
  elseif($path==='/market/orders/update-status'){
   if(!empty($remote['cancel_failure']))throw new RuntimeException('cancel unavailable');
   $remote['orders'][$body['order']]['status']='Canceled';$d=['status'=>'ok'];
  }
  elseif($path==='/positions/9/status')$d=['status'=>'ok','position'=>$remote['position']];
  elseif(str_starts_with($path,'/positions/list')){$d=['status'=>'ok','positions'=>($remote['position']['status']??'')==='Open'?[$remote['position']]:[],'hasNext'=>false];}
  elseif($path==='/positions/9/close'){
   $remote['writes']=($remote['writes']??0)+1;$remote['close_body']=$body;
   if(empty($remote['not_accepted']))$remote['orders'][20]=['id'=>20,'status'=>'Active','clientOrderId'=>$body['clientOrderId']];
   if(!empty($remote['timeout']))throw new RuntimeException('synthetic timeout');
   $d=['status'=>'ok','order'=>$remote['orders'][20]];
  }else throw new RuntimeException('Unexpected archive request '.$path);
  return ['status'=>200,'body'=>json_encode($d)];
 });
}
function remoteFixture():array {
 return ['orders'=>[10=>['id'=>10,'status'=>'Done','matchedAmount'=>'0.25','clientOrderId'=>'wm-e-1-1361'],11=>['id'=>11,'status'=>'Active','pairId'=>12],12=>['id'=>12,'status'=>'Inactive','pairId'=>11],99=>['id'=>99,'status'=>'Active','clientOrderId'=>'manual-unrelated']],
 'position'=>['id'=>9,'srcCurrency'=>'btc','dstCurrency'=>'usdt','side'=>'sell','status'=>'Open','liability'=>'0.2500000001','liabilityInOrder'=>'0','createdAt'=>gmdate('c',time()-300)],'writes'=>0];
}

[$db,$row]=archiveFixture();$remote=remoteFixture();$api=archiveApi($remote);
NobitexTrading::historyAction($db,1,(int)$row['id'],'archive');NobitexTrading::historyAction($db,1,(int)$row['id'],'archive');$row=archiveRow($db);
ar($row['status']==='ARCHIVE_CLOSING'&&!NobitexTrading::view($db,1)['intents'][0]['archived'],'Repeated archive requests remain visible and durable');
NobitexAutoTrader::advance($db,$row,$api,time());
ar($remote['orders'][11]['status']==='Canceled'&&$remote['orders'][12]['status']==='Canceled'&&$remote['orders'][99]['status']==='Active','Archive cancels its OCO exits and preserves unrelated manual orders');
ar($remote['writes']===1&&$remote['close_body']['execution']==='market'&&$remote['close_body']['amount']==='0.2500000001','Archive closes only the recorded position with exact remaining liability');
ar(NobitexTrading::view($db,1)['execution_blocked']&&!NobitexTrading::reserve($db,1,1362,'BTCUSDT',[]),'Account and symbol stay reserved until exchange confirms close');
NobitexAutoTrader::advance($db,$row,$api,time()+10);ar($remote['writes']===1,'Pending market exit is not duplicated');
$remote['position']['status']='Closed';$remote['orders'][20]['status']='Done';NobitexAutoTrader::advance($db,$row,$api,time()+40);
ar($row['status']==='CLOSED'&&NobitexTrading::view($db,1)['intents'][0]['archived']&&!NobitexTrading::view($db,1)['execution_blocked'],'Confirmed closure archives the trade and releases account lock');
ar(NobitexTrading::reserve($db,1,1362,'BTCUSDT',[]),'A fresh trade can reserve the released symbol');

[$db,$row]=archiveFixture('SUBMITTING');$p=json_decode($row['payload'],true);unset($p['stop_order_id'],$p['take_profit_order_id']);$p['pending_write']=['kind'=>'OCO_EXITS','at'=>time()-300,'client_id'=>'wm-o-1-1361'];NobitexAutoTrader::persist($db,$row,$p,'SUBMITTING');
$db->exec('INSERT INTO nobitex_trade_presentation VALUES(1,1,0)');$remote=remoteFixture();$remote['orders'][11]['clientOrderId']='wm-o-1-1361';$api=archiveApi($remote);
NobitexAutoTrader::tick($db,fn()=>$api,time());$row=archiveRow($db);
ar($row['status']==='ARCHIVE_CLOSING'&&$remote['writes']===1&&$remote['orders'][12]['status']==='Canceled','Previously archived SUBMITTING OCO is recovered by client ID and paired order');
$remote['position']['status']='Closed';$remote['orders'][20]['status']='Done';NobitexAutoTrader::tick($db,fn()=>$api,time()+40);
ar(archiveRow($db)['status']==='CLOSED'&&!NobitexTrading::view($db,1)['execution_blocked'],'Legacy archived blocker is automatically closed and unlocked');

foreach([false,true] as $notAccepted){
 [$db,$row]=archiveFixture();$remote=remoteFixture();$remote['timeout']=true;$remote['not_accepted']=$notAccepted;$api=archiveApi($remote);NobitexTrading::historyAction($db,1,1,'archive');$row=archiveRow($db);
 try{NobitexAutoTrader::advance($db,$row,$api,time());}catch(RuntimeException $e){}
 ar($row['status']==='UNKNOWN','Ambiguous archive close persists UNKNOWN before restart');
 $row=archiveRow($db);
 try{NobitexAutoTrader::advance($db,$row,$api,time()+40);}catch(RuntimeException $e){}
 ar($remote['writes']===1,'Restart reconciles archive close without repeating a write');
 if(!$notAccepted){$remote['position']['status']='Closed';$remote['orders'][20]['status']='Done';NobitexAutoTrader::advance($db,$row,$api,time()+80);ar($row['status']==='CLOSED','Accepted close with lost response is recovered and archived');}
 else ar(NobitexTrading::view($db,1)['execution_blocked'],'An unconfirmed close cannot silently release exposure');
}

[$db,$row]=archiveFixture('ENTRY_PENDING');$p=json_decode($row['payload'],true);unset($p['position_id'],$p['stop_order_id'],$p['take_profit_order_id']);NobitexAutoTrader::persist($db,$row,$p,'ENTRY_PENDING');
$remote=remoteFixture();$remote['orders']=[10=>['id'=>10,'status'=>'Active','matchedAmount'=>'0','clientOrderId'=>'wm-e-1-1361']];$remote['position']['status']='Closed';$api=archiveApi($remote);NobitexTrading::historyAction($db,1,1,'archive');$row=archiveRow($db);NobitexAutoTrader::advance($db,$row,$api,time());
ar($row['status']==='CANCELLED'&&$remote['orders'][10]['status']==='Canceled'&&$remote['writes']===0,'Unfilled entry is cancelled without creating a close or new position');

[$db,$row]=archiveFixture();$remote=remoteFixture();$remote['cancel_failure']=true;$api=archiveApi($remote);NobitexTrading::historyAction($db,1,1,'archive');$row=archiveRow($db);
try{NobitexAutoTrader::advance($db,$row,$api,time());}catch(RuntimeException $e){}
ar($remote['writes']===0&&!NobitexTrading::view($db,1)['intents'][0]['archived']&&NobitexTrading::view($db,1)['execution_blocked'],'Failed cancellation stays visible and does not submit competing close');
$lock=fopen(dirname(__DIR__).'/data/nobitex-trading.lock','c');flock($lock,LOCK_EX);$blocked=false;try{NobitexTrading::historyAction($db,1,1,'archive');}catch(RuntimeException $e){$blocked=true;}finally{flock($lock,LOCK_UN);fclose($lock);}ar($blocked,'History changes share the scheduler lock');
echo "Archive lifecycle tests passed; no real exchange requests.\n";
