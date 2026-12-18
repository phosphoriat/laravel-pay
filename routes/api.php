<?php

use App\Http\Controllers\PayExporterController;
use Illuminate\Support\Facades\Route;

// Session authentication and CSRF protection require the web middleware group.
Route::post('/deals/{deal}/pay', PayExporterController::class)
    ->whereNumber('deal')
    ->middleware(['web', 'auth']);
