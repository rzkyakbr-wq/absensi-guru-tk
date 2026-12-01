<?php

use App\Http\Controllers\Api\WaBotController;
use Illuminate\Support\Facades\Route;

// Webhook untuk Chatbot WhatsApp (Fonnte / WA Gateway)
Route::post('/wa-webhook', [WaBotController::class, 'handleWebhook'])->name('api.wa.webhook');
