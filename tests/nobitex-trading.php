<?php
define('NOBITEX_TEST_KEY_PATH',sys_get_temp_dir().'/nobitex-key-'.bin2hex(random_bytes(8)));
register_shutdown_function(static function(){@unlink(NOBITEX_TEST_KEY_PATH);});
require dirname(__DIR__).'/src/NobitexTrading.php';
function nt(bool $ok):void{if(!$ok)throw new RuntimeException('Trading regression failed');}
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE alerts(id INTEGER PRIMARY KEY)');
nt(NobitexTrading::view($db,1)['allocation_pct']===5.0);
foreach([0,11,1.5] as $n){$rejected=false;try{NobitexTrading::save($db,1,['leverage'=>$n]);}catch(InvalidArgumentException $e){$rejected=true;}nt($rejected);}
NobitexTrading::save($db,1,['allocation_pct'=>5,'leverage'=>10]);nt(NobitexTrading::view($db,1)['leverage']===10);
nt(NobitexTrading::reserve($db,1,1,'BTCUSDT',[]));nt(!NobitexTrading::reserve($db,1,2,'BTCUSDT',[]));nt(!NobitexTrading::reserve($db,1,1,'XAUTUSDT',[]));nt(NobitexTrading::reserve($db,2,2,'BTCUSDT',[]));
$seed=random_bytes(32);$headers=NobitexTrading::signedHeaders('public',base64_encode($seed),'POST','/example','{}',123);
$sig=base64_decode(strtr(substr($headers[1],19),'-_','+/'));nt(sodium_crypto_sign_verify_detached($sig,'123POST/example{}',sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed))));
echo "Trading settings, bounds, symbol reservation and Ed25519 signature passed.\n";
$alert=['exchange'=>'nobitex','symbol'=>'BTCUSDT','action'=>'LONG','trade'=>['entry'=>['price'=>100],'stop_loss'=>90,'take_profits'=>[120]]];
$p=NobitexTrading::plan($alert,1000,5,10,'collateral');nt($p['collateral']===50.0&&$p['notional']===500.0);
$p=NobitexTrading::plan($alert,1000,5,10,'notional');nt($p['notional']===50.0&&$p['collateral']===5.0);
foreach(['entry_conditions_only','scanner_pattern','notification_test','cancelled'] as $type){$bad=$alert;$bad['type']=$type;$rejected=false;try{NobitexTrading::plan($bad,1000,5,1,'notional');}catch(InvalidArgumentException $e){$rejected=true;}nt($rejected);}
echo "Both sizing policies and non-entry alert rejection passed.\n";
$credentials=['public_key'=>'public-test','private_key'=>base64_encode($seed)];$sealed=NobitexTrading::seal($credentials);nt(NobitexTrading::open($sealed)===$credentials);nt(!str_contains($sealed,$credentials['private_key']));nt(NobitexTrading::seal($credentials)!==$sealed);
NobitexTrading::save($db,3,['public_key'=>'public-test','private_key'=>base64_encode($seed)]);$view=NobitexTrading::view($db,3);nt($view['has_credentials']&&!$view['enabled']&&!isset($view['credentials']));
$blocked=false;try{NobitexTrading::save($db,3,['enabled'=>true,'acknowledge_native_oco'=>true]);}catch(InvalidArgumentException $e){$blocked=true;}nt($blocked);
$db->exec('INSERT INTO alerts VALUES(99)');$db->prepare('UPDATE nobitex_trading_control SET last_checked=? WHERE user_id=3')->execute([time()]);$cipher=$db->query('SELECT credentials FROM nobitex_trading_settings WHERE user_id=3')->fetchColumn();$db->prepare('INSERT INTO nobitex_trading_verified(user_id,fingerprint,checked) VALUES(?,?,?)')->execute([3,hash('sha256',$cipher),time()]);
NobitexTrading::save($db,3,['enabled'=>true,'acknowledge_native_oco'=>true]);nt((int)$db->query('SELECT start_alert FROM nobitex_trading_control WHERE user_id=3')->fetchColumn()===99);
nt(NobitexTrading::reserve($db,3,100,'BTCUSDT',[]));$blocked=false;try{NobitexTrading::save($db,3,['remove_credentials'=>true]);}catch(InvalidArgumentException $e){$blocked=true;}nt($blocked);
echo "Encrypted storage, fresh activation, historical cutoff and active-key removal checks passed.\n";
$saved=NobitexTrading::save($db,4,['public_key'=>'test-public','private_key'=>base64_encode($seed),'enabled'=>true,'save_only'=>true]);nt($saved['has_credentials']&&!$saved['enabled']);
$bad=$alert;$bad['trade']['stop_loss_limit_price']=90;$p=NobitexTrading::plan($bad,1000,5,1,'collateral');nt($p['stop_loss_limit_price']===90.0&&$p['collateral']===50.0);
$bad['trade']['stop_loss_limit_price']=91;$blocked=false;try{NobitexTrading::plan($bad,1000,5,1,'collateral');}catch(InvalidArgumentException $e){$blocked=true;}nt($blocked);
$bad=$alert;$bad['action']='SHORT';$bad['trade']=['entry'=>['price'=>100],'stop_loss'=>110,'stop_loss_limit_price'=>110,'take_profits'=>[80]];nt(NobitexTrading::plan($bad,1000,5,1,'collateral')['stop_loss_limit_price']===110.0);
echo "Saving before scheduler startup and long/short stop limit validation passed.\n";
nt(NobitexTrading::view($db,3)['connection_verified']);
$message='';try{NobitexTrading::save($db,4,['enabled'=>true]);}catch(InvalidArgumentException $e){$message=$e->getMessage();}nt(str_contains($message,'OCO'));
$message='';try{NobitexTrading::save($db,5,['enabled'=>true,'acknowledge_native_oco'=>true]);}catch(InvalidArgumentException $e){$message=$e->getMessage();}nt(str_contains($message,'API Key'));
require_once dirname(__DIR__).'/src/NobitexAutoTrader.php';
$readOnly=new NobitexPrivateClient($credentials,static function($method,$path){if($path==='/v2/wallets')$result=['status'=>'ok','wallets'=>['USDT'=>['balance'=>'0','blocked'=>'0']]];elseif(str_starts_with($path,'/positions/list'))$result=['status'=>'ok','positions'=>[],'hasNext'=>false];else throw new RuntimeException('Unexpected non-read-only verification call');return ['status'=>200,'body'=>json_encode($result)];});
$verification=NobitexTrading::verify($db,4,$readOnly);nt($verification['settings']['connection_verified']&&$verification['available_margin_usdt']===0.0&&!$verification['settings']['enabled']);
echo "Distinct activation errors and read-only empty-wallet connection test passed.\n";
