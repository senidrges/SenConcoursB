<?php

namespace App\Enums;

/**
 * Modes de paiement. Seuls ceux de {@see self::available()} sont activables.
 */
enum PaymentProvider: string
{
    case ManualMomo = 'manual_momo';
    case Sebpay = 'sebpay';
    case Cinetpay = 'cinetpay';
    case Fedapay = 'fedapay';
    case Kkiapay = 'kkiapay';

    /**
     * Modes réellement utilisables, donc activables par le super admin.
     *
     * @return list<self>
     */
    public static function available(): array
    {
        return config('services.sebpay.enabled')
            ? [self::ManualMomo, self::Sebpay]
            : [self::ManualMomo];
    }
}
