<?php

use App\Services\Payments\ManualMobileMoney;
use App\Services\Payments\SebpayCheckout;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('paiements:expire', function (ManualMobileMoney $payments): void {
    $this->info($payments->expireStaleSessions().' session(s) de paiement expirée(s).');
})->purpose('Fait expirer les sessions de paiement dont le délai est dépassé');

Schedule::command('paiements:expire')->everyMinute()->withoutOverlapping();

Artisan::command('paiements:sync-sebpay', function (SebpayCheckout $checkout): void {
    $this->info($checkout->syncPending().' paiement(s) SebPay relu(s).');
})->purpose('Relit auprès de SebPay les paiements non confirmés');

Schedule::command('paiements:sync-sebpay')->everyFiveMinutes()->withoutOverlapping();
