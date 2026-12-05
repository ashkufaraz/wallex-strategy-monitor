<?php
declare(strict_types=1);

/** Fixed owner-approved gate; alert-supplied metadata cannot override the limit. */
final class EntryPriceGuard {
 const MAX_GAP_PCT=0.5;
 static function assess(mixed $trade,mixed $observed):array {
  $entry=is_array($trade)?($trade['entry']['price']??$trade['entry']['reference_price']??(($trade['entry']['type']??'')==='MARKET'?$observed:null)):null;
  $valid=static fn($v)=>is_numeric($v)&&is_finite((float)$v)&&(float)$v>0;
  $gap=$valid($entry)&&$valid($observed)?100*abs((float)$entry-(float)$observed)/(float)$observed:null;
  $eligible=$gap!==null&&$gap<=self::MAX_GAP_PCT+1e-10;
  return ['eligible'=>$eligible,'reason'=>$gap===null?'missing_entry_or_observed_price':($eligible?null:'entry_price_gap'),'entry_price'=>$valid($entry)?(float)$entry:null,'observed_price'=>$valid($observed)?(float)$observed:null,'gap_pct'=>$gap,'max_gap_pct'=>self::MAX_GAP_PCT,'policy'=>'entry_gap_0_5_v1'];
 }
 static function alert(array $p):array {return self::assess($p['evaluation_trade']??$p['trade']??null,$p['price']??null);}
 static function decorate(array $p):array {
  if(isset($p['trade'])||isset($p['evaluation_trade']))$p['entry_guard']=self::alert($p);
  return $p;
 }
 static function outcome(array $snapshot,array $state):array {
  $guard=self::assess($snapshot['trade']??null,$snapshot['price_at_alert']??null);
  if($guard['reason']==='entry_price_gap'){
   if(($state['status']??'')!=='EXCLUDED_ENTRY_GAP')$state['excluded_previous_result']=['status'=>$state['status']??null,'tp1_result'=>$state['tp1_result']??null];
   $state['status']='EXCLUDED_ENTRY_GAP';$state['reason']='entry_price_gap';$state['tp1_result']=null;$state['entry_guard']=$guard;
  }
  return $state;
 }
 static function excluded(array $row):bool {return ($row['state']['status']??'')==='EXCLUDED_ENTRY_GAP';}
 static function message(array $guard):string {
  return $guard['gap_pct']===null?'قیمت ورود یا قیمت مشاهده‌شده معتبر نیست؛ ورود خودکار مجاز نیست.':'اختلاف قیمت ورود با قیمت جاری '.number_format($guard['gap_pct'],3,'.','').'٪ است؛ حداکثر مجاز '.self::MAX_GAP_PCT.'٪ است. هشدار نمایش داده می‌شود ولی از معامله و وین‌ریت کنار گذاشته می‌شود.';
 }
}
