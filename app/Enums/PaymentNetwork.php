<?php

namespace App\Enums;

enum PaymentNetwork: string
{
    case OrangeMoney = 'Orange Money';
    case TelecelMoney = 'Telecel Money';
    case MoovMoney = 'Moov Money';
    case Wave = 'Wave';
}
