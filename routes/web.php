<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AppController;
use App\Http\Controllers\Api\SubscriptionController;

Route::get('/admin/infrastructure', [AppController::class, 'index'])->name('infrastructure');
Route::get('/s/{token}/outline/{device}', [\App\Http\Controllers\Api\OutlineAccountController::class, 'key'])
    ->where('token', '[A-Za-z0-9]{16,64}')->whereNumber('device')->middleware('throttle:60,1')->name('outline.key');
Route::post('/smart-dns/profile.mobileconfig', [\App\Http\Controllers\Api\SmartDnsAccountController::class, 'profile'])
    ->middleware('throttle:30,1')->name('smart-dns.profile');
Route::post('/s/{token}/smart-dns/activate', [\App\Http\Controllers\Api\SmartDnsAccountController::class, 'activate'])
    ->where('token', '[A-Za-z0-9]{16,64}')->middleware('throttle:6,1')->name('smart-dns.activate');
Route::get('/s/{token}', [SubscriptionController::class, 'show'])->where('token', '[A-Za-z0-9]{16,64}');

Route::get('/{any?}', [AppController::class, 'index'])
    ->where('any', '^(?!(?:api|check(?:/|$)|apply(?:/|$)|admin/connection-check(?:/|$))).*$')
    ->name('spa');
