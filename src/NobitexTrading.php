<?php
declare(strict_types=1);
require_once __DIR__.'/EntryPriceGuard.php';

// Private trading credentials never enter the public market-data provider.
final class NobitexTrading {
 static function migrate(PDO $db):void {
  $db->exec('CREATE TABLE IF NOT EXISTS nobitex_trading_settings(user_id INTEGER PRIMARY KEY, allocation_pct REAL NOT NULL DEFAULT 5, leverage INTEGER NOT NULL DEFAULT 1, credentials TEXT, updated INTEGER NOT NULL); CREATE TABLE IF NOT EXISTS nobitex_trade_intents(id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER NOT NULL,alert_id INTEGER NOT NULL,symbol TEXT NOT NULL,status TEXT NOT NULL,payload TEXT NOT NULL,created INTEGER NOT NULL,UNIQUE(user_id,alert_id));');
  $db->exec('CREATE TABLE IF NOT EXISTS nobitex_trading_control(user_id INTEGER PRIMARY KEY,enabled INTEGER NOT NULL DEFAULT 0,start_alert INTEGER NOT NULL DEFAULT 0,last_checked INTEGER NOT NULL DEFAULT 0,error TEXT); CREATE INDEX IF NOT EXISTS nobitex_intent_user ON nobitex_trade_intents(user_id,id);');
  $db->exec('CREATE TABLE IF NOT EXISTS nobitex_trading_verified(user_id INTEGER PRIMARY KEY,fingerprint TEXT NOT NULL,checked INTEGER NOT NULL)');
  $db->exec('CREATE TABLE IF NOT EXISTS nobitex_trade_presentation(intent_id INTEGER PRIMARY KEY,archived INTEGER NOT NULL DEFAULT 0,deleted INTEGER NOT NULL DEFAULT 0)');
  $columns=$db->query('PRAGMA table_info(nobitex_trading_verified)')->fetchAll(PDO::FETCH_COLUMN,1);if(!in_array('available_usdt',$columns,true))$db->exec('ALTER TABLE nobitex_trading_verified ADD COLUMN available_usdt REAL');
  // All nonterminal states, including uncertain requests, reserve their symbol.
  $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS nobitex_one_symbol_v2 ON nobitex_trade_intents(user_id,symbol) WHERE status NOT IN ('CLOSED','CANCELLED','SKIPPED','REJECTED')");
 }
 static function masterKey():string {
  $path=PHP_SAPI==='cli'&&defined('NOBITEX_TEST_KEY_PATH')?NOBITEX_TEST_KEY_PATH:dirname(__DIR__).'/data/nobitex-trading.key';
  if(!is_file($path)){
   $f=@fopen($path,'x');
   if($f){try{if(fwrite($f,random_bytes(32))!==32)throw new RuntimeException('Cannot persist encryption key');fflush($f);}finally{fclose($f);}@chmod($path,0600);}
  }
  $key=@file_get_contents($path);if(!is_string($key)||strlen($key)!==32)throw new RuntimeException('Trading encryption key unavailable');return $key;
 }
 static function historyAction(PDO $db,int $user,int $id,string $operation):void {
  $lock=fopen(dirname(__DIR__).'/data/nobitex-trading.lock','c');if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)){if($lock)fclose($lock);throw new RuntimeException('Trading check is in progress; retry saving shortly');}
  try{self::historyActionLocked($db,$user,$id,$operation);}finally{flock($lock,LOCK_UN);fclose($lock);}
 }
 private static function historyActionLocked(PDO $db,int $user,int $id,string $operation):void {
  self::migrate($db);if($id<1||!in_array($operation,['archive','restore','delete'],true))throw new InvalidArgumentException('درخواست مدیریت سابقه معتبر نیست.');
  $q=$db->prepare('SELECT t.* FROM nobitex_trade_intents t LEFT JOIN nobitex_trade_presentation p ON p.intent_id=t.id WHERE t.id=? AND t.user_id=? AND coalesce(p.deleted,0)=0');$q->execute([$id,$user]);$row=$q->fetch(PDO::FETCH_ASSOC);
  if(!$row)throw new InvalidArgumentException('سابقه در دسترس نیست.');
  $payload=json_decode($row['payload'],true);
  if($operation==='restore'&&!empty($payload['archive_requested_at'])&&!in_array($row['status'],['CLOSED','CANCELLED','SKIPPED','REJECTED'],true))throw new InvalidArgumentException('بستن معامله برای بایگانی در حال انجام است.');
  if($operation==='archive'&&!in_array($row['status'],['CLOSED','CANCELLED','SKIPPED','REJECTED'],true)){
   require_once __DIR__.'/NobitexAutoTrader.php';NobitexArchive::request($db,$row);return;
  }
  $terminal="status IN ('CLOSED','CANCELLED','SKIPPED','REJECTED')";
  $sql="INSERT INTO nobitex_trade_presentation(intent_id,archived,deleted) SELECT id,?,? FROM nobitex_trade_intents WHERE id=? AND user_id=? AND NOT EXISTS(SELECT 1 FROM nobitex_trade_presentation p WHERE p.intent_id=id AND p.deleted=1)";
  if($operation==='delete')$sql.=' AND '.$terminal;
  $sql.=' ON CONFLICT(intent_id) DO UPDATE SET archived=excluded.archived,deleted=excluded.deleted';
  $q=$db->prepare($sql);$q->execute([(int)($operation==='archive'),(int)($operation==='delete'),$id,$user]);
  if(!$q->rowCount())throw new InvalidArgumentException('سابقه در دسترس نیست یا معامله هنوز باز / حل‌نشده است؛ حذف آن مجاز نیست.');
 }
 static function seal(array $credentials):string {
  if(!function_exists('sodium_crypto_secretbox'))throw new RuntimeException('PHP sodium extension is required for encrypted API credentials');
  $nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
  return base64_encode($nonce.sodium_crypto_secretbox(json_encode($credentials,JSON_THROW_ON_ERROR),$nonce,self::masterKey()));
 }
 static function open(string $cipher):array {
  $bytes=base64_decode($cipher,true);if($bytes===false||strlen($bytes)<40)throw new RuntimeException('Invalid credentials envelope');
  $plain=sodium_crypto_secretbox_open(substr($bytes,24),substr($bytes,0,24),self::masterKey());
  if($plain===false)throw new RuntimeException('Cannot decrypt trading credentials');return json_decode($plain,true,512,JSON_THROW_ON_ERROR);
 }
 static function view(PDO $db,int $user):array {
  self::migrate($db);$q=$db->prepare('SELECT allocation_pct,leverage,credentials FROM nobitex_trading_settings WHERE user_id=?');$q->execute([$user]);$r=$q->fetch(PDO::FETCH_ASSOC);
  $q=$db->prepare('SELECT * FROM nobitex_trading_control WHERE user_id=?');$q->execute([$user]);$control=$q->fetch(PDO::FETCH_ASSOC)?:[];
  $intents=[];
  foreach([0,1] as $archived){$q=$db->prepare('SELECT t.id,t.alert_id,t.symbol,t.status,t.payload,t.created FROM nobitex_trade_intents t LEFT JOIN nobitex_trade_presentation p ON p.intent_id=t.id WHERE t.user_id=? AND coalesce(p.deleted,0)=0 AND coalesce(p.archived,0)=CAST(? AS INTEGER) ORDER BY t.id DESC LIMIT 50');$q->execute([$user,$archived]);foreach($q->fetchAll(PDO::FETCH_ASSOC) as $intent){$intent['plan']=json_decode($intent['payload'],true);unset($intent['payload']);$intent['archived']=(bool)$archived;$intent['can_delete']=in_array($intent['status'],['CLOSED','CANCELLED','SKIPPED','REJECTED'],true);$intents[]=$intent;}}

  $q=$db->prepare('SELECT checked,available_usdt FROM nobitex_trading_verified WHERE user_id=? AND fingerprint=?');$q->execute([$user,hash('sha256',(string)($r['credentials']??''))]);$verified=$q->fetch(PDO::FETCH_ASSOC)?:[];
  $has=!empty($r['credentials']);$sodium=function_exists('sodium_crypto_secretbox');$recent=!empty($control['last_checked'])&&time()-(int)$control['last_checked']<=90;$connection=!empty($verified['checked'])&&time()-(int)$verified['checked']<=3600;
  $q=$db->prepare("SELECT id,alert_id,status,payload FROM nobitex_trade_intents WHERE user_id=? AND status IN ('SUBMITTING','UNKNOWN','PROTECTING','TP_CANCELLING','ARCHIVE_CLOSING') ORDER BY id");$q->execute([$user]);$executionBlockers=$q->fetchAll(PDO::FETCH_ASSOC);
  $executionMessage=null;if($executionBlockers){$b=$executionBlockers[0];$bp=json_decode($b['payload'],true);$executionMessage=!empty($bp['archive_requested_at'])?'بستن معامله و لغو سفارش‌ها برای بایگانی در حال پیگیری است؛ ورود جدید پس از تأیید نوبیتکس آزاد می‌شود.':'ورود خودکار به علت معاملهٔ حل‌نشدهٔ #'.$b['id'].' (هشدار #'.$b['alert_id'].') متوقف است؛ برای بستن و رفع مسدودی، «بستن و بایگانی» را بزنید.';}
  $blockers=[];if(!$has)$blockers[]='ابتدا API Key و Secret Key را ذخیره کنید.';if(!$sodium)$blockers[]='افزونه رمزنگاری sodium روی سرور فعال نیست.';if(!$connection)$blockers[]='آزمایش اتصال موفق برای کلید ذخیره‌شده لازم است.';if(!$recent)$blockers[]='زمان‌بند معاملات هنوز این حساب را در ۹۰ ثانیه اخیر بررسی نکرده است.';
  return ['allocation_pct'=>(float)($r['allocation_pct']??5),'leverage'=>(int)($r['leverage']??1),'has_credentials'=>$has,'enabled'=>(bool)($control['enabled']??false),'last_checked'=>(int)($control['last_checked']??0),'scheduler_recent'=>$recent,'connection_verified'=>$connection,'verified_at'=>(int)($verified['checked']??0),'available_margin_usdt'=>isset($verified['available_usdt'])?(float)$verified['available_usdt']:null,'can_enable'=>!$blockers,'activation_blockers'=>$blockers,'error'=>$control['error']??null,'execution_blocked'=>(bool)$executionBlockers,'execution_blocker'=>$executionMessage,'basis'=>'collateral','exit_policy'=>'EXCHANGE_OCO','source_exchanges'=>['nobitex','binance'],'execution_exchange'=>'nobitex','max_entry_gap_pct'=>EntryPriceGuard::MAX_GAP_PCT,'intents'=>$intents,'sodium_available'=>$sodium];
 }
 static function verify(PDO $db,int $user,?NobitexPrivateClient $api=null):array {
  self::migrate($db);$q=$db->prepare('SELECT credentials FROM nobitex_trading_settings WHERE user_id=?');$q->execute([$user]);$cipher=$q->fetchColumn();if(!$cipher)throw new RuntimeException('ابتدا کلیدهای نوبیتکس را ذخیره کنید.');
  $api??=new NobitexPrivateClient(self::open($cipher),null,microtime(true)+20);$balance=NobitexAutoTrader::budget($api);$api->positions('btc');
  $db->prepare('INSERT INTO nobitex_trading_verified(user_id,fingerprint,checked,available_usdt) VALUES(?,?,?,?) ON CONFLICT(user_id) DO UPDATE SET fingerprint=excluded.fingerprint,checked=excluded.checked,available_usdt=excluded.available_usdt')->execute([$user,hash('sha256',$cipher),time(),$balance]);
  return ['ok'=>true,'available_margin_usdt'=>$balance,'settings'=>self::view($db,$user)];
 }
 static function save(PDO $db,int $user,array $input):array {
  $lock=fopen(dirname(__DIR__).'/data/nobitex-trading.lock','c');if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)){if($lock)fclose($lock);throw new RuntimeException('Trading check is in progress; retry saving shortly');}
  try{return self::saveLocked($db,$user,$input);}finally{flock($lock,LOCK_UN);fclose($lock);}
 }
 private static function saveLocked(PDO $db,int $user,array $input):array {
  self::migrate($db);$pct=$input['allocation_pct']??5;$lev=$input['leverage']??1;
  if(!is_numeric($pct)||!is_finite((float)$pct)||$pct<=0||$pct>100)throw new InvalidArgumentException('Allocation must be greater than 0 and at most 100 percent');
  if(filter_var($lev,FILTER_VALIDATE_INT)===false||$lev<1||$lev>10)throw new InvalidArgumentException('Leverage must be an integer from 1 to 10');
  $q=$db->prepare('SELECT credentials FROM nobitex_trading_settings WHERE user_id=?');$q->execute([$user]);$cipher=$q->fetchColumn()?:null;
  if(!empty($input['remove_credentials']))$cipher=null;
  $public=trim((string)($input['public_key']??''));$private=trim((string)($input['private_key']??''));
  $q=$db->prepare("SELECT count(*) FROM nobitex_trade_intents WHERE user_id=? AND status NOT IN ('CLOSED','CANCELLED','SKIPPED','REJECTED')");$q->execute([$user]);if($q->fetchColumn()&&(!empty($input['remove_credentials'])||$public!==''||$private!==''))throw new InvalidArgumentException('Cannot replace or remove credentials while a trade is unresolved');
  if($public!==''||$private!==''){
   if($public===''||strlen($public)>300||preg_match('/[\r\n]/',$public))throw new InvalidArgumentException('Public API key is required');
   $seed=base64_decode(strtr($private,'-_','+/'),true);if($seed===false||strlen($seed)!==32)throw new InvalidArgumentException('Private key must be a URL-safe Base64 Ed25519 seed (32 bytes)');
   $cipher=self::seal(['public_key'=>$public,'private_key'=>$private]);
  }
  // Persist credentials independently of the live-entry activation checks.
  $enabled=empty($input['save_only'])&&($input['enabled']??false)===true;
  if($enabled&&!$cipher)throw new InvalidArgumentException('کلیدهای نوبیتکس ذخیره نشده‌اند؛ ابتدا API Key و Secret Key را ذخیره کنید.');
  if($enabled&&($input['acknowledge_native_oco']??false)!==true)throw new InvalidArgumentException('گزینه پذیرش ثبت سفارش واقعی و خروج OCO را تأیید کنید.');
  if($enabled){
   $q=$db->prepare('SELECT last_checked FROM nobitex_trading_control WHERE user_id=?');$q->execute([$user]);if(time()-(int)$q->fetchColumn()>90)throw new InvalidArgumentException('زمان‌بند معاملات فعال نیست؛ باید این حساب را در ۹۰ ثانیه اخیر بررسی کرده باشد.');
   $q=$db->prepare('SELECT checked FROM nobitex_trading_verified WHERE user_id=? AND fingerprint=?');$q->execute([$user,hash('sha256',$cipher)]);if(time()-(int)$q->fetchColumn()>3600)throw new InvalidArgumentException('ابتدا دکمه آزمایش اتصال را بزنید؛ اعتبار آزمایش یک ساعت است.');
  }
  $db->beginTransaction();try{
   $db->prepare('INSERT INTO nobitex_trading_settings VALUES(?,?,?,?,?) ON CONFLICT(user_id) DO UPDATE SET allocation_pct=excluded.allocation_pct,leverage=excluded.leverage,credentials=excluded.credentials,updated=excluded.updated')->execute([$user,(float)$pct,(int)$lev,$cipher,time()]);
   $q=$db->prepare('SELECT enabled,start_alert FROM nobitex_trading_control WHERE user_id=?');$q->execute([$user]);$old=$q->fetch(PDO::FETCH_ASSOC);$cutoff=$old&&$old['enabled']?(int)$old['start_alert']:(int)$db->query('SELECT coalesce(max(id),0) FROM alerts')->fetchColumn();
   $db->prepare('INSERT INTO nobitex_trading_control(user_id,enabled,start_alert) VALUES(?,?,?) ON CONFLICT(user_id) DO UPDATE SET enabled=excluded.enabled,start_alert=excluded.start_alert')->execute([$user,(int)$enabled,$cutoff]);$db->commit();
  }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}return self::view($db,$user);
 }
 static function signedHeaders(string $public,string $private,string $method,string $path,string $body,int $timestamp):array {
  if(!function_exists('sodium_crypto_sign_seed_keypair'))throw new RuntimeException('PHP sodium extension is required for API signing');
  $seed=base64_decode(strtr($private,'-_','+/'),true);if($seed===false||strlen($seed)!==32)throw new InvalidArgumentException('Invalid signing seed');
  $secret=sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair($seed));
  $signature=sodium_crypto_sign_detached($timestamp.strtoupper($method).$path.$body,$secret);
  sodium_memzero($secret);
  return ['Nobitex-Key: '.$public,'Nobitex-Signature: '.strtr(base64_encode($signature),'+/','-_'),'Nobitex-Timestamp: '.$timestamp,'Content-Type: application/json'];
 }
 static function plan(array $alert,float $available,float $pct,int $leverage,string $basis):array {
  if(!in_array($alert['exchange']??'',['nobitex','binance'],true)||!in_array($alert['action']??'',['LONG','SHORT'],true)||!in_array($alert['type']??'signal',['signal','confirmed'],true))throw new InvalidArgumentException('Only confirmed Nobitex or Binance strategy entry alerts are eligible for Nobitex execution');
  if(!preg_match('/^[A-Z0-9]+USDT$/D',$alert['symbol']??''))throw new InvalidArgumentException('Only USDT markets are supported');
  $trade=$alert['trade']??[];$entry=$trade['entry']['price']??$trade['entry']['reference_price']??null;$stop=$trade['stop_loss']??null;$target=$trade['take_profits'][0]??null;
  foreach([$available,$pct,$entry,$stop,$target] as $v)if(!is_numeric($v)||!is_finite((float)$v)||$v<=0)throw new InvalidArgumentException('Balance and all three order prices must be positive finite values');
  if($pct>100||$leverage<1||$leverage>10||!in_array($basis,['collateral','notional'],true))throw new InvalidArgumentException('Invalid sizing policy');
  $long=$alert['action']==='LONG';if(!($long?($stop<$entry&&$entry<$target):($target<$entry&&$entry<$stop)))throw new InvalidArgumentException('Entry must be between stop loss and take profit');
  $limit=$trade['stop_loss_limit_price']??null;
  if($limit!==null&&(!is_numeric($limit)||!is_finite((float)$limit)||$limit<=0||($long?$limit>$stop:$limit<$stop)))throw new InvalidArgumentException('Invalid stop loss limit price');
  $budget=$available*$pct/100;$notional=$basis==='collateral'?$budget*$leverage:$budget;
  return ['symbol'=>$alert['symbol'],'side'=>$long?'buy':'sell','entry'=>(float)$entry,'stop_loss'=>(float)$stop,'stop_loss_limit_price'=>$limit===null?null:(float)$limit,'take_profit'=>(float)$target,'exit_policy'=>'EXCHANGE_OCO','allocation_pct'=>$pct,'leverage'=>$leverage,'basis'=>$basis,'collateral'=>$notional/$leverage,'notional'=>$notional,'unrounded_amount'=>$notional/$entry,'status'=>'DRAFT_REQUIRES_MARKET_LIMITS_AND_EXCHANGE_POSITION_CHECK'];
 }
 static function reserve(PDO $db,int $user,int $alert,string $symbol,array $plan):bool {
  self::migrate($db);$q=$db->prepare("INSERT OR IGNORE INTO nobitex_trade_intents(user_id,alert_id,symbol,status,payload,created) VALUES(?,?,?,'RESERVED',?,?)");$q->execute([$user,$alert,$symbol,json_encode($plan,JSON_THROW_ON_ERROR),time()]);return $q->rowCount()===1;
 }
}
