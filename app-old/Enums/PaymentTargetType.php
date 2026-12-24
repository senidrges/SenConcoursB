<?php

namespace App\Enums;

enum PaymentTargetType: string
{
    case Concours = 'concours';
    case Formation = 'formation';
    case Sujet = 'sujet';
}
