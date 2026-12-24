<?php

namespace App\Enums;

/**
 * État détaillé d'une session de paiement : source de vérité du cycle de vie.
 */
enum SessionStatus: string
{
    case Initiated = 'initiated';
    case AwaitingProof = 'awaiting_proof';
    case PendingVerification = 'pending_verification';
    case Validated = 'validated';
    case Rejected = 'rejected';
    case Expired = 'expired';
    case Cancelled = 'cancelled';

    /**
     * Sessions encore ouvertes, que le candidat peut compléter ou annuler.
     *
     * @return list<self>
     */
    public static function open(): array
    {
        return [self::Initiated, self::AwaitingProof];
    }

    /**
     * Sessions qu'un administrateur peut encore rejeter.
     *
     * @return list<self>
     */
    public static function rejectable(): array
    {
        return [self::Initiated, self::AwaitingProof, self::PendingVerification];
    }

    public function isTerminal(): bool
    {
        return in_array($this, [self::Validated, self::Rejected, self::Expired, self::Cancelled], true);
    }

    public function toPaymentStatus(): PaymentStatus
    {
        return match ($this) {
            self::Validated => PaymentStatus::Valide,
            self::Rejected, self::Expired, self::Cancelled => PaymentStatus::Rejete,
            default => PaymentStatus::EnAttente,
        };
    }
}
