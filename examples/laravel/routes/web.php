<?php

use App\Http\Controllers\ZuvoSignWebhookController;
use Illuminate\Support\Facades\Route;

// The webhook: excluded from CSRF in bootstrap/app.php, because ZuvoSign signs it instead.
Route::post('/zuvosign/webhooks', ZuvoSignWebhookController::class)->name('zuvosign.webhooks');
