<?php

namespace App\Enums;

/**
 * Modes de paiement activables par centre. Seul `manual_momo` est implémenté.
 */
enum PaymentProvider: string
{
    case ManualMomo = 'manual_momo';
    case Sebpay = 'sebpay';
    case Cinetpay = 'cinetpay';
    case Fedapay = 'fedapay';
    case Kkiapay = 'kkiapay';
}
