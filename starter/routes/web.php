<?php

use Illuminate\Support\Facades\Route;

// Single-page app. Unknown /api/* paths must stay JSON 404s, so they are excluded here.
Route::view('/{any?}', 'app')->where('any', '^(?!api(?:/|$)).*$');
