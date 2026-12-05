<?php
declare(strict_types=1);
// Deliberately public: all submissions belong to the designated site owner.
require_once dirname(__DIR__).'/src/App.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');header('X-Content-Type-Options: nosniff');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
try {
 $method=$_SERVER['REQUEST_METHOD']??'GET';
 if($method==='OPTIONS'){http_response_code(204);exit;}
 if($method==='GET'){echo encode(StrategyScheduler::publicView(db()));exit;}
 if($method!=='POST'){http_response_code(405);header('Allow: GET, POST, OPTIONS');throw new RuntimeException('GET or POST required');}
 $raw=file_get_contents('php://input',false,null,0,100001);
 if(!is_string($raw)||strlen($raw)>100000){http_response_code(413);throw new InvalidArgumentException('Request too large');}
 $input=json_decode($raw,true,64,JSON_THROW_ON_ERROR);if(!is_array($input))throw new InvalidArgumentException('JSON object required');
 echo encode(['ok'=>true]+StrategyScheduler::publicUpload(db(),$input,time()));
}catch(Throwable $e){if(db()->inTransaction())db()->rollBack();if(http_response_code()<400)http_response_code(400);echo encode(['ok'=>false,'service'=>'strategy-upload','error'=>$e->getMessage()]);}
