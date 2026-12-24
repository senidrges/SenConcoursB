<?php

use App\Services\Payments\ManualMobileMoney;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('paiements:expire', function (ManualMobileMoney $payments): void {
    $this->info($payments->expireStaleSessions().' session(s) de paiement expirée(s).');
})->purpose('Fait expirer les sessions de paiement dont le délai est dépassé');

Schedule::command('paiements:expire')->everyMinute()->withoutOverlapping();
