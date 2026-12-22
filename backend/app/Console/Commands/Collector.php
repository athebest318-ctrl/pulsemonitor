<?php
namespace App\Console\Commands;
use App\Services\Pulse;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
class Collector extends Command {
 protected $signature='pulse:collect {--once}';
 protected $description='Сбор метрик и обнаружение инцидентов';
 public function handle():int {
  $lastCleanup=0;
  do {
   $started=microtime(true);
   try{foreach(DB::table('applications')->orderBy('id')->get() as $app){try{$m=Pulse::sample($app);DB::table('metric_samples')->insert(['application_id'=>$app->id,'sampled_at'=>now(),...$m]);Pulse::checkIncidents($app,$m);}catch(\Throwable $e){report($e);}}
   if(time()-$lastCleanup>300){DB::table('metric_samples')->where('sampled_at','<',now()->subHours(config('pulse.retention_hours')))->delete();$lastCleanup=time();}
   Pulse::broadcast('metrics');}catch(\Throwable $e){report($e);}
   if($this->option('once'))break;
   usleep((int)(max(.1,config('pulse.interval')-(microtime(true)-$started))*1000000));
  }while(true);return 0;
 }
}
