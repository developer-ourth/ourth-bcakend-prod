<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Short tracked WhatsApp link (Instagram bio / stories): counts the click, opens WhatsApp
Route::get('/l/{code}', [\App\Http\Controllers\Api\MarketingLinkController::class, 'redirect'])
    ->where('code', '[A-Za-z0-9]{3,16}')
    ->middleware('throttle:60,1');

// Tracked link inside a WhatsApp message: counts the click, then opens the page
Route::get('/r/{token}', [\App\Http\Controllers\Api\MarketingLinkController::class, 'trackRedirect'])
    ->where('token', '[A-Za-z0-9]{6,16}')
    ->middleware('throttle:120,1');
