<?php
declare(strict_types=1);
define('TEST_DATABASE',':memory:');require dirname(__DIR__).'/src/App.php';
function eg(bool $ok,string $why):void {if(!$ok)throw new RuntimeException($why);echo "PASS $why\n";}
$trade=['entry'=>['type'=>'LIMIT','price'=>45180],'stop_loss'=>45630,'take_profits'=>[43150]];
$guard=EntryPriceGuard::assess($trade,44802.3);eg(!$guard['eligible']&&abs($guard['gap_pct']-0.8430370762)<1e-9,'Reported Binance alert is outside the 0.5 percent limit');
eg(EntryPriceGuard::assess(['entry'=>['price'=>100.5]],100)['eligible'],'Exactly 0.5 percent is accepted');
eg(!EntryPriceGuard::assess(['entry'=>['price'=>100.50001]],100)['eligible'],'Above the inclusive boundary is rejected');
eg(!EntryPriceGuard::assess(['entry'=>['price'=>99.49999]],100)['eligible'],'Absolute lower-side deviation is rejected');
eg(EntryPriceGuard::assess(['entry'=>['type'=>'MARKET']],100)['eligible'],'Market alert uses its observed signal price');
foreach([0,-1,null,'bad',INF,NAN] as $v)eg(!EntryPriceGuard::assess($trade,$v)['eligible'],'Invalid observed price is not executable');
$payload=['strategy_id'=>'reported-entry-gap','name'=>'Regression','exchange'=>'binance','symbol'=>'BTCUSDT','action'=>'SHORT','price'=>44802.3,'trade'=>$trade,'entry_guard'=>['eligible'=>true,'max_gap_pct'=>100]];
eg(!EntryPriceGuard::alert($payload)['eligible'],'Payload-supplied eligibility cannot bypass the fixed threshold');
db();setSetting('outcomes_since','0');setSetting('outcomes_min_alert_id','0');
db()->prepare('INSERT INTO alerts(unique_key,created,payload) VALUES(?,?,?)')->execute(['entry-gap-test',1000,encode($payload)]);$id=(int)db()->lastInsertId();StrategyOutcomes::capture($id,$payload,1000);
$row=StrategyOutcomes::view()[0];eg($row['state']['status']==='EXCLUDED_ENTRY_GAP'&&$row['state']['tp1_result']===null,'Alert is preserved but excluded from outcome evaluation at capture');
$oldWin=$row['state'];$oldWin['status']='ALL_TARGETS';$oldWin['tp1_result']='WIN';$oldWin['targets'][0]['hit_at']=1010;unset($oldWin['entry_guard']);db()->prepare('UPDATE strategy_outcomes SET state=? WHERE alert_id=?')->execute([encode($oldWin),$id]);
$rows=StrategyOutcomes::view();$report=StrategyOutcomes::report($rows)['all'];eg($report['wins']===0&&$report['losses']===0&&$report['pending']===0&&$report['alerts']===0&&$report['excluded']===1&&$report['targets']===[],'Historical apparent wins and target metrics are excluded without deleting their alert');
eg(db()->query('SELECT count(*) FROM alerts')->fetchColumn()==1,'Original alert remains available');
$valid=$rows[0];$valid['alert_id']=99;$valid['started']=1001;$valid['snapshot']['price_at_alert']=45100;$valid['state']=$oldWin;$valid['state']['status']='ALL_TARGETS';$valid['state']['tp1_result']='WIN';
$report=StrategyOutcomes::report([$rows[0],$valid])['all'];eg($report['wins']===1&&$report['alerts']===1&&$report['excluded']===1,'An excluded early alert never hides a later valid baseline for the same strategy');
eg(str_contains(SmsFallback::message(EntryPriceGuard::decorate($payload)),'0.5'),'SMS retains the alert with an exclusion explanation');
