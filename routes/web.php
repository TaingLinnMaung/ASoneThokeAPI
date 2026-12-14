<?php

use Illuminate\Support\Facades\Route;

Route::get('/health', function () {
    return 'api is working';
});
Route::get('/', function () {
    return view('welcome');
});
