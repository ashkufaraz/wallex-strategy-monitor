<?php
declare(strict_types=1);

final class NobitexPrivateClient {
 function __construct(private array $credentials,private ?Closure $transport=null,private ?float $deadline=null){}
 function call(string $method,string $path,array $params=[]):array {
  $allowed=['GET'=>['/margin/markets/list','/margin/v2/delegation-limit','/positions/list','/market/orders/list','/v2/options'],'POST'=>['/v2/wallets','/margin/orders/add','/market/orders/status','/market/orders/update-status']];
  if(!in_array($path,$allowed[$method]??[],true)&&!($method==='GET'&&preg_match('~^/positions/[1-9][0-9]*/status$~D',$path))&&!($method==='GET'&&preg_match('~^/v3/orderbook/[A-Z0-9]+USDT$~D',$path))&&!($method==='POST'&&preg_match('~^/positions/[1-9][0-9]*/close$~D',$path)))throw new RuntimeException('Private endpoint is not allowed');
  $body=$method==='POST'?json_encode((object)$params,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR):'';
  $full=$path.($method==='GET'&&$params?'?'.http_build_query($params,'','&',PHP_QUERY_RFC3986):'');
  $headers=NobitexTrading::signedHeaders($this->credentials['public_key'],$this->credentials['private_key'],$method,$full,$body,time());
  if(!$this->transport){
   $bucket=$path;$span=60;$limit=25;
   if(preg_match('~^/positions/[0-9]+/status$~',$path)){$bucket='position-status';$span=600;$limit=90;}
   elseif($path==='/positions/list'){$span=600;$limit=27;}
   elseif($path==='/v2/wallets')$limit=13;
   elseif($path==='/market/orders/status')$limit=270;
   elseif($path==='/market/orders/update-status')$limit=80;
   elseif($path==='/margin/orders/add'||str_ends_with($path,'/close')){$bucket='orders-write';$span=600;$limit=270;}
   $store=db();$store->exec('CREATE TABLE IF NOT EXISTS nobitex_private_quota(account TEXT,bucket TEXT,window INTEGER,n INTEGER,PRIMARY KEY(account,bucket,window))');$window=intdiv(time(),$span)*$span;$account=hash('sha256',$this->credentials['public_key']);
   $store->prepare('INSERT OR IGNORE INTO nobitex_private_quota VALUES(?,?,?,0)')->execute([$account,$bucket,$window]);$q=$store->prepare('UPDATE nobitex_private_quota SET n=n+1 WHERE account=? AND bucket=? AND window=? AND n<?');$q->execute([$account,$bucket,$window,$limit]);if(!$q->rowCount())throw new RuntimeException('Private local rate limit reached');
  }
  $remaining=min(12,max(0,(int)floor(($this->deadline??microtime(true)+12)-microtime(true))));if($remaining<1)throw new RuntimeException('Private request budget exhausted');
  // Never retry a write: a transport failure may conceal a successful order.
  if($this->transport)$response=($this->transport)($method,$full,$body,$headers);
  else{
   $ch=curl_init('https://apiv2.nobitex.ir'.$full);curl_setopt_array($ch,[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>$headers,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>$remaining,CURLOPT_CONNECTTIMEOUT=>min(4,$remaining),CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_USERAGENT=>'TraderBot/1.0 WallexStrategyMonitor']);if($method==='POST')curl_setopt($ch,CURLOPT_POSTFIELDS,$body);
   $raw=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);if($raw===false)throw new RuntimeException('Nobitex private transport outcome unknown');$response=['status'=>$status,'body'=>$raw];
  }
  if(($response['status']??0)!==200)throw new RuntimeException('Nobitex private HTTP '.(int)($response['status']??0));
  try{$d=json_decode($response['body'],true,64,JSON_THROW_ON_ERROR);}catch(Throwable $e){throw new RuntimeException('Nobitex private response invalid');}
  if(!is_array($d)||($d['status']??'')!=='ok'){
   $code=preg_replace('/[^A-Za-z0-9_]/','',(string)($d['code']??'Rejected'));
   throw new RuntimeException('Nobitex rejected request: '.substr($code,0,80));
  }return $d;
 }
 function positions(string $src,string $status='active'):array {
  if(!in_array($status,['active','past'],true))throw new InvalidArgumentException('Invalid position history scope');
  $rows=[];for($page=1;$page<=20;$page++){$d=$this->call('GET','/positions/list',['srcCurrency'=>$src,'status'=>$status,'page'=>$page,'pageSize'=>50]);if(!isset($d['positions'])||!is_array($d['positions']))throw new RuntimeException('Positions response incomplete');$rows=array_merge($rows,$d['positions']);if(!($d['hasNext']??true))return $rows;}throw new RuntimeException('Position pagination incomplete');
 }
 function orders(string $src,string $status='open'):array {
  if(!in_array($status,['open','all'],true))throw new InvalidArgumentException('Invalid order history scope');
  $rows=[];for($page=1;$page<=20;$page++){$d=$this->call('GET','/market/orders/list',['srcCurrency'=>$src,'status'=>$status,'details'=>2,'page'=>$page,'pageSize'=>50]);if(!isset($d['orders'])||!is_array($d['orders']))throw new RuntimeException('Orders response incomplete');$rows=array_merge($rows,$d['orders']);if(array_key_exists('hasNext',$d)?!$d['hasNext']:count($d['orders'])<50)return $rows;}throw new RuntimeException('Order pagination incomplete');
 }
 function order(int $id):array {$d=$this->call('POST','/market/orders/status',['id'=>$id]);if(!is_array($d['order']??null))throw new RuntimeException('Order status response incomplete');return $d['order'];}
 function position(int $id):array {$d=$this->call('GET',"/positions/$id/status");if(!is_array($d['position']??null))throw new RuntimeException('Position status response incomplete');return $d['position'];}
 function cancel(int $id):void {$this->call('POST','/market/orders/update-status',['order'=>$id,'status'=>'canceled']);}
}
