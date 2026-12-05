<?php
require dirname(__DIR__).'/src/Engine.php';
function mc(bool $ok,string $why):void {if(!$ok)throw new RuntimeException($why);echo "PASS $why\n";}
$c=['id'=>'macd','indicator'=>'MACD','timeframe'=>'15m','period'=>26,'candle'=>'last_closed','metric'=>'histogram','operator'=>'gt','value'=>0];
Indicators::validate(['enabled'=>true,'logic'=>'all','conditions'=>[$c]]);
mc(Indicators::needed($c)===176,'Default MACD warmup includes slow and signal periods');
$bars=array_fill(0,176,['close'=>100,'high'=>101,'low'=>99,'volume'=>1]);
foreach(['macd','signal','histogram'] as $metric)mc(abs(Indicators::value('MACD',26,$metric,$bars))<1e-12,'Constant price produces zero '.$metric);
$prices=[10,11,13,12,16,14,18,17];$bars=array_map(fn($v)=>['close'=>$v],$prices);
// Independent hand recurrence: fast EMA(2), slow EMA(3), signal EMA(2).
$fast=10.5;$slow=(10+11+13)/3;$lines=[];
for($i=2;$i<count($prices);$i++){$fast=($fast+2*$prices[$i])/3;if($i>2)$slow=($slow+$prices[$i])/2;$lines[]=$fast-$slow;}
$sig=($lines[0]+$lines[1])/2;for($i=2;$i<count($lines);$i++)$sig=($sig+2*$lines[$i])/3;
$cfg=['fast_period'=>2,'signal_period'=>2];$m=end($lines);
foreach(['macd'=>$m,'signal'=>$sig,'histogram'=>$m-$sig] as $metric=>$expected)mc(abs(Indicators::value('MACD',3,$metric,$bars,$cfg)-$expected)<1e-12,'Custom-period '.$metric.' matches independent recurrence');
foreach([['fast_period'=>26],['signal_period'=>0],['fast_period'=>1.5],['signal_period'=>201]] as $bad){$failed=false;try{Indicators::validate(['enabled'=>true,'logic'=>'all','conditions'=>[array_replace($c,$bad)]]);}catch(InvalidArgumentException $e){$failed=true;}mc($failed,'Invalid MACD periods rejected');}
$failed=false;try{Indicators::value('MACD',26,'histogram',array_slice($bars,0,3));}catch(RuntimeException $e){$failed=true;}mc($failed,'Short history fails closed');
