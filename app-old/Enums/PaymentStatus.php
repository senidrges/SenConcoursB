<?php

namespace App\Enums;

/**
 * Statut simplifié d'un paiement, dérivé de {@see SessionStatus}.
 */
enum PaymentStatus: string
{
    case EnAttente = 'en_attente';
    case Valide = 'valide';
    case Rejete = 'rejete';
}
