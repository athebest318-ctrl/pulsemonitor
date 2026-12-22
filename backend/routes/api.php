<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\MonitorController as M;
Route::get('/health',fn()=>['status'=>'ok']);
Route::get('/apps',[M::class,'apps']);
Route::post('/apps',[M::class,'createApp']);
Route::patch('/apps/{id}',[M::class,'updateApp']);
Route::delete('/apps/{id}',[M::class,'deleteApp']);
Route::post('/apps/{id}/discover',[M::class,'discover']);
Route::get('/metrics',[M::class,'metrics']);
Route::get('/tests',[M::class,'tests']);
Route::post('/tests',[M::class,'createTest']);
Route::post('/tests/{id}/cancel',[M::class,'cancelTest']);
Route::get('/incidents',[M::class,'incidents']);
Route::post('/incidents/{id}/ack',[M::class,'ack']);
Route::get('/events',[M::class,'events']);
