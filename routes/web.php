<?php

use Illuminate\Support\Facades\Route;

// Static page; it reads GET /merchants/{id}/dashboard with the API key the user enters.
Route::view('/', 'dashboard');
