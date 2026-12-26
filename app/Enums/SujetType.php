<?php

namespace App\Enums;

enum SujetType: string
{
    case Simple = 'simple';
    case AvecCorrige = 'avec_corrige';
    case Upload = 'upload';
    case Qcm = 'qcm';
}
