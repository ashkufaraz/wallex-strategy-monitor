<?php
declare(strict_types=1);
// Short-lived owner provisioning. No activation or exchange order operations.
if(time()>__EXPIRES__||!hash_equals('__TOKEN_HASH__',hash('sha256',$_SERVER['HTTP_X_SETUP_TOKEN']??''))){http_response_code(404);exit;}
header('Content-Type: application/json');header('Cache-Control: no-store');
require_once __DIR__.'/src/App.php';
$keyFile=__DIR__.'/data/trading-setup-__TOKEN_HASH__.key';
function setupProcess(array $command,string $input=''):array {
 if(!function_exists('proc_open'))throw new RuntimeException('Server process execution is unavailable');
 $p=proc_open($command,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,__DIR__);if(!is_resource($p))throw new RuntimeException('Cannot start server maintenance command');fwrite($pipes[0],$input);fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);return ['code'=>proc_close($p),'out'=>$out,'err'=>$err];
}
function setupCron():array {$r=setupProcess(['crontab','-l']);if($r['code']!==0&&(!str_contains(strtolower($r['err']),'no crontab')||$r['out']!==''))throw new RuntimeException('Cannot read the server crontab');return $r;}
try {
 $q=db()->prepare("SELECT id FROM users WHERE email=? AND role='owner'");$q->execute(['ashkufaraz@gmail.com']);$user=(int)$q->fetchColumn();if(!$user)throw new RuntimeException('Designated owner unavailable');
 if(!function_exists('sodium_crypto_box_keypair'))throw new RuntimeException('Server sodium extension is unavailable');
 if(!is_file($keyFile)){file_put_contents($keyFile,sodium_crypto_box_keypair(),LOCK_EX);@chmod($keyFile,0600);}
 $pair=file_get_contents($keyFile);$input=$_SERVER['REQUEST_METHOD']==='POST'?json_decode(file_get_contents('php://input'),true,32,JSON_THROW_ON_ERROR):[];$operation=$input['operation']??'status';$extra=[];
 if($operation==='save_credentials'){
  $sealed=base64_decode((string)($input['ciphertext']??''),true);$plain=$sealed===false?false:sodium_crypto_box_seal_open($sealed,$pair);if($plain===false)throw new RuntimeException('Invalid encrypted setup payload');$credentials=json_decode($plain,true,16,JSON_THROW_ON_ERROR);sodium_memzero($plain);
  NobitexTrading::save(db(),$user,['public_key'=>$credentials['public_key']??'','private_key'=>$credentials['private_key']??'','allocation_pct'=>5,'leverage'=>1,'save_only'=>true]);unset($credentials);$extra['credentials_saved']=true;
 }elseif($operation==='verify'){$extra['connection']=NobitexTrading::verify(db(),$user);}
 elseif($operation==='install_scheduler'){
  $cron=setupCron();$lineMarker='# wallex-nobitex-trading';$php=null;
  foreach(array_unique(array_merge([PHP_BINDIR.'/php','/usr/local/bin/php','/usr/bin/php'],glob('/opt/cpanel/ea-php*/root/usr/bin/php')?:[])) as $candidate){if(!is_executable($candidate))continue;$test=setupProcess([$candidate,'-r','echo PHP_SAPI==="cli"&&extension_loaded("sodium")&&extension_loaded("pdo_sqlite")&&extension_loaded("curl")?"ready":"missing";']);if($test['code']===0&&$test['out']==='ready'){$php=$candidate;break;}}
  if(!$php)throw new RuntimeException('A CLI PHP with sodium, curl and pdo_sqlite is unavailable');
  if(!str_contains($cron['out'],$lineMarker)){
   $line='* * * * * '.escapeshellarg($php).' '.escapeshellarg(__DIR__.'/trading.php').' minute >> '.escapeshellarg(__DIR__.'/data/trading-cron.log').' 2>&1 '.$lineMarker;
   $result=setupProcess(['crontab','-'],rtrim($cron['out'])."\n".$line."\n");if($result['code']!==0)throw new RuntimeException('Server rejected the trading crontab entry');
  }
  $extra['scheduler_installed']=str_contains(setupCron()['out'],$lineMarker);
 }elseif($operation==='finish'){@unlink($keyFile);@unlink(__FILE__);echo encode(['ok'=>true,'removed'=>true]);exit;}
 elseif($operation!=='status')throw new RuntimeException('Unsupported setup operation');
 try{$extra['cron_configured']=str_contains(setupCron()['out'],'# wallex-nobitex-trading');}catch(Throwable $e){$extra['cron_configured']=false;$extra['cron_error']=$e->getMessage();}
 echo encode(['ok'=>true,'public_key'=>base64_encode(sodium_crypto_box_publickey($pair)),'settings'=>NobitexTrading::view(db(),$user),'server_heartbeat'=>(int)setting('heartbeat','0')]+$extra);
}catch(Throwable $e){http_response_code(400);echo encode(['ok'=>false,'error'=>$e->getMessage()]);}
