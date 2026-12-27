<?php

use App\Http\Controllers\Api\AuthController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/reset-password/{token}', [AuthController::class, 'redirectToApp'])->name('password.reset');

// SebPay ne redirige que vers une adresse http(s) : cette page rouvre l'application.
Route::view('/paiement/retour', 'payment-return', [
    'appUrl' => config('concours.app_scheme').'://paiement-termine',
])->name('payments.return');
