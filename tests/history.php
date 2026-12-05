<?php
define('TEST_DATABASE', ':memory:');
require dirname(__DIR__).'/src/App.php';
require dirname(__DIR__).'/src/AlertHistory.php';
function historyCheck(bool $value,string $label):void {if(!$value)throw new RuntimeException('FAIL '.$label);echo "PASS $label\n";}
$s=json_decode(file_get_contents(dirname(__DIR__).'/example-btc-short.json'),true);
$state=encode(Strategy::fresh($s,100));
db()->prepare('INSERT INTO strategies VALUES(?,?,?,?)')->execute([$s['id'],'v1',encode($s),$state]);
setSetting('interval','30');
for($i=1;$i<=105;$i++){db()->exec('UPDATE alerts SET created=created-1800');recordAlert($s,'v1','price',$i,75000);}
historyCheck((int)db()->query('SELECT COUNT(*) FROM strategy_outcomes')->fetchColumn()===105,'each alert has a tracked outcome before deletion');
historyCheck(deleteAlertHistory('delete_alert',50)===1,'single alert removed');
historyCheck((int)db()->query('SELECT COUNT(*) FROM strategy_outcomes WHERE alert_id=50')->fetchColumn()===0,'single deletion removes its outcome atomically');
historyCheck((int)db()->query('SELECT COUNT(*) FROM alerts')->fetchColumn()===104,'other alerts retained');
historyCheck(deleteAlertHistory('delete_alert',50)===0,'repeated delete harmless');
foreach([null,0,-1,'1',1.5,[],true] as $id){$bad=false;try{deleteAlertHistory('clear_alerts',$id);}catch(InvalidArgumentException $e){$bad=true;}historyCheck($bad,'invalid deletion ID rejected');}
historyCheck(deleteAlertHistory('clear_alerts',104)===103,'clear includes history beyond latest 100');
historyCheck((int)db()->query('SELECT COUNT(*) FROM strategy_outcomes')->fetchColumn()===1,'bulk deletion removes only outcomes for deleted alerts');
historyCheck(deleteAlertHistory('delete_alert',105,PHP_INT_MAX)===0&&(int)db()->query('SELECT COUNT(*) FROM strategy_outcomes')->fetchColumn()===1,'unauthorized deletion preserves alert outcome');
historyCheck((int)db()->query('SELECT id FROM alerts')->fetchColumn()===105,'new alert after cutoff retained');
historyCheck(db()->query('SELECT state FROM strategies')->fetchColumn()===$state&&setting('interval')==='30','strategy state and settings unchanged');
deleteAlertHistory('clear_alerts',105);
recordAlert($s,'v1','price',106,75000);
historyCheck((int)db()->query('SELECT id FROM alerts')->fetchColumn()>105,'alert IDs remain increasing after clear');

$row=['id'=>$s['id'],'version'=>'v1'];
historyCheck(strategyLastSignal($row)['payload']['event_time']===106,'last entry signal survives later evaluation cycles');
recordAlert($s,'v1','cancelled:price',107,76000,'cancelled');
historyCheck(strategyLastSignal($row)['payload']['event_time']===106,'cancellation does not replace last entry signal');
historyCheck(strategyLastSignal(['id'=>$s['id'],'version'=>'v2'])===null,'previous strategy version is not shown as a new entry');

$lastId=(int)db()->query('SELECT MAX(id) FROM alerts')->fetchColumn();
archiveAlert($lastId,true);
historyCheck(count(alertHistory(true))===1&&alertHistory(true)[0]['id']===$lastId,'archive moves alert into persistent archive');
historyCheck(count(alertHistory(false))===1,'active history excludes archived alert');
archiveAlert($lastId,true);
historyCheck(count(alertHistory(true))===1,'repeated archive is idempotent');
archiveAlert($lastId,false);
historyCheck(count(alertHistory(true))===0&&count(alertHistory(false))===2,'restore returns alert to current history');
archiveAlert($lastId,true);
$signalId=(int)db()->query('SELECT MIN(id) FROM alerts')->fetchColumn();
historyCheck((int)db()->query('SELECT COUNT(*) FROM strategy_outcomes WHERE alert_id='.$signalId)->fetchColumn()===1,'signal outcome exists before archiving');
archiveAlert($signalId,true);
historyCheck(deleteAlertHistory('clear_alerts',$lastId)===0&&(int)db()->query('SELECT COUNT(*) FROM strategy_outcomes WHERE alert_id='.$signalId)->fetchColumn()===1,'archiving preserves outcomes during bulk deletion');
historyCheck(deleteAlertHistory('delete_alert',$signalId)===1&&(int)db()->query('SELECT COUNT(*) FROM strategy_outcomes WHERE alert_id='.$signalId)->fetchColumn()===0,'explicitly deleting archived alert removes its outcome');
$q=db()->prepare('INSERT INTO alerts(unique_key,created,payload) VALUES(?,?,?)');
foreach(['bulk-outcome-1','bulk-outcome-2','bulk-outcome-new'] as $key){$q->execute([$key,time(),encode(['strategy_id'=>$s['id']])]);$ids[]=(int)db()->lastInsertId();}
$owner=(int)db()->query("SELECT id FROM users WHERE role='owner'")->fetchColumn();
foreach($ids as $id){db()->prepare('INSERT OR REPLACE INTO alert_owners VALUES(?,?)')->execute([$id,$owner]);db()->prepare('INSERT INTO strategy_outcomes(alert_id,strategy_id,exchange,symbol,cohort,started,snapshot,state) VALUES(?,?,?,?,?,?,?,?)')->execute([$id,$s['id'],'wallex','BTCUSDT','confirmed',time(),'{}','{}']);}
archiveAlert($ids[0],true);
historyCheck(deleteAlertHistory('clear_outcome_alerts',$ids[1],$owner+100)===0,'bulk outcome deletion rejects another owner');
historyCheck(deleteAlertHistory('clear_outcome_alerts',$ids[1],$owner)===2,'bulk outcome deletion includes archived outcomes');
historyCheck((int)db()->query('SELECT count(*) FROM strategy_outcomes WHERE alert_id='.$ids[2])->fetchColumn()===1,'bulk outcome cutoff preserves newly arriving alerts');
