<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/NobitexTrading.php';require dirname(__DIR__).'/src/NobitexAutoTrader.php';
function ng(bool $ok,string $why):void {if(!$ok)throw new RuntimeException($why);echo "PASS $why\n";}
function gapFixture(string $exchange,string $action,float $signal):array {
 $db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$db->exec('CREATE TABLE alerts(id INTEGER PRIMARY KEY,created INTEGER,payload TEXT); CREATE TABLE alert_owners(alert_id INTEGER,user_id INTEGER); CREATE TABLE strategy_outcomes(alert_id INTEGER PRIMARY KEY,owner_id INTEGER,state TEXT)');NobitexTrading::migrate($db);
 $db->exec("INSERT INTO nobitex_trading_settings VALUES(1,5,3,'synthetic',0); INSERT INTO nobitex_trading_control VALUES(1,1,0,0,NULL); INSERT INTO strategy_outcomes VALUES(1,1,'{\"status\":\"OPEN\",\"tp1_result\":null}')");
 $payload=['exchange'=>$exchange,'symbol'=>'BTCUSDT','action'=>$action,'event_time'=>1000,'price'=>$signal,'trade'=>['entry'=>['type'=>'LIMIT','price'=>100],'stop_loss'=>$action==='LONG'?90:110,'take_profits'=>[$action==='LONG'?120:80]]];
 $db->prepare('INSERT INTO alerts VALUES(1,1000,?)')->execute([json_encode($payload)]);$db->exec('INSERT INTO alert_owners VALUES(1,1)');return [$db,$payload];
}
function gapApi(float $quote,array &$calls):NobitexPrivateClient {
 return new NobitexPrivateClient(['public_key'=>'test','private_key'=>base64_encode(str_repeat('x',32))],static function($method,$path,$body)use($quote,&$calls){$body=json_decode($body,true)??[];$calls[]=[$method,$path,$body];
  if($path==='/v2/wallets')$r=['wallets'=>['USDT'=>['balance'=>'1000','blocked'=>'0']]];
  elseif(str_starts_with($path,'/positions/list')){$entered=count(array_filter($calls,fn($c)=>$c[1]==='/margin/orders/add'));$r=['positions'=>$entered?[['id'=>9,'side'=>array_values(array_filter($calls,fn($c)=>$c[1]==='/margin/orders/add'))[0][2]['type'],'dstCurrency'=>'usdt','createdAt'=>gmdate('c',1000),'liability'=>'1.5']]:[],'hasNext'=>false];}
  elseif(str_starts_with($path,'/market/orders/list'))$r=['orders'=>[],'hasNext'=>false];
  elseif(str_starts_with($path,'/margin/markets/list'))$r=['markets'=>['BTCUSDT'=>['buyEnabled'=>true,'sellEnabled'=>true,'maxLeverage'=>'5']]];
  elseif(str_starts_with($path,'/margin/v2/delegation-limit'))$r=['limits'=>['buy'=>[['leverage'=>'3','limit'=>'10000']],'sell'=>[['leverage'=>'3','limit'=>'10000']]]];
  elseif($path==='/v2/options')$r=['nobitex'=>['amountPrecisions'=>['BTCUSDT'=>'0.001'],'pricePrecisions'=>['BTCUSDT'=>'0.01'],'minOrders'=>['usdt'=>'0.5']]];
  elseif($path==='/v3/orderbook/BTCUSDT')$r=['lastUpdate'=>1000000,'bids'=>[[(string)$quote,'2']],'asks'=>[[(string)$quote,'2']]];
  elseif($path==='/margin/orders/add')$r=['order'=>['id'=>10]];
  elseif($path==='/market/orders/status')$r=['order'=>['id'=>10,'status'=>'Done','matchedAmount'=>'1.5']];
  elseif($path==='/positions/9/close')$r=['orders'=>[['id'=>11,'execution'=>'Limit'],['id'=>12,'execution'=>'StopLimit']]];
  else throw new RuntimeException('Unexpected mock request '.$path);
  return ['status'=>200,'body'=>json_encode(['status'=>'ok']+$r)];
 });
}
foreach(['binance','nobitex'] as $source)foreach(['LONG','SHORT'] as $action){
 [$db,$payload]=gapFixture($source,$action,100);$calls=[];$api=gapApi(100.1,$calls);NobitexAutoTrader::tick($db,fn()=>$api,1000);$row=$db->query('SELECT * FROM nobitex_trade_intents')->fetch(PDO::FETCH_ASSOC);$plan=json_decode($row['payload'],true);
 ng($row['status']==='OCO_PROTECTED'&&$plan['source_exchange']===$source&&$plan['execution_exchange']==='nobitex',"$source $action executes on Nobitex with both eligibility checks and native OCO");
 [$db,$payload]=gapFixture($source,$action,98);$calls=[];$api=gapApi(100,$calls);NobitexAutoTrader::tick($db,fn()=>$api,1000);ng($calls===[]&&$db->query('SELECT status FROM nobitex_trade_intents')->fetchColumn()==='SKIPPED',"$source $action source-price mismatch blocks entry before any exchange call");
 [$db,$payload]=gapFixture($source,$action,100);$calls=[];$api=gapApi(102,$calls);NobitexAutoTrader::tick($db,fn()=>$api,1000);$writes=array_filter($calls,fn($c)=>in_array($c[1],['/margin/orders/add','/positions/9/close'],true));
 ng(!$writes&&$db->query('SELECT status FROM nobitex_trade_intents')->fetchColumn()==='SKIPPED',"$source $action fresh Nobitex price mismatch blocks all order writes");
 $state=json_decode($db->query('SELECT state FROM strategy_outcomes')->fetchColumn(),true);ng($state['status']==='EXCLUDED_ENTRY_GAP'&&$state['entry_guard']['basis']==='nobitex_execution',"$source $action rejected execution is excluded from outcome statistics atomically");
}
echo "Cross-exchange entry guard tests passed with no real orders.\n";
