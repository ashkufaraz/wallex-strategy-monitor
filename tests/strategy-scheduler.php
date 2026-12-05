<?php
declare(strict_types=1);
define('TEST_DATABASE',sys_get_temp_dir().'/scheduler-'.bin2hex(random_bytes(6)).'.sqlite');
register_shutdown_function(static function(){foreach(['','-wal','-shm'] as $suffix)@unlink(TEST_DATABASE.$suffix);});
require dirname(__DIR__).'/src/App.php';
function sc(bool $ok,string $why):void {if(!$ok)throw new RuntimeException($why);}
function denied(Closure $f):void {$failed=false;try{$f();}catch(Throwable $e){$failed=true;}sc($failed,'Expected rejection');http_response_code(200);}
$db=db();$db->exec("UPDATE users SET password_hash='synthetic-test-password' WHERE role='owner'");$user=(int)$db->query("SELECT id FROM users WHERE role='owner'")->fetchColumn();$now=time();
$token=StrategyScheduler::rotate($db,$user,$now)['token'];$identity=StrategyScheduler::authenticate($db,'Bearer '.$token,$now);
sc(!str_contains((string)$db->query('SELECT token_hash FROM strategy_scheduler_tokens')->fetchColumn(),$token),'Token stored as digest');
denied(fn()=>StrategyScheduler::authenticate($db,'Bearer wrong',$now));denied(fn()=>StrategyScheduler::authenticate($db,'Bearer '.$token,$now+91*86400));
$s=json_decode(file_get_contents(dirname(__DIR__).'/example-btc-short.json'),true,64,JSON_THROW_ON_ERROR);$s['id']='scheduler-test';$s['exchange']='nobitex';
$input=['request_id'=>'hour-1','strategy'=>$s];$calls=0;$market=function()use(&$calls){$calls++;};
$first=StrategyScheduler::upload($db,$identity,$input,$now,$market);$replay=StrategyScheduler::upload($db,$identity,$input,$now,$market);
sc($first['version']===$replay['version']&&$replay['replayed']&&$calls===1,'Same request replayed without saving or calling exchange');
$different=$input;$different['strategy']['name']='Different';denied(fn()=>StrategyScheduler::upload($db,$identity,$different,$now,$market));
$input['request_id']='hour-2';denied(fn()=>StrategyScheduler::upload($db,$identity,$input,$now,$market));
$input['expected_version']=$first['version'];$next=StrategyScheduler::upload($db,$identity,$input,$now,$market);sc($next['version']!==$first['version'],'Version checked update');
sc(count(StrategyScheduler::strategies($db,$user))===1,'Owned strategy listed');sc(StrategyScheduler::strategies($db,$user+1)===[],'Other owners excluded');
$foreign=$identity;$foreign['user_id']=$user+1;$input['request_id']='foreign';$input['expected_version']=$next['version'];denied(fn()=>StrategyScheduler::upload($db,$foreign,$input,$now,$market));
$replacement=StrategyScheduler::rotate($db,$user,$now)['token'];denied(fn()=>StrategyScheduler::authenticate($db,'Bearer '.$token,$now));
sc(StrategyScheduler::authenticate($db,'Bearer '.$replacement,$now)['user_id']===$user,'Rotated token works');
$db->exec("UPDATE users SET password_hash='changed' WHERE role='owner'");denied(fn()=>StrategyScheduler::authenticate($db,'Bearer '.$replacement,$now));
StrategyScheduler::revoke($db,$user);sc(!StrategyScheduler::status($db,$user)['configured'],'Revoked token removed');
$public=StrategyScheduler::publicIdentity($db);sc($public['user_id']===$user&&$public['public'],'Public identity uses the designated owner without a password or token');
$s['id']='public-upload-test';$a=StrategyScheduler::publicUpload($db,$s,$now,$market);$b=StrategyScheduler::publicUpload($db,$s,$now,$market);sc($a['version']===$b['version']&&$b['replayed'],'Raw JSON upload and automatic request ID replay');
sc($a['owner']['id']===$user,'Public upload assigned to the named owner');
$s['name']='Updated publicly';$c=StrategyScheduler::publicUpload($db,['strategy'=>$s],$now,$market);sc($c['version']!==$a['version'],'Public update without version accepted');
$d=StrategyScheduler::publicUpload($db,['strategy'=>$s],$now,$market);sc($d['replayed']&&$d['version']===$c['version'],'Public update retries do not restart monitoring');
$s['id']='bad-public';unset($s['stages']);denied(fn()=>StrategyScheduler::publicUpload($db,$s,$now,$market));
sc(StrategyScheduler::publicView($db)['service']==='strategy-upload','GET identifies the upload service instead of public panel data');
$s=json_decode(file_get_contents(dirname(__DIR__).'/example-btc-short.json'),true,64,JSON_THROW_ON_ERROR);$s['id']='public-without-market';$s['exchange']='nobitex';
MarketData::$factory=static function(){throw new RuntimeException('Market quota exhausted');};
$offline=StrategyScheduler::publicUpload($db,$s,$now);sc($offline['id']===$s['id'],'Public upload succeeds even when the exchange quota is exhausted');
echo "Strategy scheduler authentication, ownership, expiration, version checks, atomic replay and revocation passed. No exchange requests sent.\n";
