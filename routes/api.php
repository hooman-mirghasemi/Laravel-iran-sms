<?php

use HoomanMirghasemi\Sms\Http\Controllers\Api\NajvaWebhookController;
use Illuminate\Support\Facades\Route;

// Stateless (no CSRF); protected by the secret in the URL.
Route::post('laravel/sms/najva/webhook/{secret}', NajvaWebhookController::class)
    ->name('sms.najva.webhook');
