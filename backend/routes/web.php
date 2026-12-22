<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\MonitorController;
Route::get('/metrics',[MonitorController::class,'prometheus']);
