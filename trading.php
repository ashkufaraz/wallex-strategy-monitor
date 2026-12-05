<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/src/App.php';
$run=($argv[1]??'tick')==='run';
$minute=($argv[1]??'tick')==='minute';$until=microtime(true)+55;
do{
 try{echo encode(NobitexAutoTrader::tick(db()))."\n";}catch(Throwable $e){fwrite(STDERR,"Trading scheduler failed\n");}
 if($run||($minute&&microtime(true)<$until))sleep(5);
}while($run||($minute&&microtime(true)<$until));
