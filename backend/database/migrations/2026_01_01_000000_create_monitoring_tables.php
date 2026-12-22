<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up():void {
  Schema::create('applications',function(Blueprint $t){
   $t->id();$t->string('name')->unique();$t->string('stack')->default('Other');$t->string('mode',12)->default('simulation');
   $t->unsignedInteger('base_rps')->default(100);$t->unsignedInteger('capacity_rps')->default(300);$t->string('scenario')->default('normal');
   $t->string('base_url',255)->nullable();$t->string('health_path')->default('/health');$t->string('metrics_path')->default('/metrics');$t->string('openapi_path')->default('/openapi.json');
   $t->unsignedInteger('cpu_threshold')->default(85);$t->decimal('error_threshold',5,2)->default(5);$t->unsignedInteger('latency_threshold')->default(500);$t->timestamps();
  });
  Schema::create('endpoints',function(Blueprint $t){$t->id();$t->foreignId('application_id')->constrained()->cascadeOnDelete();$t->string('path',200);$t->string('method',10);$t->string('label')->nullable();$t->unique(['application_id','path','method']);});
  Schema::create('metric_samples',function(Blueprint $t){$t->bigIncrements('id');$t->foreignId('application_id')->constrained()->cascadeOnDelete();$t->timestampTz('sampled_at');$t->boolean('online');$t->double('rps')->nullable();$t->double('p95')->nullable();$t->double('error_rate')->nullable();$t->double('cpu')->nullable();$t->double('ram')->nullable();$t->double('disk')->nullable();$t->double('probe_ms')->nullable();$t->index(['application_id','sampled_at']);$t->index('sampled_at');});
  Schema::create('load_tests',function(Blueprint $t){$t->id();$t->foreignId('application_id')->constrained()->restrictOnDelete();$t->string('endpoint');$t->string('method',10);$t->unsignedSmallInteger('vus');$t->unsignedInteger('duration');$t->string('profile');$t->string('status')->default('queued');$t->text('body')->nullable();$t->timestampTz('started_at')->nullable();$t->timestampTz('finished_at')->nullable();$t->double('rps')->nullable();$t->double('p95')->nullable();$t->double('error_rate')->nullable();$t->unsignedBigInteger('requests')->nullable();$t->text('message')->nullable();$t->timestamps();$t->index(['application_id','status']);$t->index('created_at');});
  Schema::create('incidents',function(Blueprint $t){$t->id();$t->foreignId('application_id')->constrained()->cascadeOnDelete();$t->string('kind');$t->string('severity');$t->string('title');$t->string('detail');$t->string('status')->default('open');$t->timestampTz('resolved_at')->nullable();$t->timestamps();$t->index(['application_id','status']);});
  Schema::create('events',function(Blueprint $t){$t->id();$t->foreignId('application_id')->nullable()->constrained()->nullOnDelete();$t->string('level');$t->string('title');$t->text('detail')->nullable();$t->timestampTz('created_at');$t->index('created_at');});
 }
 public function down():void {foreach(['events','incidents','load_tests','metric_samples','endpoints','applications'] as $name)Schema::dropIfExists($name);}
};
