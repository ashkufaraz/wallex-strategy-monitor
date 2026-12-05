<?php
declare(strict_types=1);

// This token can upload strategies, never call exchange trading endpoints.
final class StrategyScheduler {
 static function publicIdentity(PDO $db):array {
  self::migrate($db);$q=$db->prepare("SELECT id,name FROM users WHERE email=? AND role='owner'");$q->execute(['ashkufaraz@gmail.com']);$owner=$q->fetch(PDO::FETCH_ASSOC);
  if(!$owner)throw new RuntimeException('Default strategy owner is unavailable');
  return ['user_id'=>(int)$owner['id'],'name'=>$owner['name'],'public'=>true,'token_hash'=>hash('sha256','public-strategy-owner:'.$owner['id'])];
 }
 static function publicUpload(PDO $db,array $input,int $now,?Closure $marketCheck=null):array {
  $identity=self::publicIdentity($db);
  if(isset($input['strategy_version']))$input=['strategy'=>$input];
  if(!array_key_exists('request_id',$input))$input['request_id']='auto-'.hash('sha256',encode($input));
  // Uploading valid JSON must not depend on exchange availability or quote quota.
  // The monitoring/execution pipeline checks the actual market before acting.
  return self::upload($db,$identity,$input,$now,$marketCheck??static function(array $strategy):void {})+['owner'=>['id'=>$identity['user_id'],'name'=>$identity['name']]];
 }
 static function publicView(PDO $db):array {
  $identity=self::publicIdentity($db);return ['ok'=>true,'service'=>'strategy-upload','authentication'=>'none','interval_seconds'=>3600,'owner'=>['id'=>$identity['user_id'],'name'=>$identity['name']],'strategies'=>self::strategies($db,$identity['user_id'])];
 }
 static function migrate(PDO $db):void {
  $db->exec('CREATE TABLE IF NOT EXISTS strategy_scheduler_tokens(user_id INTEGER PRIMARY KEY,token_hash TEXT NOT NULL UNIQUE,password_version TEXT NOT NULL,created INTEGER NOT NULL,expires INTEGER NOT NULL,last_used INTEGER NOT NULL DEFAULT 0); CREATE TABLE IF NOT EXISTS strategy_scheduler_requests(token_hash TEXT NOT NULL,request_id TEXT NOT NULL,body_hash TEXT NOT NULL,result TEXT NOT NULL,created INTEGER NOT NULL,PRIMARY KEY(token_hash,request_id));');
 }
 static function status(PDO $db,int $user):array {
  self::migrate($db);$q=$db->prepare('SELECT created,expires,last_used FROM strategy_scheduler_tokens WHERE user_id=?');$q->execute([$user]);$r=$q->fetch(PDO::FETCH_ASSOC);
  return ['configured'=>(bool)$r,'active'=>$r&&(int)$r['expires']>time(),'token'=>$r?:null,'upload_url'=>'api.php?strategy_scheduler=1','interval_seconds'=>3600];
 }
 static function rotate(PDO $db,int $user,int $now):array {
  self::migrate($db);$q=$db->prepare("SELECT password_hash FROM users WHERE id=? AND role='owner' AND password_hash IS NOT NULL");$q->execute([$user]);$password=$q->fetchColumn();if(!$password)throw new RuntimeException('Active owner account required');
  $token='ss_'.bin2hex(random_bytes(32));$db->prepare('INSERT INTO strategy_scheduler_tokens(user_id,token_hash,password_version,created,expires,last_used) VALUES(?,?,?,?,?,0) ON CONFLICT(user_id) DO UPDATE SET token_hash=excluded.token_hash,password_version=excluded.password_version,created=excluded.created,expires=excluded.expires,last_used=0')->execute([$user,hash('sha256',$token),hash('sha256',$password),$now,$now+90*86400]);
  $db->prepare('DELETE FROM strategy_scheduler_requests WHERE created<?')->execute([$now-90*86400]);return ['token'=>$token,'expires'=>$now+90*86400];
 }
 static function revoke(PDO $db,int $user):void {self::migrate($db);$db->prepare('DELETE FROM strategy_scheduler_tokens WHERE user_id=?')->execute([$user]);}
 static function authenticate(PDO $db,string $header,int $now):array {
  self::migrate($db);if(!preg_match('/^Bearer (ss_[a-f0-9]{64})$/D',$header,$m)){http_response_code(401);throw new RuntimeException('Invalid scheduler token');}
  $hash=hash('sha256',$m[1]);$q=$db->prepare("SELECT t.*,u.password_hash FROM strategy_scheduler_tokens t JOIN users u ON u.id=t.user_id WHERE t.token_hash=? AND t.expires>? AND u.role='owner' AND u.password_hash IS NOT NULL");$q->execute([$hash,$now]);$r=$q->fetch(PDO::FETCH_ASSOC);
  if(!$r||!hash_equals($r['password_version'],hash('sha256',$r['password_hash']))){http_response_code(401);throw new RuntimeException('Scheduler token expired or revoked');}
  $db->prepare('UPDATE strategy_scheduler_tokens SET last_used=? WHERE user_id=?')->execute([$now,$r['user_id']]);return ['user_id'=>(int)$r['user_id'],'token_hash'=>$hash];
 }
 static function strategies(PDO $db,int $user):array {
  $q=$db->prepare('SELECT s.id,s.version,s.config FROM strategies s JOIN strategy_owners o ON o.strategy_id=s.id WHERE o.user_id=? ORDER BY s.id');$q->execute([$user]);return array_map(fn($r)=>['id'=>$r['id'],'version'=>$r['version'],'strategy'=>json_decode($r['config'],true,64,JSON_THROW_ON_ERROR)],$q->fetchAll(PDO::FETCH_ASSOC));
 }
 static function upload(PDO $db,array $identity,array $input,int $now,?Closure $marketCheck=null):array {
  $request=$input['request_id']??null;if(!is_string($request)||!preg_match('/^[A-Za-z0-9_-]{1,100}$/D',$request))throw new InvalidArgumentException('request_id must contain 1..100 letters, digits, underscores or hyphens');
  if(!is_array($input['strategy']??null))throw new InvalidArgumentException('strategy object is required');
  $expected=$input['expected_version']??null;if($expected!==null&&(!is_string($expected)||!preg_match('/^[a-f0-9]{24}$/D',$expected)))throw new InvalidArgumentException('Invalid expected_version');
  $hash=hash('sha256',encode($input));
  $lock=fopen(dirname(__DIR__).'/data/strategy-scheduler.lock','c');if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)){if($lock)fclose($lock);http_response_code(503);throw new RuntimeException('Strategy upload busy; retry with the same request_id');}
  try{
   $q=$db->prepare('SELECT body_hash,result FROM strategy_scheduler_requests WHERE token_hash=? AND request_id=?');$q->execute([$identity['token_hash'],$request]);$prior=$q->fetch(PDO::FETCH_ASSOC);
   if($prior){if(!hash_equals($prior['body_hash'],$hash)){http_response_code(409);throw new RuntimeException('request_id already used with a different payload');}return json_decode($prior['result'],true,64,JSON_THROW_ON_ERROR)+['replayed'=>true];}
   $s=Strategy::validate($input['strategy']);$s['enabled']=true;$s['exchange']=MarketScope::exchange($s['exchange']??'wallex');
   $q=$db->prepare('SELECT s.version,o.user_id FROM strategies s LEFT JOIN strategy_owners o ON o.strategy_id=s.id WHERE s.id=?');$q->execute([$s['id']]);$old=$q->fetch(PDO::FETCH_ASSOC);
   if($old&&$expected===null&&!empty($identity['public']))$expected=$old['version'];
   if($old&&((int)$old['user_id']!==$identity['user_id']||$old['version']!==$expected)){http_response_code(409);throw new RuntimeException('Strategy ownership or version changed; reload your strategies');}
   if($marketCheck)$marketCheck($s);else MarketData::provider($s['exchange'])->price($s['symbol']);
   return StrategyStore::save($s,$identity['user_id'],$expected,$now,function(array $result)use($db,$identity,$request,$hash,$now){$db->prepare('INSERT INTO strategy_scheduler_requests VALUES(?,?,?,?,?)')->execute([$identity['token_hash'],$request,$hash,encode($result),$now]);});
  }finally{flock($lock,LOCK_UN);fclose($lock);}
 }
}
