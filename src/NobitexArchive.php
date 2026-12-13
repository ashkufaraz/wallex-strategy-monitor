<?php
declare(strict_types=1);

// Archive is a durable close request. Presentation changes only after exchange settlement.
final class NobitexArchive {
 static function request(PDO $db,array &$row):void {
  $p=json_decode($row['payload'],true);$p['archive_requested_at']??=time();$p['archive_from_status']??=$row['status'];
  $p['archive_original_write']??=$p['pending_write']??null;
  $db->beginTransaction();try{
   NobitexAutoTrader::persist($db,$row,$p,'ARCHIVE_CLOSING');
   $db->prepare('INSERT INTO nobitex_trade_presentation(intent_id,archived,deleted) VALUES(?,0,0) ON CONFLICT(intent_id) DO UPDATE SET archived=0')->execute([$row['id']]);$db->commit();
  }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
 }
 static function finish(PDO $db,array &$row,array $p,string $status,int $now):void {
  unset($p['pending_write'],$p['error']);$p['archive_completed_at']=$now;$p['reason']='معامله برای بایگانی بسته شد؛ قفل این معامله آزاد است.';
  $db->beginTransaction();try{
   NobitexAutoTrader::persist($db,$row,$p,$status);
   $db->prepare('INSERT INTO nobitex_trade_presentation(intent_id,archived,deleted) VALUES(?,1,0) ON CONFLICT(intent_id) DO UPDATE SET archived=1')->execute([$row['id']]);$db->commit();
  }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
 }
 static function advance(PDO $db,array &$row,NobitexPrivateClient $api,int $now):void {
  $p=json_decode($row['payload'],true);unset($p['error']);
  if(($p['archive_from_status']??'')==='RESERVED'&&!isset($p['submitted_at'])&&!isset($p['entry_order_id'])&&!isset($p['pending_write'])){self::finish($db,$row,$p,'CANCELLED',$now);return;}
  // A killed HTTP worker may still be completing a write at the exchange.
  if(isset($p['pending_write']['at'])&&$now-(int)$p['pending_write']['at']<30)return;
  $src=strtolower(substr($row['symbol'],0,-4));$suffix=$row['user_id'].'-'.$row['alert_id'];
  $clientIds=array_filter([$p['entry_client_id']??'wm-e-'.$suffix,$p['stop_client_id']??'wm-s-'.$suffix,'wm-o-'.$suffix,'wm-t-'.$suffix,'wm-f-'.$suffix,$p['pending_write']['client_id']??null,$p['archive_close_client_id']??null]);
  $known=[];foreach(['entry_order_id','stop_order_id','take_profit_order_id','exit_order_id','archive_close_order_id'] as $key)if(isset($p[$key]))$known[(int)$p[$key]]=true;
  // Include completed orders when recovering an interrupted write: open-only client lookup
  // cannot distinguish a completed order from one that was never accepted.
  $recover=isset($p['pending_write'])||(!isset($p['entry_order_id'])&&isset($p['submitted_at']));
  $orders=$api->orders($src,$recover?'all':'open');$owned=[];
  foreach($orders as $order)if(isset($known[(int)($order['id']??0)])||in_array($order['clientOrderId']??null,$clientIds,true))$owned[(int)$order['id']]=$order;
  // The counterpart can have no clientOrderId. Follow only the confirmed pair ID.
  foreach($owned as $order)if(!empty($order['pairId']))$known[(int)$order['pairId']]=true;
  foreach($orders as $order)if(isset($known[(int)($order['id']??0)]))$owned[(int)$order['id']]=$order;
  foreach($known as $id=>$unused)if(!isset($owned[$id]))$owned[$id]=$api->order($id);
  foreach($owned as $id=>$order){
   if(($order['clientOrderId']??null)===($p['entry_client_id']??'wm-e-'.$suffix))$p['entry_order_id']=$id;
   if(($order['clientOrderId']??null)===($p['archive_close_client_id']??false))$p['archive_close_order_id']=$id;
  }
  // Preserve recovered IDs before any cancellation or close request.
  NobitexAutoTrader::persist($db,$row,$p,'ARCHIVE_CLOSING');
  foreach($owned as $id=>$order){
   // Let an already submitted archive market exit settle instead of cancelling it.
   if($id===(int)($p['archive_close_order_id']??0))continue;
   if(!NobitexAutoTrader::done($order)){
    $order=$api->order($id);if(!NobitexAutoTrader::done($order))$api->cancel($id);$owned[$id]=$api->order($id);
    if(!NobitexAutoTrader::done($owned[$id]))return;
   }
  }
  $position=null;
  if(isset($p['position_id']))$position=$api->position((int)$p['position_id']);
  else{
   $positions=$api->positions($src);$at=(int)($p['submitted_at']??$row['created']);
   $matches=static fn($x)=>($x['dstCurrency']??'')==='usdt'&&($x['side']??'')===($p['side']??'')&&strtotime($x['createdAt']??'')>=$at-2&&strtotime($x['createdAt']??'')<=$at+180;
   $positions=array_values(array_filter($positions,$matches));
   if(!$positions&&isset($p['entry_order_id'])&&(float)($owned[$p['entry_order_id']]['matchedAmount']??0)>0)$positions=array_values(array_filter($api->positions($src,'past'),$matches));
   if(count($positions)>1)throw new RuntimeException('Archive cannot uniquely associate the position');
   $position=$positions[0]??null;if($position){$p['position_id']=(int)$position['id'];NobitexAutoTrader::persist($db,$row,$p,'ARCHIVE_CLOSING');}
  }
  if($position&&(($position['srcCurrency']??'')!==$src||($position['dstCurrency']??'')!=='usdt'||($position['side']??'')!==($p['side']??'')))throw new RuntimeException('Archive position does not match the recorded trade');
  if(!$position||($position['status']??'')==='Closed'){
   if(isset($p['archive_close_order_id'])&&!NobitexAutoTrader::done($owned[$p['archive_close_order_id']])){
    $api->cancel((int)$p['archive_close_order_id']);if(!NobitexAutoTrader::done($api->order((int)$p['archive_close_order_id'])))return;
   }
   // A filled entry needs a confirmed associated position, including settled history.
   if(!$position&&isset($p['entry_order_id'])&&(float)($owned[$p['entry_order_id']]['matchedAmount']??0)>0)throw new RuntimeException('Archive is waiting for the filled entry position to settle');
   self::finish($db,$row,$p,$position||isset($p['position_id'])?'CLOSED':'CANCELLED',$now);return;
  }
  if(($position['status']??'')!=='Open'){
   foreach($api->positions($src,'past') as $settled)if((int)($settled['id']??0)===(int)$p['position_id']){self::finish($db,$row,$p,'CLOSED',$now);return;}
   throw new RuntimeException('Archive is waiting for exchange position settlement');
  }
  if(isset($p['archive_close_order_id'])){
   $exit=$owned[$p['archive_close_order_id']]??$api->order((int)$p['archive_close_order_id']);
   if(!NobitexAutoTrader::done($exit)||$now-(int)($p['archive_close_sent_at']??$now)<30)return;
   // A definitively completed partial exit can close its remaining liability on a new attempt.
   unset($p['archive_close_order_id'],$p['pending_write']);
  }elseif(($p['pending_write']['kind']??'')==='ARCHIVE_CLOSE'){
   // No response and no matching order in complete history: keep reconciling, never repeat.
   throw new RuntimeException('Archive close outcome is unknown; reconciling with Nobitex');
  }
  if(!isset($position['liabilityInOrder'])||!is_numeric($position['liabilityInOrder'])||(float)$position['liabilityInOrder']!==0.0)throw new RuntimeException('Archive is waiting for existing position exit orders to be released');
  $p['archive_close_attempt']=(int)($p['archive_close_attempt']??0)+1;
  $p['archive_close_client_id']='wm-a-'.$suffix.'-'.$p['archive_close_attempt'];$p['archive_close_sent_at']=$now;
  try{$result=NobitexAutoTrader::write($db,$row,$p,$api,'/positions/'.$p['position_id'].'/close',['execution'=>'market','amount'=>NobitexAutoTrader::closeAmount($position),'clientOrderId'=>$p['archive_close_client_id']],'ARCHIVE_CLOSE');}
  catch(Throwable $e){if(str_starts_with($e->getMessage(),'Nobitex rejected request:')){unset($p['pending_write']);NobitexAutoTrader::persist($db,$row,$p,'ARCHIVE_CLOSING');}throw $e;}
  $p['archive_close_order_id']=(int)NobitexAutoTrader::newOrder($result)['id'];
  NobitexAutoTrader::persist($db,$row,$p,'ARCHIVE_CLOSING');
 }
}
