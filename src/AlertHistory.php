<?php
declare(strict_types=1);
require_once __DIR__.'/EntryPriceGuard.php';

function archiveAlert(int $id,bool $archived):void {
 if($id<1)throw new InvalidArgumentException('Invalid alert ID');
 if($archived){
  $q=db()->prepare('INSERT OR IGNORE INTO alert_archives(alert_id) SELECT id FROM alerts WHERE id=?');$q->execute([$id]);
 }else{db()->prepare('DELETE FROM alert_archives WHERE alert_id=?')->execute([$id]);}
}
function alertHistory(bool $archived):array {
 $q=db()->prepare('SELECT a.*,EXISTS(SELECT 1 FROM alert_archives x WHERE x.alert_id=a.id) AS archived FROM alerts a WHERE EXISTS(SELECT 1 FROM alert_archives x WHERE x.alert_id=a.id)=? ORDER BY a.id DESC LIMIT 100');
 $q->bindValue(1,(int)$archived,PDO::PARAM_INT);$q->execute();$items=[];
 foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r)$items[]=['id'=>(int)$r['id'],'created'=>(int)$r['created'],'archived'=>(bool)$r['archived'],'can_manage'=>ownsAlert((int)$r['id']),'payload'=>EntryPriceGuard::decorate(array_replace(['exchange'=>'wallex','strategy_created_at'=>null],json_decode($r['payload'],true)))];
 return $items;
}

function deleteAlertHistory(string $action,mixed $id,?int $ownerId=null):int {
 if(!is_int($id)||$id<1) throw new InvalidArgumentException('Invalid alert ID');
 $sql=match($action){
  'delete_alert'=>'DELETE FROM alerts WHERE id=?',
  'clear_alerts'=>'DELETE FROM alerts WHERE id<=? AND id NOT IN (SELECT alert_id FROM alert_archives)',
  'clear_outcome_alerts'=>'DELETE FROM alerts WHERE id<=? AND id IN (SELECT alert_id FROM strategy_outcomes)',
  default=>throw new InvalidArgumentException('Unknown alert history action')
 };
 $params=[$id];if($ownerId!==null){$sql.=' AND id IN (SELECT alert_id FROM alert_owners WHERE user_id=?)';$params[]=$ownerId;}
 $q=db()->prepare($sql);$q->execute($params);$count=$q->rowCount();
 db()->exec('DELETE FROM alert_archives WHERE alert_id NOT IN (SELECT id FROM alerts)');return $count;
}
