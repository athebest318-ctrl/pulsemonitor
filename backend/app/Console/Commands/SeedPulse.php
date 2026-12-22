<?php
namespace App\Console\Commands;
use App\Services\Pulse;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
class SeedPulse extends Command {
 protected $signature='pulse:seed';
 protected $description='Создать демонстрационные приложения';
 public function handle():int {
  if(DB::table('applications')->exists())return 0;
  $seed=[
   ['Mini-Shop','FastAPI · PostgreSQL','simulation',250,400,null,[['GET','/api/products'],['GET','/api/products/{id}'],['GET','/api/orders'],['POST','/api/orders'],['GET','/health']]],
   ['Tazalyk System','Laravel · React','simulation',115,250,null,[['GET','/api/vehicles'],['GET','/api/routes'],['GET','/api/fuel/reports'],['POST','/api/orders'],['GET','/health']]],
   ['Cloud API','FastAPI · Redis','simulation',155,300,null,[['GET','/status'],['GET','/api/services'],['GET','/api/storage'],['POST','/api/services'],['GET','/health']]],
   ['Demo API (реальный)','Node.js · HTTP','real',100,300,'http://demo-api:8080',[['GET','/api/products'],['GET','/api/products/{id}'],['GET','/api/orders'],['GET','/health']]]
  ];
  DB::transaction(function()use($seed){foreach($seed as [$name,$stack,$mode,$base,$cap,$url,$routes]){
   $id=DB::table('applications')->insertGetId(['name'=>$name,'stack'=>$stack,'mode'=>$mode,'base_rps'=>$base,'capacity_rps'=>$cap,'base_url'=>$url,'created_at'=>now(),'updated_at'=>now()]);
   Pulse::replaceRoutes($id,array_map(fn($e)=>['method'=>$e[0],'path'=>$e[1]],$routes));Pulse::event($id,'success','Приложение подключено',$mode);
  }});$this->info('Seeded 4 applications');return 0;
 }
}
