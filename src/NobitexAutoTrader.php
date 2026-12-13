<?php
declare(strict_types=1);
require_once __DIR__.'/NobitexPrivateClient.php';
require_once __DIR__.'/NobitexArchive.php';

final class NobitexAutoTrader {
 const TERMINAL=['CLOSED','CANCELLED','SKIPPED','REJECTED'];
 static function number(mixed $v):float {if(!is_numeric($v)||!is_finite((float)$v)||(float)$v<=0)throw new RuntimeException('Invalid positive exchange amount');return (float)$v;}
 static function decimal(float $v,int $precision=10):string {if(!is_finite($v)||$v<0)throw new RuntimeException('Invalid decimal');return rtrim(rtrim(number_format($v,$precision,'.',''),'0'),'.')?:'0';}
 static function persist(PDO $db,array &$row,array $p,string $status):void {$row['status']=$status;$row['payload']=json_encode($p,JSON_THROW_ON_ERROR);$db->prepare('UPDATE nobitex_trade_intents SET status=?,payload=? WHERE id=?')->execute([$status,$row['payload'],$row['id']]);}
 static function skipAlert(PDO $db,int $user,array $alert,array $payload,array $guard,string $reason):void {
  $plan=['symbol'=>$payload['symbol']??'','side'=>($payload['action']??'')==='LONG'?'buy':'sell','entry'=>$guard['entry_price'],'source_exchange'=>$payload['exchange']??null,'execution_exchange'=>'nobitex','signal_price'=>$payload['price']??null,'entry_guard'=>$guard,'reason'=>$reason];
  $db->prepare("INSERT OR IGNORE INTO nobitex_trade_intents(user_id,alert_id,symbol,status,payload,created) VALUES(?,?,?,'SKIPPED',?,?)")->execute([$user,$alert['id'],$plan['symbol'],json_encode($plan,JSON_THROW_ON_ERROR),time()]);
 }
 static function excludeExecutionOutcome(PDO $db,array $row,array $guard):void {
  if(!$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='strategy_outcomes'")->fetchColumn())return;
  $q=$db->prepare('SELECT state FROM strategy_outcomes WHERE alert_id=? AND (owner_id=? OR owner_id IS NULL)');$q->execute([$row['alert_id'],$row['user_id']]);$raw=$q->fetchColumn();if($raw===false)return;$state=json_decode($raw,true);
  $state['excluded_previous_result']??=['status'=>$state['status']??null,'tp1_result'=>$state['tp1_result']??null];$state['status']='EXCLUDED_ENTRY_GAP';$state['reason']='execution_entry_price_gap';$state['tp1_result']=null;$state['entry_guard']=$guard+['basis'=>'nobitex_execution'];
  $db->prepare('UPDATE strategy_outcomes SET state=? WHERE alert_id=? AND state=?')->execute([json_encode($state,JSON_THROW_ON_ERROR),$row['alert_id'],$raw]);
 }
 static function write(PDO $db,array &$row,array &$p,NobitexPrivateClient $api,string $path,array $body,string $kind):array {
  $p['pending_write']=['kind'=>$kind,'at'=>time(),'client_id'=>$body['clientOrderId']??null];self::persist($db,$row,$p,'SUBMITTING');
  try{$d=$api->call('POST',$path,$body);}catch(Throwable $e){$p['error']=$e->getMessage();self::persist($db,$row,$p,'UNKNOWN');throw $e;}
  unset($p['pending_write']);return $d;
 }
 static function newOrder(array $d):array {if(!is_array($d['order']??null)||!is_numeric($d['order']['id']??null))throw new RuntimeException('Order response lacks an ID; manual reconciliation required');return $d['order'];}
 static function done(array $order):bool{return in_array(strtolower($order['status']??''),['done','canceled','cancelled','rejected'],true);}
 static function quote(NobitexPrivateClient $api,string $symbol,string $side,int $now,bool $exit=false):float {
  $d=$api->call('GET','/v3/orderbook/'.$symbol);$at=(float)($d['lastUpdate']??0)/1000;
  if($at>$now+5||$now-$at>30)throw new RuntimeException('Nobitex execution quote is stale');
  $bid=self::number($d['bids'][0][0]??null);$ask=self::number($d['asks'][0][0]??null);if($ask<$bid)throw new RuntimeException('Invalid execution spread');
  return ($side==='buy')!==$exit?$ask:$bid;
 }
 static function budget(NobitexPrivateClient $api):float {
  $d=$api->call('POST','/v2/wallets',['currencies'=>'usdt','type'=>'margin']);$w=$d['wallets']['USDT']??$d['wallets']['usdt']??null;
  if(!is_array($w)||!isset($w['balance'],$w['blocked']))throw new RuntimeException('Margin USDT wallet response incomplete');
  foreach(['balance','blocked'] as $key)if(!is_numeric($w[$key])||!is_finite((float)$w[$key])||$w[$key]<0)throw new RuntimeException('Invalid wallet balance');$free=(float)$w['balance']-(float)$w['blocked'];if($free<0)throw new RuntimeException('Invalid free balance');return $free;
 }
 static function limits(NobitexPrivateClient $api,array $p):array {
  $symbol=$p['symbol'];$market=$api->call('GET','/margin/markets/list',['details'=>'true']);$m=$market['markets'][$symbol]??null;
  if(!is_array($m)||($m[$p['side'].'Enabled']??false)!==true||self::number($m['maxLeverage']??null)<$p['leverage'])throw new RuntimeException('Requested side or leverage is not supported by this market');
  $d=$api->call('GET','/margin/v2/delegation-limit',['market'=>$symbol]);$limit=null;foreach($d['limits'][$p['side']]??[] as $l)if((float)($l['leverage']??0)==(float)$p['leverage'])$limit=self::number($l['limit']??null);if($limit===null)throw new RuntimeException('Requested leverage delegation limit unavailable');
  if(($p['side']==='buy'?$p['notional']:$p['unrounded_amount'])>$limit)throw new RuntimeException('Delegation limit is below the requested trade size');
  $d=$api->call('GET','/v2/options');$o=$d['nobitex']??null;if(!is_array($o))throw new RuntimeException('Market precision options unavailable');
  $amountStep=self::number($o['amountPrecisions'][$symbol]??null);$priceStep=self::number($o['pricePrecisions'][$symbol]??null);$min=self::number($o['minOrders']['usdt']??$o['minOrders']['USDT']??null);
  $amount=floor($p['unrounded_amount']/$amountStep)*$amountStep;
  $entry=round($p['entry']/$priceStep)*$priceStep;$stop=round($p['stop_loss']/$priceStep)*$priceStep;$target=round($p['take_profit']/$priceStep)*$priceStep;
  if($amount<=0||$amount*$entry<$min||$amount*$entry>$p['notional']+1e-8)throw new RuntimeException('Rounded order violates allocation or market minimum');
  if(!($p['side']==='buy'?($stop<$entry&&$entry<$target):($target<$entry&&$entry<$stop)))throw new RuntimeException('Rounded protective prices invalid');
  if(isset($p['stop_loss_limit_price'])){$limit=round($p['stop_loss_limit_price']/$priceStep)*$priceStep;if($limit<=0||($p['side']==='buy'?$limit>$stop:$limit<$stop))throw new RuntimeException('Rounded stop limit price invalid');$p['stop_loss_limit_price']=$limit;}
  $p['amount']=self::decimal($amount);$p['entry']=$entry;$p['stop_loss']=$stop;$p['take_profit']=$target;return $p;
 }
 static function submit(PDO $db,array &$row,NobitexPrivateClient $api,int $now):void {
  $p=json_decode($row['payload'],true);$src=strtolower(substr($row['symbol'],0,-4));
  // Check all active positions in this base currency, regardless of quote or side.
  if($api->positions($src)||$api->orders($src)){self::persist($db,$row,$p+['reason'=>'Existing exchange position or pending order'],'SKIPPED');return;}
  $p=self::limits($api,$p);$quote=self::quote($api,$row['symbol'],$p['side'],$now);
  $p['execution_entry_guard']=EntryPriceGuard::assess(['entry'=>['price'=>$p['entry']]],$quote);$p['execution_quote']=$quote;
  if(!$p['execution_entry_guard']['eligible']){
   $p['reason']='قیمت تازه نوبیتکس: '.EntryPriceGuard::message($p['execution_entry_guard']);$db->beginTransaction();try{self::persist($db,$row,$p,'SKIPPED');self::excludeExecutionOutcome($db,$row,$p['execution_entry_guard']);$db->commit();}catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}return;
  }
  if(!($p['side']==='buy'?($quote>$p['stop_loss']&&$quote<$p['take_profit']):($quote<$p['stop_loss']&&$quote>$p['take_profit']))){self::persist($db,$row,$p+['reason'=>'Stop or target already crossed before entry'],'SKIPPED');return;}
  $p['submitted_at']=$now;$p['entry_client_id']='wm-e-'.$row['user_id'].'-'.$row['alert_id'];
  $q=$db->prepare('SELECT enabled FROM nobitex_trading_control WHERE user_id=?');$q->execute([$row['user_id']]);if(!(bool)$q->fetchColumn()){self::persist($db,$row,$p,'CANCELLED');return;}
  $d=self::write($db,$row,$p,$api,'/margin/orders/add',['execution'=>'limit','type'=>$p['side'],'srcCurrency'=>$src,'dstCurrency'=>'usdt','amount'=>$p['amount'],'price'=>self::decimal($p['entry']),'leverage'=>(string)$p['leverage'],'clientOrderId'=>$p['entry_client_id']],'ENTRY');
  $order=self::newOrder($d);$p['entry_order_id']=(int)$order['id'];self::persist($db,$row,$p,'ENTRY_PENDING');
  self::advance($db,$row,$api,$now);
 }
 static function closeAmount(array $position):string {
  // Official Position schema: liability is base quantity (net of buy fee for
  // longs, including buy-back fee for shorts). totalAsset is quote-valued.
  $v=$position['liability']??null;self::number($v);if(!is_string($v)||!preg_match('/^[0-9]+(?:\.[0-9]{1,10})?$/D',$v))throw new RuntimeException('Exact position close amount unavailable');return $v;
 }
 static function protection(PDO $db,array &$row,array &$p,NobitexPrivateClient $api,array $position):void {
  $amount=self::closeAmount($position);$p['position_id']=(int)$position['id'];$p['stop_client_id']='wm-s-'.$row['user_id'].'-'.$row['alert_id'];
  $native=($p['exit_policy']??'')==='EXCHANGE_OCO';
  $body=['execution'=>isset($p['stop_loss_limit_price'])?'stop_limit':'stop_market','amount'=>$amount,'stopPrice'=>self::decimal($p['stop_loss']),'clientOrderId'=>$p['stop_client_id']];if(isset($p['stop_loss_limit_price']))$body['price']=self::decimal($p['stop_loss_limit_price']);
  if($native)$body=['mode'=>'oco','execution'=>'limit','amount'=>$amount,'price'=>self::decimal($p['take_profit']),'stopPrice'=>self::decimal($p['stop_loss']),'stopLimitPrice'=>self::decimal($p['stop_loss_limit_price']??$p['stop_loss']),'clientOrderId'=>'wm-o-'.$row['user_id'].'-'.$row['alert_id']];
  try{$d=self::write($db,$row,$p,$api,'/positions/'.$p['position_id'].'/close',$body,$native?'OCO_EXITS':'STOP_LOSS');}
  catch(Throwable $e){
   // Only a definitive exchange rejection permits a different exit request.
   // A timeout may mean the stop exists; never blindly create another order.
   if(!str_starts_with($e->getMessage(),'Nobitex rejected request:'))throw $e;
   $p['emergency_reason']='Native stop rejected: requesting immediate position close';
   $d=self::write($db,$row,$p,$api,'/positions/'.$p['position_id'].'/close',['execution'=>'market','amount'=>$amount,'clientOrderId'=>'wm-f-'.$row['user_id'].'-'.$row['alert_id']],'EMERGENCY_CLOSE');
   $p['exit_order_id']=(int)self::newOrder($d)['id'];self::persist($db,$row,$p,'EXIT_PENDING');return;
  }
  if($native){
   $orders=$d['orders']??null;if(!is_array($orders)||count($orders)!==2)throw new RuntimeException('OCO response lacks two order IDs; manual reconciliation required');
   $ids=[];foreach($orders as $order){if(!is_array($order)||filter_var($order['id']??null,FILTER_VALIDATE_INT)===false||$order['id']<=0)throw new RuntimeException('OCO response has an invalid order ID');$execution=strtolower(str_replace(['_','-'],'',(string)($order['execution']??'')));if(!in_array($execution,['limit','stoplimit'],true)||isset($ids[$execution]))throw new RuntimeException('OCO response lacks distinct target and stop orders');$ids[$execution]=(int)$order['id'];}
   if($ids['limit']===$ids['stoplimit'])throw new RuntimeException('OCO response repeats an order ID');
   $p['take_profit_order_id']=$ids['limit'];$p['stop_order_id']=$ids['stoplimit'];$p['stop_loss_limit_price']=$p['stop_loss_limit_price']??$p['stop_loss'];$p['protected_amount']=$amount;$p['oco_created_at']=time();self::persist($db,$row,$p,'OCO_PROTECTED');return;
  }
  $order=self::newOrder($d);$p['stop_order_id']=(int)$order['id'];$p['protected_amount']=$amount;self::persist($db,$row,$p,'PROTECTED');
 }
 static function advance(PDO $db,array &$row,NobitexPrivateClient $api,int $now):void {
  $archive=json_decode($row['payload'],true);if(!empty($archive['archive_requested_at'])){NobitexArchive::advance($db,$row,$api,$now);return;}
  $p=json_decode($row['payload'],true);if(in_array($row['status'],['UNKNOWN','SUBMITTING'],true))return;unset($p['error']);
  if($row['status']==='RESERVED'){self::submit($db,$row,$api,$now);return;}
  if($row['status']==='ENTRY_PENDING'){
   $order=$api->order($p['entry_order_id']);$matched=(float)($order['matchedAmount']??0);
   // Stop new fills before attaching protection to a partially filled entry.
   if(!self::done($order)&&($matched>0||!empty($p['cancel_entry'])||$now-$p['submitted_at']>=120)){$api->cancel($p['entry_order_id']);$order=$api->order($p['entry_order_id']);}
   if(!self::done($order))return;
   if((float)($order['matchedAmount']??0)<=0){self::persist($db,$row,$p,'CANCELLED');return;}
   $positions=$api->positions(strtolower(substr($row['symbol'],0,-4)));
   $positions=array_values(array_filter($positions,fn($x)=>($x['dstCurrency']??'')==='usdt'&&($x['side']??'')===$p['side']&&strtotime($x['createdAt']??'')>=$p['submitted_at']-2));
   if(count($positions)!==1)throw new RuntimeException('Cannot uniquely associate the new position; reconciliation required');
   $p['position_id']=(int)$positions[0]['id'];self::persist($db,$row,$p,'PROTECTING');self::protection($db,$row,$p,$api,$positions[0]);return;
  }
  if(!isset($p['position_id']))throw new RuntimeException('Missing position ID');
  $position=$api->position($p['position_id']);
  if(($position['status']??'')==='Closed'){self::persist($db,$row,$p,'CLOSED');return;}
  if(($position['status']??'')!=='Open')throw new RuntimeException('Position is not open; exchange settlement needs review');
  if($row['status']==='PROTECTING'){self::protection($db,$row,$p,$api,$position);return;}
  if(in_array($row['status'],['OCO_PROTECTED','OCO_EXIT_PENDING'],true)){
   $target=$api->order($p['take_profit_order_id']);$stop=$api->order($p['stop_order_id']);$statuses=[strtolower($target['status']??''),strtolower($stop['status']??'')];
   $live=['inactive','active','new','partiallyfilled','partially_filled'];$working=count(array_filter($statuses,fn($s)=>in_array($s,$live,true)));
   foreach($statuses as $s)if(!in_array($s,array_merge($live,['done','canceled','cancelled']),true))throw new RuntimeException('Exchange OCO protection is no longer active; manual review required');
   if(!$working&&!in_array('done',$statuses,true))throw new RuntimeException('Exchange OCO protection is no longer active; manual review required');
   if(!$working){$p['settlement_wait_at']??=$now;if($now-$p['settlement_wait_at']>60)throw new RuntimeException('Exit finished but position remains open; manual review required');}
   elseif(!array_intersect($statuses,['canceled','cancelled','done'])){unset($p['settlement_wait_at']);self::persist($db,$row,$p,'OCO_PROTECTED');return;}
   $p['oco_order_statuses']=$statuses;self::persist($db,$row,$p,'OCO_EXIT_PENDING');return;
  }
  if($row['status']==='EXIT_PENDING'){
   $order=$api->order($p['exit_order_id']);if(!self::done($order))return;
   // A market exit can partially execute; never assume a flat position.
   throw new RuntimeException('Exit finished but position remains open; manual review required');
  }
  if($row['status']==='TP_CANCELLING'){
   $stop=$api->order($p['stop_order_id']);if(strtolower($stop['status']??'')!=='canceled'&&strtolower($stop['status']??'')!=='cancelled')return;
   $position=$api->position($p['position_id']);if(($position['status']??'')==='Closed'){self::persist($db,$row,$p,'CLOSED');return;}
   // Position-scoped close cannot open an opposite trade.
   $d=self::write($db,$row,$p,$api,'/positions/'.$p['position_id'].'/close',['execution'=>'market','amount'=>self::closeAmount($position),'clientOrderId'=>'wm-t-'.$row['user_id'].'-'.$row['alert_id']],'TAKE_PROFIT');
   $p['exit_order_id']=(int)self::newOrder($d)['id'];self::persist($db,$row,$p,'EXIT_PENDING');return;
  }
  if($row['status']!=='PROTECTED')throw new RuntimeException('Unsupported execution state');
  $stop=$api->order($p['stop_order_id']);$stopStatus=strtolower($stop['status']??'');
  if($stopStatus==='done')return; // Wait for exchange position settlement.
  if(!in_array($stopStatus,['inactive','active','new'],true))throw new RuntimeException('Exchange stop loss is no longer active');
  $mark=self::quote($api,$row['symbol'],$p['side'],$now,true);$p['last_mark']=$mark;$p['last_checked']=$now;self::persist($db,$row,$p,'PROTECTED');
  $hit=$p['side']==='buy'?$mark>=$p['take_profit']:$mark<=$p['take_profit'];
  if(!$hit)return;
  // Cancel only an untriggered stop; a triggered/partially filled stop retains priority.
  if($stopStatus!=='inactive'||(float)($stop['matchedAmount']??0)>0)return;
  $p['target_seen_at']=$now;self::persist($db,$row,$p,'TP_CANCELLING');$api->cancel($p['stop_order_id']);
  self::advance($db,$row,$api,$now);
 }
 static function tick(PDO $db,?Closure $factory=null,?int $now=null):array {
  NobitexTrading::migrate($db);$now??=time();$lock=fopen(dirname(__DIR__).'/data/nobitex-trading.lock','c');if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)){if($lock)fclose($lock);return ['status'=>'BUSY'];}
  try{
   $rows=$db->query('SELECT s.*,c.enabled,c.start_alert,c.last_checked FROM nobitex_trading_settings s JOIN nobitex_trading_control c ON c.user_id=s.user_id WHERE s.credentials IS NOT NULL')->fetchAll(PDO::FETCH_ASSOC);$checked=0;
   foreach($rows as $settings){
    $user=(int)$settings['user_id'];if($now-(int)$settings['last_checked']<5)continue;$db->prepare('UPDATE nobitex_trading_control SET last_checked=?,error=NULL WHERE user_id=?')->execute([$now,$user]);
    try{
     $api=$factory?$factory($user):new NobitexPrivateClient(NobitexTrading::open($settings['credentials']),null,microtime(true)+20);
     $q=$db->prepare("SELECT t.*,coalesce(p.archived,0) AS archived FROM nobitex_trade_intents t LEFT JOIN nobitex_trade_presentation p ON p.intent_id=t.id WHERE t.user_id=? AND t.status NOT IN ('CLOSED','CANCELLED','SKIPPED','REJECTED') ORDER BY t.id");$q->execute([$user]);$active=$q->fetchAll(PDO::FETCH_ASSOC);
     foreach($active as &$archivedRow)if($archivedRow['archived'])NobitexArchive::request($db,$archivedRow);unset($archivedRow);
     $delay=max(15,count($active)*10+5);
     foreach($active as &$row){$p=json_decode($row['payload'],true);if($now-($p['polled_at']??0)<$delay)continue;$p['polled_at']=$now;if(!$settings['enabled'])$p['cancel_entry']=true;self::persist($db,$row,$p,$row['status']);self::advance($db,$row,$api,$now);$checked++;}unset($row);
     // Uncertain requests suspend all new entries for this account.
     $q=$db->prepare("SELECT count(*) FROM nobitex_trade_intents WHERE user_id=? AND status IN ('SUBMITTING','UNKNOWN','PROTECTING','TP_CANCELLING','ARCHIVE_CLOSING')");$q->execute([$user]);if($q->fetchColumn()||!$settings['enabled'])continue;
     $q=$db->prepare('SELECT a.* FROM alerts a JOIN alert_owners o ON o.alert_id=a.id WHERE o.user_id=? AND a.id>? AND a.created>=? AND NOT EXISTS(SELECT 1 FROM nobitex_trade_intents t WHERE t.user_id=? AND t.alert_id=a.id) ORDER BY a.id DESC LIMIT 10');$q->execute([$user,$settings['start_alert'],$now-120,$user]);
     foreach($q->fetchAll(PDO::FETCH_ASSOC) as $alert){
      $payload=json_decode($alert['payload'],true);if(!in_array($payload['exchange']??'',['nobitex','binance'],true)||!isset($payload['trade'])||!in_array($payload['type']??'signal',['signal','confirmed'],true)||!is_numeric($payload['event_time']??null)||$payload['event_time']<$now-180||$payload['event_time']>$now+5)continue;
      $guard=EntryPriceGuard::alert($payload);if(!$guard['eligible']){self::skipAlert($db,$user,$alert,$payload,$guard,EntryPriceGuard::message($guard));$checked++;continue;}
      $p=NobitexTrading::plan($payload,self::budget($api),(float)$settings['allocation_pct'],(int)$settings['leverage'],'collateral');
      $p['source_exchange']=$payload['exchange'];$p['execution_exchange']='nobitex';$p['signal_price']=$payload['price'];$p['entry_guard']=$guard;
      if(!NobitexTrading::reserve($db,$user,(int)$alert['id'],$p['symbol'],$p))continue;
      $q2=$db->prepare('SELECT * FROM nobitex_trade_intents WHERE user_id=? AND alert_id=?');$q2->execute([$user,$alert['id']]);$row=$q2->fetch(PDO::FETCH_ASSOC);self::advance($db,$row,$api,$now);$checked++;break;
     }
    }catch(Throwable $e){
     // Errors contain controlled codes only, never raw headers or response bodies.
     $db->prepare('UPDATE nobitex_trading_control SET error=? WHERE user_id=?')->execute([substr($e->getMessage(),0,250),$user]);
     if(isset($row)&&is_array($row)&&!in_array($row['status'],self::TERMINAL,true)){$p=json_decode($row['payload'],true);$p['error']=substr($e->getMessage(),0,250);$review=preg_match('/Cannot uniquely|no longer active|not open|Exit finished/',$e->getMessage());$state=in_array($row['status'],['SUBMITTING','UNKNOWN'],true)||$review?'UNKNOWN':$row['status'];self::persist($db,$row,$p,$state);}
    }unset($row);
   }return ['status'=>'CHECKED','checked'=>$checked];
  }finally{flock($lock,LOCK_UN);fclose($lock);}
 }
}
