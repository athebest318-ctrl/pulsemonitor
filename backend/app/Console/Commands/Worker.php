<?php
namespace App\Console\Commands;
use App\Services\Pulse;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use PhpAmqpLib\Exception\AMQPTimeoutException;
class Worker extends Command {
 protected $signature='pulse:worker';
 protected $description='Рабочий процесс RabbitMQ для нагрузочных тестов';
 public function handle():int {
  while(true){try{$conn=Pulse::connection();$heartbeat=new \PhpAmqpLib\Connection\Heartbeat\PCNTLHeartbeatSender($conn);$heartbeat->register();$ch=$conn->channel();$q=config('pulse.rabbitmq.queue');$ch->queue_declare($q,false,true,false,false);$ch->basic_qos(null,1,null);$ch->basic_consume($q,'',false,false,false,false,function($msg){try{$id=(int)(json_decode($msg->body,true)['id']??0);if($id)$this->executeTest($id);$msg->ack();}catch(\Throwable $e){report($e);$msg->nack(false,false);}});while($ch->is_consuming()){try{$ch->wait(null,false,30);}catch(AMQPTimeoutException){}}$heartbeat->unregister();$ch->close();$conn->close();}catch(\Throwable $e){report($e);sleep(3);}}
 }
 private function executeTest(int $id):void {
  $t=DB::transaction(function()use($id){$t=DB::table('load_tests')->where('id',$id)->lockForUpdate()->first();if(!$t||!in_array($t->status,['queued','cancel_requested','running']))return null;
   if($t->status==='cancel_requested'){DB::table('load_tests')->where('id',$id)->update(['status'=>'cancelled','finished_at'=>now(),'updated_at'=>now()]);return null;}
   if($t->status==='running'){DB::table('load_tests')->where('id',$id)->update(['status'=>'failed','message'=>'Предыдущий процесс был прерван','finished_at'=>now(),'updated_at'=>now()]);return null;}
   DB::table('load_tests')->where('id',$id)->update(['status'=>'running','started_at'=>now(),'updated_at'=>now()]);return DB::table('load_tests')->where('id',$id)->first();});
  if(!$t){Pulse::broadcast('tests');return;}
  $a=Pulse::app($t->application_id);Pulse::event($a->id,'info','Тест запущен',$t->method.' '.$t->endpoint);Pulse::broadcast('tests');
  $status='completed';$result=[];$message=null;
  try{if($a->mode==='simulation'){
   $until=microtime(true)+$t->duration;while(microtime(true)<$until){if($this->cancelled($id)){$status='cancelled';break;}usleep(500000);}
   $m=DB::table('metric_samples')->where('application_id',$a->id)->where('sampled_at','>=',$t->started_at)->selectRaw('AVG(rps) AS rps, MAX(p95) AS p95, AVG(error_rate) AS error_rate')->first();
   $result=['rps'=>$m->rps??null,'p95'=>$m->p95??null,'error_rate'=>$m->error_rate??null];$message='Симуляция: P95 — максимальный показатель среди выборок.';
  }else{
   $file=tempnam(sys_get_temp_dir(),'pulse-k6-');$process=null;
   try{
    $url=Pulse::base($a->base_url).Pulse::path($t->endpoint);
    if(!in_array($t->method,['GET','HEAD','OPTIONS'])&&!config('pulse.allow_mutating_tests'))throw new \RuntimeException('Изменяющие запросы запрещены.');
    $process=new Process(['k6','run','--quiet','--summary-export',$file,'/app/k6/test.js'],null,['TARGET_URL'=>$url,'HTTP_METHOD'=>$t->method,'HTTP_BODY'=>$t->body??'','VUS'=>(string)$t->vus,'DURATION_SECONDS'=>(string)$t->duration,'PROFILE'=>$t->profile]);
    $process->setTimeout($t->duration+30);$process->start();
    while($process->isRunning()){if($this->cancelled($id)){$process->stop(2);$status='cancelled';break;}$process->checkTimeout();usleep(400000);}
    if($status!=='cancelled'&&!$process->isSuccessful())throw new \RuntimeException('k6 завершился с ошибкой: '.mb_substr($process->getErrorOutput(),0,300));
    $raw=json_decode(file_get_contents($file)?:'{}',true);$metrics=$raw['metrics']??[];$v=fn($name,$field)=>$metrics[$name]['values'][$field]??$metrics[$name][$field]??null;
    $rate=$v('http_req_failed','rate')??$v('http_req_failed','value');
    $result=['rps'=>$v('http_reqs','rate'),'p95'=>$v('http_req_duration','p(95)'),'error_rate'=>$rate!==null?$rate*100:null,'requests'=>$v('http_reqs','count')];
   }finally{if($process&&$process->isRunning())$process->stop(1);@unlink($file);}
  }}catch(\Throwable $e){$status='failed';$message=mb_substr($e->getMessage(),0,1000);report($e);}
  DB::table('load_tests')->where('id',$id)->update([...$result,'status'=>$status,'message'=>$message,'finished_at'=>now(),'updated_at'=>now()]);
  Pulse::event($a->id,$status==='failed'?'error':($status==='completed'?'success':'info'),'Тест: '.$status,$t->method.' '.$t->endpoint);Pulse::broadcast('tests');
 }
 private function cancelled(int $id):bool{return DB::table('load_tests')->where('id',$id)->value('status')==='cancel_requested';}
}
