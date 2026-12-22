<?php
namespace App\Http\Controllers;
use App\Services\Pulse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Cache};
use Illuminate\Validation\ValidationException;
class MonitorController {
 public function apps(){return DB::table('applications')->orderBy('id')->get()->map(function($a){$a->endpoints=DB::table('endpoints')->where('application_id',$a->id)->orderBy('id')->get();return $a;});}
 private function rules(bool $edit=false):array{return [
  'name'=>[$edit?'sometimes':'required','string','max:80'],'stack'=>['sometimes','string','max:100'],'mode'=>[$edit?'sometimes':'required','in:simulation,real'],
  'base_rps'=>['sometimes','integer','min:1','max:5000'],'capacity_rps'=>['sometimes','integer','min:10','max:10000'],'scenario'=>['sometimes','in:normal,peak,errors,slow,offline'],
  'base_url'=>['nullable','string','max:255'],'health_path'=>['sometimes','string','max:200'],'metrics_path'=>['sometimes','string','max:200'],'openapi_path'=>['sometimes','string','max:200'],
  'cpu_threshold'=>['sometimes','integer','min:20','max:100'],'error_threshold'=>['sometimes','numeric','min:0.1','max:100'],'latency_threshold'=>['sometimes','integer','min:50','max:10000'],
  'endpoints'=>['sometimes','array','max:100'],'endpoints.*.path'=>['required','string','max:200'],'endpoints.*.method'=>['required','string','max:10'],'endpoints.*.label'=>['nullable','string','max:200']
 ];}
 private function validateConfig(array $v,?object $a=null):array {
  $mode=$v['mode']??$a?->mode??'simulation';if($a&&isset($v['mode'])&&$v['mode']!==$a->mode)throw ValidationException::withMessages(['mode'=>'Режим существующего приложения менять нельзя.']);
  if($mode==='real')$v['base_url']=Pulse::base($v['base_url']??$a?->base_url??'');
  foreach(['health_path','metrics_path','openapi_path'] as $k)if(isset($v[$k]))$v[$k]=Pulse::path($v[$k]);
  if(isset($v['endpoints']))$v['endpoints']=Pulse::routes($v['endpoints']);
  return $v;
 }
 public function createApp(Request $r){$v=$this->validateConfig($r->validate($this->rules()));if(DB::table('applications')->where('name',$v['name'])->exists())throw ValidationException::withMessages(['name'=>'Название уже занято.']);$routes=$v['endpoints']??[['method'=>'GET','path'=>'/health']];unset($v['endpoints']);$id=DB::transaction(function()use($v,$routes){$id=DB::table('applications')->insertGetId([...$v,'created_at'=>now(),'updated_at'=>now()]);Pulse::replaceRoutes($id,$routes);Pulse::event($id,'success','Приложение добавлено',$v['mode']);return $id;});Pulse::broadcast();return response()->json(['id'=>$id],201);}
 public function updateApp(Request $r,int $id){$a=Pulse::app($id);$v=$this->validateConfig($r->validate($this->rules(true)),$a);if(isset($v['name'])&&DB::table('applications')->where('name',$v['name'])->where('id','!=',$id)->exists())throw ValidationException::withMessages(['name'=>'Название уже занято.']);$routes=$v['endpoints']??null;unset($v['endpoints']);DB::transaction(function()use($v,$routes,$id){DB::table('applications')->where('id',$id)->update([...$v,'updated_at'=>now()]);if($routes!==null)Pulse::replaceRoutes($id,$routes);Pulse::event($id,'info','Настройки приложения изменены');});Pulse::broadcast();return ['ok'=>true];}
 public function deleteApp(int $id){Pulse::app($id);if(DB::table('load_tests')->where('application_id',$id)->exists())return response()->json(['message'=>'Нельзя удалить: есть история тестов.'],409);DB::table('applications')->where('id',$id)->delete();Pulse::broadcast();return ['ok'=>true];}
 public function discover(int $id){$a=Pulse::app($id);abort_unless($a->mode==='real',422,'Только реальные приложения');try{$r=Pulse::get($a->base_url,$a->openapi_path);$r->throw();$doc=$r->json();$paths=$doc['paths']??null;if(!is_array($paths))throw new \RuntimeException('OpenAPI paths не найдены');$routes=[];foreach($paths as $path=>$ops)foreach($ops as $method=>$operation)if(in_array(strtoupper($method),['GET','POST','PUT','PATCH','DELETE','HEAD','OPTIONS'],true)&&is_array($operation))$routes[]=['path'=>$path,'method'=>strtoupper($method),'label'=>$operation['summary']??''];$routes=array_slice($routes,0,100);if(!$routes)throw new \RuntimeException('Эндпоинты не найдены');DB::transaction(fn()=>Pulse::replaceRoutes($id,$routes));Pulse::event($id,'success','Импорт OpenAPI',count($routes).' операций');Pulse::broadcast();return ['endpoints'=>$routes];}catch(\Throwable $e){return response()->json(['message'=>'Не удалось получить OpenAPI. Проверьте адрес, доступность и спецификацию.'],422);}}
 public function metrics(Request $r){$data=$r->validate(['minutes'=>'sometimes|integer|min:1|max:60','app_id'=>'sometimes|integer|min:1']);$minutes=$data['minutes']??3;$id=$data['app_id']??null;
  return Cache::remember('dashboard:'.($id??'all').':'.$minutes,2,function()use($minutes,$id){$q=DB::table('metric_samples')->where('sampled_at','>=',now()->subMinutes($minutes));if($id)$q->where('application_id',$id);return ['samples'=>$q->orderBy('sampled_at')->limit(20000)->get(),'latest'=>Pulse::latest()];});}
 public function tests(){return DB::table('load_tests as t')->join('applications as a','a.id','=','t.application_id')->select('t.*','a.name as app_name','a.mode')->orderByDesc('t.id')->limit(100)->get();}
 public function createTest(Request $r){
  $d=$r->validate(['application_id'=>'required|integer|exists:applications,id','endpoint_id'=>'required|integer|exists:endpoints,id','vus'=>'required|integer|min:1|max:500','duration'=>'required|integer|min:5|max:300','profile'=>'required|in:constant,ramp,spike','resolved_path'=>'nullable|string|max:200','body'=>'nullable|string|max:10000','authorized'=>'sometimes|boolean']);
  $a=Pulse::app($d['application_id']);$e=DB::table('endpoints')->where('id',$d['endpoint_id'])->where('application_id',$a->id)->first();if(!$e)throw ValidationException::withMessages(['endpoint_id'=>'Операция не принадлежит приложению.']);
  $path=$d['resolved_path']??$e->path;Pulse::path($path);
  if($path!==$e->path){$regex=implode('',array_map(fn($piece)=>str_starts_with($piece,'{')?'[^/]+':preg_quote($piece,'~'),preg_split('/(\{[^}]+\})/',$e->path,-1,PREG_SPLIT_DELIM_CAPTURE)));if(!preg_match('~^'.$regex.'$~D',$path))throw ValidationException::withMessages(['resolved_path'=>'Путь должен соответствовать шаблону операции.']);}
  if($a->mode==='real'){Pulse::base($a->base_url);if(empty($d['authorized']))throw ValidationException::withMessages(['authorized'=>'Подтвердите разрешение на нагрузочный тест.']);if(str_contains($path,'{'))throw ValidationException::withMessages(['resolved_path'=>'Замените параметры пути конкретными значениями.']);if(!in_array($e->method,['GET','HEAD','OPTIONS'])&&!config('pulse.allow_mutating_tests'))throw ValidationException::withMessages(['method'=>'Изменяющие запросы выключены в конфигурации.']);}
  $id=DB::transaction(function()use($a,$d,$e,$path){DB::table('applications')->where('id',$a->id)->lockForUpdate()->first();if(DB::table('load_tests')->where('application_id',$a->id)->whereIn('status',['queued','running','cancel_requested'])->exists())throw ValidationException::withMessages(['application_id'=>'Для проекта уже выполняется тест.']);return DB::table('load_tests')->insertGetId(['application_id'=>$a->id,'endpoint'=>$path,'method'=>$e->method,'vus'=>$d['vus'],'duration'=>$d['duration'],'profile'=>$d['profile'],'body'=>$d['body']??null,'status'=>'queued','created_at'=>now(),'updated_at'=>now()]);});
  try{Pulse::publishTest($id);}catch(\Throwable $ex){DB::table('load_tests')->where('id',$id)->update(['status'=>'failed','message'=>'Очередь недоступна','finished_at'=>now(),'updated_at'=>now()]);return response()->json(['message'=>'Ошибка RabbitMQ. Повторите позже.'],503);}Pulse::event($a->id,'info','Тест добавлен в очередь',$e->method.' '.$path);Pulse::broadcast();return response()->json(['id'=>$id,'status'=>'queued'],202);
 }
 public function cancelTest(int $id){DB::table('load_tests')->where('id',$id)->whereIn('status',['queued','running'])->update(['status'=>'cancel_requested','updated_at'=>now()]);Pulse::broadcast();return ['ok'=>true];}
 public function incidents(){return DB::table('incidents as i')->join('applications as a','a.id','=','i.application_id')->select('i.*','a.name as app_name')->orderByDesc('i.id')->limit(200)->get();}
 public function ack(int $id){$i=DB::table('incidents')->where('id',$id)->first()??abort(404);DB::table('incidents')->where('id',$id)->where('status','open')->update(['status'=>'ack','updated_at'=>now()]);Pulse::event($i->application_id,'info','Инцидент подтверждён',$i->title);Pulse::broadcast();return ['ok'=>true];}
 public function events(){return DB::table('events as e')->leftJoin('applications as a','a.id','=','e.application_id')->select('e.*','a.name as app_name')->orderByDesc('e.id')->limit(500)->get();}
 public function prometheus(){
  $apps=DB::table('applications')->get()->keyBy('id');$lines=[];$keys=['rps'=>'rps','p95'=>'p95_ms','error_rate'=>'error_percent','cpu'=>'cpu_percent','ram'=>'ram_percent','disk'=>'disk_percent','probe_ms'=>'probe_ms'];
  foreach(Pulse::latest() as $m){$a=$apps[$m->application_id]??null;if(!$a)continue;$name=str_replace(['\\','"',"\n"],['\\\\','\\"','\\n'],$a->name);$label='{application="'.$name.'",mode="'.$a->mode.'"}';$lines[]='pulse_application_up'.$label.' '.($m->online?1:0);foreach($keys as $k=>$metric)if($m->$k!==null)$lines[]='pulse_'.$metric.$label.' '.$m->$k;}
  return response(implode("\n",$lines)."\n",200,['Content-Type'=>'text/plain; version=0.0.4']);
 }
}
