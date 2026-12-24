<?php

namespace App\Enums;

enum PricingMode: string
{
    case Gratuit = 'gratuit';
    case ParSujet = 'par_sujet';
    case ParConcours = 'par_concours';
    case ParFormation = 'par_formation';
}
