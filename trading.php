<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/src/App.php';
$run=($argv[1]??'tick')==='run';
do{
 try{echo encode(NobitexAutoTrader::tick(db()))."\n";}catch(Throwable $e){fwrite(STDERR,"Trading scheduler failed\n");}
 if($run)sleep(5);
}while($run);
