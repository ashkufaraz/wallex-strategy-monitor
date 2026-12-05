<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/NobitexTrading.php';require dirname(__DIR__).'/src/NobitexAutoTrader.php';
function oc(bool $ok,string $why):void {if(!$ok)throw new RuntimeException($why);echo "PASS $why\n";}
function ocoApi(Closure $handler):NobitexPrivateClient {return new NobitexPrivateClient(['public_key'=>'test','private_key'=>base64_encode(str_repeat('x',32))],static function($method,$path,$body)use($handler){return ['status'=>200,'body'=>json_encode($handler($method,$path,json_decode($body,true)??[]))];});}
function ocoFixture(string $action='LONG'):array {
 $db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$db->exec('CREATE TABLE alerts(id INTEGER PRIMARY KEY,created INTEGER,payload TEXT); CREATE TABLE alert_owners(alert_id INTEGER,user_id INTEGER)');NobitexTrading::migrate($db);
 $db->exec("INSERT INTO nobitex_trading_settings VALUES(1,5,3,'synthetic',0); INSERT INTO nobitex_trading_control VALUES(1,1,0,0,NULL)");
 $alert=['exchange'=>'nobitex','symbol'=>'BTCUSDT','action'=>$action,'event_time'=>1000,'price'=>100,'trade'=>['entry'=>['price'=>100],'stop_loss'=>$action==='LONG'?90:110,'take_profits'=>[$action==='LONG'?120:80]]];
 $db->prepare('INSERT INTO alerts VALUES(1,1000,?)')->execute([json_encode($alert)]);$db->exec('INSERT INTO alert_owners VALUES(1,1)');return [$db,$alert];
}
foreach(['LONG','SHORT'] as $side){
 [$db,$alert]=ocoFixture($side);$writes=[];$entered=false;$position=['id'=>9,'side'=>$side==='LONG'?'buy':'sell','status'=>'Open','dstCurrency'=>'usdt','srcCurrency'=>'btc','createdAt'=>gmdate('c',1000),'liability'=>'1.5000000001'];
 $client=ocoApi(function($method,$path,$body)use(&$writes,&$entered,&$position){
  if($path==='/v2/wallets')return ['status'=>'ok','wallets'=>['USDT'=>['balance'=>'1000','blocked'=>'0']]];
  if(str_starts_with($path,'/positions/list'))return ['status'=>'ok','positions'=>$entered?[$position]:[],'hasNext'=>false];
  if(str_starts_with($path,'/market/orders/list'))return ['status'=>'ok','orders'=>[],'hasNext'=>false];
  if(str_starts_with($path,'/margin/markets/list'))return ['status'=>'ok','markets'=>['BTCUSDT'=>['buyEnabled'=>true,'sellEnabled'=>true,'maxLeverage'=>'5']]];
  if(str_starts_with($path,'/margin/v2/delegation-limit'))return ['status'=>'ok','limits'=>['buy'=>[['leverage'=>'3','limit'=>'10000']],'sell'=>[['leverage'=>'3','limit'=>'10000']]]];
  if($path==='/v2/options')return ['status'=>'ok','nobitex'=>['amountPrecisions'=>['BTCUSDT'=>'0.001'],'pricePrecisions'=>['BTCUSDT'=>'0.01'],'minOrders'=>['usdt'=>'0.5']]];
  if($path==='/v3/orderbook/BTCUSDT')return ['status'=>'ok','lastUpdate'=>1000000,'bids'=>[['99.9','2']],'asks'=>[['100.1','2']]];
  if($path==='/margin/orders/add'){$writes[]=[$path,$body];$entered=true;return ['status'=>'ok','order'=>['id'=>10]];}
  if($path==='/market/orders/status')return ['status'=>'ok','order'=>['id'=>$body['id'],'execution'=>$body['id']===12?'StopLimit':'Limit','status'=>$body['id']===10?'Done':($body['id']===11?'Active':'Inactive'),'matchedAmount'=>$body['id']===10?'1.5':'0']];
  if($path==='/positions/9/close'){$writes[]=[$path,$body];return ['status'=>'ok','orders'=>[['id'=>12,'execution'=>'StopLimit'],['id'=>11,'execution'=>'Limit']]];}
  if($path==='/positions/9/status')return ['status'=>'ok','position'=>$position];
  throw new RuntimeException('Unexpected mock request '.$path);
 });
 NobitexAutoTrader::tick($db,fn()=>$client,1000);$row=$db->query('SELECT * FROM nobitex_trade_intents')->fetch(PDO::FETCH_ASSOC);$plan=json_decode($row['payload'],true);
 oc($row['status']==='OCO_PROTECTED',"$side fresh owned alert automatically enters and attaches native OCO");
 oc(count($writes)===2&&$writes[0][1]['amount']==='1.5',"$side uses five percent collateral times leverage");
 $oco=$writes[1][1];oc($oco['mode']==='oco'&&$oco['execution']==='limit'&&$oco['amount']==='1.5000000001',"$side both exits use the exact actual liability");
 oc($oco['price']===(string)$alert['trade']['take_profits'][0]&&$oco['stopPrice']===(string)$alert['trade']['stop_loss']&&$oco['stopLimitPrice']===$oco['stopPrice'],"$side uses the alert target and equal stop trigger/limit");
 oc($plan['take_profit_order_id']===11&&$plan['stop_order_id']===12,"$side classifies response orders regardless of order");
 NobitexAutoTrader::advance($db,$row,$client,1010);oc(count($writes)===2&&$row['status']==='OCO_PROTECTED',"$side polling never duplicates OCO or creates a server target exit");
 $position['status']='Closed';NobitexAutoTrader::advance($db,$row,$client,1020);oc($row['status']==='CLOSED',"$side release only after exchange confirms close");
}
[$db,$alert]=ocoFixture();$p=NobitexTrading::plan($alert,1000,5,3,'collateral');NobitexTrading::reserve($db,1,1,'BTCUSDT',$p);$row=$db->query('SELECT * FROM nobitex_trade_intents')->fetch(PDO::FETCH_ASSOC);
$bad=ocoApi(fn()=>['status'=>'ok','orders'=>[['id'=>11,'execution'=>'Limit']]]);$failed=false;try{NobitexAutoTrader::protection($db,$row,$p,$bad,['id'=>9,'liability'=>'0.5']);}catch(Throwable $e){$failed=true;}oc($failed&&$row['status']==='SUBMITTING','Incomplete OCO response stays quarantined and cannot be resubmitted');
$zero=ocoApi(fn()=>['status'=>'ok','wallets'=>['USDT'=>['balance'=>'0','blocked'=>'0']]]);oc(NobitexAutoTrader::budget($zero)===0.0,'Empty wallet is a readable account; entry sizing still rejects zero');
echo "Native OCO end-to-end tests passed without live orders.\n";
