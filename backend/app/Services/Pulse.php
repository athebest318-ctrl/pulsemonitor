<?php
namespace App\Services;
use Illuminate\Support\Facades\{DB,Cache,Redis,Http};
use Illuminate\Validation\ValidationException;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Message\AMQPMessage;
class Pulse {
 public static function event(?int $app,string $level,string $title,?string $detail=null):void {DB::table('events')->insert(['application_id'=>$app,'level'=>$level,'title'=>$title,'detail'=>$detail,'created_at'=>now()]);}
 public static function broadcast(string $type='update'):void {try{Redis::publish('pulse_updates',json_encode(['type'=>$type,'time'=>now()->toIso8601String()]));}catch(\Throwable $e){report($e);}}
 public static function app(int $id):object {return DB::table('applications')->where('id',$id)->first()??abort(404);}
 public static function path(string $path):string {
  if(!preg_match('~^/(?!/)[^\s\\\\?#<>]*$~D',$path)||strlen($path)>200)throw ValidationException::withMessages(['path'=>'Укажите относительный путь /api/... без query и URL.']);
  return $path;
 }
 public static function base(string $url):string {
  $p=parse_url($url);$host=strtolower($p['host']??'');
  if(!$p||!in_array($p['scheme']??'', ['http','https'],true)||!in_array($host,config('pulse.allowed_hosts'),true)||isset($p['user'])||isset($p['pass'])||isset($p['query'])||isset($p['fragment'])||(!empty($p['path'])&&$p['path']!=='/'))throw ValidationException::withMessages(['base_url'=>'Укажите разрешённый адрес HTTP(S), без пути. Разрешённые хосты: '.implode(', ',config('pulse.allowed_hosts'))]);
  return rtrim($url,'/');
 }
 public static function get(string $base,string $path){return Http::timeout(3)->connectTimeout(1)->withOptions(['allow_redirects'=>false])->get(self::base($base).self::path($path));}
 public static function routes(array $items):array {
  $out=[];
  foreach($items as $e){$path=self::path((string)($e['path']??''));$method=strtoupper($e['method']??'');if(!in_array($method,['GET','HEAD','POST','PUT','PATCH','DELETE','OPTIONS'],true))throw ValidationException::withMessages(['endpoints'=>'Неподдерживаемый HTTP-метод']);$out[$method.' '.$path]=['path'=>$path,'method'=>$method,'label'=>mb_substr($e['label']??'',0,200)];}
  return array_values($out);
 }
 public static function replaceRoutes(int $id,array $routes):void {
  DB::table('endpoints')->where('application_id',$id)->delete();
  foreach(self::routes($routes) as $e)DB::table('endpoints')->insert(['application_id'=>$id,...$e]);
 }
 public static function connection():AMQPStreamConnection {$c=config('pulse.rabbitmq');return new AMQPStreamConnection($c['host'],5672,$c['user'],$c['password'],'/',false,'AMQPLAIN',null,'en_US',10,130,null,false,60);}
 public static function publishTest(int $id):void {$conn=self::connection();$ch=$conn->channel();try{$q=config('pulse.rabbitmq.queue');$ch->queue_declare($q,false,true,false,false);$ch->confirm_select();$ch->basic_publish(new AMQPMessage(json_encode(['id'=>$id]),['delivery_mode'=>2,'content_type'=>'application/json']),'',$q);$ch->wait_for_pending_acks_returns(5);}finally{$ch->close();$conn->close();}}
 public static function latest():array {return DB::select('SELECT DISTINCT ON (application_id) * FROM metric_samples ORDER BY application_id, sampled_at DESC, id DESC');}
 public static function sample(object $app):array {
  if($app->mode==='real')return self::realSample($app);
  if($app->scenario==='offline')return ['online'=>false,'rps'=>0,'p95'=>null,'error_rate'=>null,'cpu'=>null,'ram'=>null,'disk'=>null,'probe_ms'=>null];
  $test=DB::table('load_tests')->where('application_id',$app->id)->where('status','running')->first();
  $vu=0;
  if($test){$progress=max(0,min(1,(time()-strtotime($test->started_at))/max(1,$test->duration)));$vu=$test->vus*match($test->profile){'ramp'=>max(.1,$progress),'spike'=>$progress>=.25&&$progress<.75?1:.2,default=>1};}
  $jitter=mt_rand(85,115)/100;
  $demand=$app->base_rps*(.92+sin(time()/15+$app->id)*.12)*$jitter+$vu*3.4;
  if($app->scenario==='peak')$demand*=2.15;
  $ratio=$demand/max(1,$app->capacity_rps);
  $p95=(48+$ratio*70+pow(max(0,$ratio-.7),2.25)*330)*($app->scenario==='slow'?4.4:1);
  $err=.15+mt_rand(0,20)/100+pow(max(0,$ratio-1),1.65)*12+($app->scenario==='errors'?10:0);
  return ['online'=>true,'rps'=>round(min($demand,$app->capacity_rps*1.2),1),'p95'=>round($p95,1),'error_rate'=>round(min(98,$err),2),'cpu'=>min(100,round(11+$ratio*70+$jitter*3,1)),'ram'=>min(99,round(25+$ratio*40+$jitter*3,1)),'disk'=>min(100,round(8+$ratio*24+$jitter*10,1)),'probe_ms'=>null];
 }
 public static function promParse(string $text):array {
  $out=[];foreach(preg_split('/\r?\n/',$text) as $line){if(!preg_match('/^([a-zA-Z_:][a-zA-Z0-9_:]*)(?:\{(.*)\})?\s+([-+]?\d+(?:\.\d+)?(?:[eE][-+]?\d+)?)(?:\s+\d+)?$/',trim($line),$m))continue;$labels=[];preg_match_all('/([a-zA-Z_][a-zA-Z0-9_]*)="([^"]*)"/',$m[2]??'',$pairs,PREG_SET_ORDER);foreach($pairs as $p)$labels[$p[1]]=$p[2];$out[$m[1]][]=['labels'=>$labels,'value'=>(float)$m[3]];}
  return $out;
 }
 public static function realSample(object $a):array {
  $v=['online'=>false,'rps'=>null,'p95'=>null,'error_rate'=>null,'cpu'=>null,'ram'=>null,'disk'=>null,'probe_ms'=>null];
  try{$start=microtime(true);$resp=self::get($a->base_url,$a->health_path);$v['probe_ms']=round((microtime(true)-$start)*1000,1);$v['online']=$resp->successful();}catch(\Throwable){return $v;}
  if(!$v['online'])return $v;
  try{$r=self::get($a->base_url,$a->metrics_path);if(!$r->successful())return $v;$p=self::promParse($r->body());}catch(\Throwable){return $v;}
  $counter=$p['http_requests_total']??$p['http_server_requests_seconds_count']??[];
  $total=0;$error=0;foreach($counter as $row){$total+=$row['value'];$status=(string)($row['labels']['status']??$row['labels']['status_code']??'');if(str_starts_with($status,'5')||str_starts_with($status,'4'))$error+=$row['value'];}
  $buckets=[];foreach(($p['http_request_duration_seconds_bucket']??$p['http_server_requests_seconds_bucket']??[]) as $row){$le=$row['labels']['le']??null;if(is_numeric($le))$buckets[(string)$le]=($buckets[(string)$le]??0)+$row['value'];}
  $cacheKey='counters:'.$a->id;$old=Cache::get($cacheKey);$now=microtime(true);Cache::put($cacheKey,['total'=>$total,'error'=>$error,'buckets'=>$buckets,'at'=>$now],120);
  if($counter&&$old&&$total>=$old['total']&&$error>=$old['error']){$n=$total-$old['total'];$v['rps']=round($n/max(.1,$now-$old['at']),2);$v['error_rate']=$n>0?round(100*($error-$old['error'])/$n,2):0;
   if($n>0&&$buckets){uksort($buckets,fn($x,$y)=>(float)$x<=>(float)$y);$prevCount=0;$prevBound=0;$target=$n*.95;foreach($buckets as $le=>$count){$delta=$count-($old['buckets'][$le]??$count);if($delta>=$target&&$delta>$prevCount){$v['p95']=round(($prevBound+((float)$le-$prevBound)*($target-$prevCount)/($delta-$prevCount))*1000,1);break;}$prevBound=(float)$le;$prevCount=$delta;}}
  }
  foreach(['cpu'=>'pulse_cpu_percent','ram'=>'pulse_ram_percent','disk'=>'pulse_disk_percent'] as $key=>$metric)if(isset($p[$metric][0]))$v[$key]=round($p[$metric][0]['value'],1);
  return $v;
 }
 public static function checkIncidents(object $app,array $m):void {
  $signals=[];
  if(!$m['online'])$signals['offline']=['critical','Приложение недоступно','Проверка доступности не пройдена'];
  else {
   if($m['cpu']!==null&&$m['cpu']>=$app->cpu_threshold)$signals['cpu']=['warning','Высокая нагрузка CPU',$m['cpu'].'%'];
   if($m['error_rate']!==null&&$m['error_rate']>=$app->error_threshold)$signals['errors']=['critical','Высокая доля ошибок',$m['error_rate'].'%'];
   if($m['p95']!==null&&$m['p95']>=$app->latency_threshold)$signals['latency']=['warning','Высокая задержка P95',$m['p95'].' мс'];
  }
  DB::transaction(function()use($app,$signals){
   $active=DB::table('incidents')->where('application_id',$app->id)->whereIn('status',['open','ack'])->lockForUpdate()->get();
   foreach($active as $i)if(!isset($signals[$i->kind])){DB::table('incidents')->where('id',$i->id)->update(['status'=>'resolved','resolved_at'=>now(),'updated_at'=>now()]);self::event($app->id,'success','Инцидент устранён',$i->title);}
   foreach($signals as $kind=>[$level,$title,$detail])if(!$active->contains('kind',$kind)){DB::table('incidents')->insert(['application_id'=>$app->id,'kind'=>$kind,'severity'=>$level,'title'=>$title,'detail'=>$detail,'status'=>'open','created_at'=>now(),'updated_at'=>now()]);self::event($app->id,$level==='critical'?'error':'warning',$title,$detail);}
  });
 }
}
