<?php
require dirname(__DIR__).'/src/NobitexTrading.php';require dirname(__DIR__).'/src/NobitexAutoTrader.php';
function ac(bool $ok,string $label):void {if(!$ok)throw new RuntimeException('FAIL '.$label);echo "PASS $label\n";}
function fixture():array {
 $db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$db->exec('CREATE TABLE alerts(id INTEGER PRIMARY KEY,created INTEGER,payload TEXT); CREATE TABLE alert_owners(alert_id INTEGER,user_id INTEGER)');NobitexTrading::migrate($db);
 $db->exec("INSERT INTO nobitex_trading_settings VALUES(1,5,3,'encrypted-test',0); INSERT INTO nobitex_trading_control VALUES(1,1,0,0,NULL)");
 $p=NobitexTrading::plan(['exchange'=>'nobitex','symbol'=>'BTCUSDT','action'=>'LONG','trade'=>['entry'=>['price'=>100],'stop_loss'=>90,'take_profits'=>[120]]],1000,5,3,'collateral');$p['exit_policy']='LEGACY_SERVER_TP';NobitexTrading::reserve($db,1,1,'BTCUSDT',$p);$row=$db->query('SELECT * FROM nobitex_trade_intents')->fetch(PDO::FETCH_ASSOC);return [$db,$row];
}
function api(Closure $handler):NobitexPrivateClient {return new NobitexPrivateClient(['public_key'=>'test','private_key'=>base64_encode(str_repeat('x',32))],static function($method,$path,$body,$headers)use($handler){$result=$handler($method,$path,json_decode($body,true)??[]);return ['status'=>200,'body'=>json_encode($result)];});}
[$db,$row]=fixture();$calls=[];$position=['id'=>9,'srcCurrency'=>'btc','dstCurrency'=>'usdt','side'=>'buy','createdAt'=>gmdate('c',1000),'status'=>'Open','totalAsset'=>'165','liability'=>'1.5','markPrice'=>'110'];
$client=api(function($method,$path,$body)use(&$calls,&$position){$calls[]=[$method,$path,$body];
 if(str_starts_with($path,'/positions/list'))return ['status'=>'ok','positions'=>count(array_filter($calls,fn($c)=>$c[1]==='/margin/orders/add'))?[$position]:[],'hasNext'=>false];
 if(str_starts_with($path,'/market/orders/list'))return ['status'=>'ok','orders'=>[],'hasNext'=>false];
 if(str_starts_with($path,'/margin/markets/list'))return ['status'=>'ok','markets'=>['BTCUSDT'=>['buyEnabled'=>true,'maxLeverage'=>'5']]];
 if(str_starts_with($path,'/margin/v2/delegation-limit'))return ['status'=>'ok','limits'=>['buy'=>[['leverage'=>'3','limit'=>'10000']]]];
 if($path==='/v2/options')return ['status'=>'ok','nobitex'=>['amountPrecisions'=>['BTCUSDT'=>'0.001'],'pricePrecisions'=>['BTCUSDT'=>'0.01'],'minOrders'=>['usdt'=>'0.5']]];
 if($path==='/v3/orderbook/BTCUSDT')return ['status'=>'ok','lastUpdate'=>1005000,'bids'=>[['99.9','1']],'asks'=>[['100','1']]];
 if($path==='/margin/orders/add')return ['status'=>'ok','order'=>['id'=>10]];
 if($path==='/market/orders/status')return ['status'=>'ok','order'=>['id'=>$body['id'],'status'=>$body['id']===10?'Done':'Inactive','matchedAmount'=>$body['id']===10?'1.5':'0']];
 if($path==='/positions/9/close')return ['status'=>'ok','order'=>['id'=>11]];
 if($path==='/positions/9/status')return ['status'=>'ok','position'=>$position];
 throw new RuntimeException('Unexpected mock call '.$path);
});
NobitexAutoTrader::advance($db,$row,$client,1000);ac($row['status']==='PROTECTED','filled entry gets native stop immediately');
$writes=array_values(array_filter($calls,fn($x)=>in_array($x[1],['/margin/orders/add','/positions/9/close'],true)));
ac(count($writes)===2&&$writes[0][2]['amount']==='1.5'&&$writes[0][2]['leverage']==='3','five percent collateral multiplied by leverage');
ac($writes[1][2]['execution']==='stop_market'&&$writes[1][2]['amount']==='1.5'&&!isset($writes[1][2]['mode']),'position-scoped native stop without OCO');
ac(!NobitexTrading::reserve($db,1,2,'BTCUSDT',[]),'active position blocks a second alert locally');
$before=count($writes);NobitexAutoTrader::advance($db,$row,$client,1005);ac($row['status']==='PROTECTED','below target does not create exit');
$position['markPrice']='125';$cancelled=false;$tpCalls=[];
$tp=api(function($method,$path,$body)use(&$position,&$cancelled,&$tpCalls){$tpCalls[]=[$path,$body];
 if($path==='/v3/orderbook/BTCUSDT')return ['status'=>'ok','lastUpdate'=>1010000,'bids'=>[['124','1']],'asks'=>[['125','1']]];
 if($path==='/positions/9/status')return ['status'=>'ok','position'=>$position];
 if($path==='/market/orders/status')return ['status'=>'ok','order'=>['id'=>11,'status'=>$cancelled?'Canceled':'Inactive','matchedAmount'=>'0']];
 if($path==='/market/orders/update-status'){$cancelled=true;return ['status'=>'ok'];}
 if($path==='/positions/9/close')return ['status'=>'ok','order'=>['id'=>12]];
 throw new RuntimeException('Unexpected TP call');
});
NobitexAutoTrader::advance($db,$row,$tp,1010);ac($row['status']==='EXIT_PENDING'&&$cancelled,'target cancels and verifies stop before closing');
ac(end($tpCalls)[0]==='/positions/9/close'&&end($tpCalls)[1]['execution']==='market','target close is position-scoped market');
$position['status']='Closed';NobitexAutoTrader::advance($db,$row,$tp,1015);ac($row['status']==='CLOSED','only exchange-confirmed closed position releases reservation');
[$db,$row]=fixture();$existing=api(fn()=>['status'=>'ok','positions'=>[['id'=>99]],'hasNext'=>false]);NobitexAutoTrader::advance($db,$row,$existing,1000);ac($row['status']==='SKIPPED','pre-existing exchange position prevents any entry write');
[$db,$row]=fixture();$p=json_decode($row['payload'],true);$failed=api(function(){throw new RuntimeException('timeout');});
try{NobitexAutoTrader::write($db,$row,$p,$failed,'/margin/orders/add',['clientOrderId'=>'stable'],'ENTRY');}catch(RuntimeException $e){}
ac($row['status']==='UNKNOWN','ambiguous write quarantines intent');$n=0;$never=api(function()use(&$n){$n++;throw new RuntimeException('must not retry');});NobitexAutoTrader::advance($db,$row,$never,1005);ac($n===0,'restart never retries ambiguous trade');
ac(NobitexAutoTrader::closeAmount(['side'=>'sell','liability'=>'0.0100000001'])==='0.0100000001','short exit retains exact liability precision');
ac(NobitexAutoTrader::closeAmount(['side'=>'buy','totalAsset'=>'1000','liability'=>'0.01'])==='0.01','long exit uses exact net base liability instead of quote-valued totalAsset');
$denied=false;try{$never->call('POST','/users/wallets/withdraw',[]);}catch(RuntimeException $e){$denied=true;}ac($denied&&$n===0,'private client cannot call withdrawal endpoints');
echo "Auto-trading lifecycle tests passed; no real orders were sent.\n";
[$db,$row]=fixture();$p=json_decode($row['payload'],true);$p['stop_loss_limit_price']=$p['stop_loss'];$native=[];
$limitApi=api(function($method,$path,$body)use(&$native){$native=$body;return ['status'=>'ok','order'=>['id'=>71]];});
NobitexAutoTrader::protection($db,$row,$p,$limitApi,['id'=>9,'liability'=>'0.5000000001']);
ac($native['execution']==='stop_limit'&&$native['price']===$native['stopPrice']&&$native['amount']==='0.5000000001'&&$row['status']==='PROTECTED','equal stop trigger and limit price protect exact actual position amount');
[$db,$row]=fixture();$p=json_decode($row['payload'],true);$p['submitted_at']=1000;$p['entry_order_id']=10;NobitexAutoTrader::persist($db,$row,$p,'ENTRY_PENDING');$cancel=false;$stopAmount=null;
$partial=api(function($method,$path,$body)use(&$cancel,&$stopAmount){
 if($path==='/market/orders/status')return ['status'=>'ok','order'=>['status'=>$cancel?'Canceled':'Active','matchedAmount'=>'0.5']];
 if($path==='/market/orders/update-status'){$cancel=true;return ['status'=>'ok'];}
 if(str_starts_with($path,'/positions/list'))return ['status'=>'ok','positions'=>[['id'=>9,'side'=>'buy','dstCurrency'=>'usdt','createdAt'=>gmdate('c',1000),'liability'=>'0.5']],'hasNext'=>false];
 if($path==='/positions/9/close'){$stopAmount=$body['amount'];return ['status'=>'ok','order'=>['id'=>11]];}
 throw new RuntimeException('Unexpected partial fill call');
});
NobitexAutoTrader::advance($db,$row,$partial,1005);ac($cancel&&$stopAmount==='0.5'&&$row['status']==='PROTECTED','partial entry cancels remainder and protects exact actual fill');
[$db,$row]=fixture();$p=json_decode($row['payload'],true);$p['position_id']=9;NobitexAutoTrader::persist($db,$row,$p,'PROTECTING');$exits=[];
$emergency=api(function($method,$path,$body)use(&$exits){
 if($path==='/positions/9/status')return ['status'=>'ok','position'=>['id'=>9,'side'=>'buy','status'=>'Open','liability'=>'1.5']];
 if($path==='/positions/9/close'){$exits[]=$body['execution'];return $body['execution']==='stop_market'?['status'=>'failed','code'=>'PriceConditionFailed']:['status'=>'ok','order'=>['id'=>12]];}
 throw new RuntimeException('Unexpected emergency call');
});NobitexAutoTrader::advance($db,$row,$emergency,1010);ac($exits===['stop_market','market']&&$row['status']==='EXIT_PENDING','definitive stop rejection requests emergency position close');
$stale=false;try{NobitexAutoTrader::quote(api(fn()=>['status'=>'ok','lastUpdate'=>100000,'bids'=>[['100','1']],'asks'=>[['101','1']]]),'BTCUSDT','buy',1000);}catch(RuntimeException $e){$stale=true;}ac($stale,'stale exchange quote cannot drive an entry or target exit');
