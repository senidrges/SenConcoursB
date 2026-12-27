<?php

namespace App\Models;

use App\Enums\PaymentTargetType;
use App\Enums\SessionStatus;
use App\Exceptions\BusinessRuleException;
use Database\Factories\PaiementFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Session de paiement d'un candidat.
 *
 * `session_status` est la source de vérité ; `statut` en est dérivé à chaque
 * sauvegarde. Un paiement validé est immuable et ne peut pas être supprimé.
 */
#[Fillable([
    'user_id', 'company_id', 'target_type', 'target_id', 'network', 'phone_number',
    'montant_requis', 'montant_paye', 'numero_transaction', 'session_status', 'provider',
    'provider_reference', 'expires_at', 'auto_check_result', 'motif_rejet',
    'validated_by', 'validated_at', 'deleted_by_user', 'deleted_at',
    'access_until', 'checkout_url',
])]
class Paiement extends Model
{
    /** @use HasFactory<PaiementFactory> */
    use HasFactory, HasUuids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'target_type' => PaymentTargetType::class,
            'session_status' => SessionStatus::class,
            'montant_requis' => 'integer',
            'montant_paye' => 'integer',
            'expires_at' => 'datetime',
            'auto_check_result' => 'array',
            'validated_at' => 'datetime',
            'deleted_by_user' => 'boolean',
            'deleted_at' => 'datetime',
            'access_until' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Paiement $paiement): void {
            $paiement->statut = $paiement->session_status->toPaymentStatus()->value;
        });

        static::updating(function (Paiement $paiement): void {
            if ($paiement->getOriginal('session_status') === SessionStatus::Validated) {
                throw new BusinessRuleException('Un paiement validé ne peut plus être modifié.');
            }
        });

        static::deleting(function (Paiement $paiement): void {
            if ($paiement->session_status === SessionStatus::Validated) {
                throw new BusinessRuleException('Un paiement validé ne peut pas être supprimé.');
            }
        });
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @param  Builder<Paiement>  $query
     */
    public function scopeValidated(Builder $query): void
    {
        $query->where('session_status', SessionStatus::Validated);
    }

    /**
     * Paiements validés dont l'accès n'a pas expiré.
     *
     * @param  Builder<Paiement>  $query
     */
    public function scopeGrantingAccess(Builder $query): void
    {
        $query->validated()->where(fn (Builder $query) => $query
            ->whereNull('access_until')
            ->orWhere('access_until', '>', now()));
    }

    /**
     * Renseigne l'attribut `target_name` d'une liste de paiements en quatre
     * requêtes au plus.
     *
     * @param  iterable<int, Paiement>  $paiements
     */
    public static function attachTargetNames(iterable $paiements): void
    {
        $paiements = collect($paiements);
        $idsOf = fn (PaymentTargetType $type) => $paiements->where('target_type', $type)->pluck('target_id')->unique();

        $names = Concours::query()->whereIn('id', $idsOf(PaymentTargetType::Concours))->pluck('name', 'id')
            ->union(Sujet::query()->whereIn('id', $idsOf(PaymentTargetType::Sujet))->pluck('title', 'id'))
            ->union(Formation::query()->whereIn('id', $idsOf(PaymentTargetType::Formation))->pluck('name', 'id'))
            ->union(Matiere::query()->whereIn('id', $idsOf(PaymentTargetType::Formation))->pluck('name', 'id'));

        $paiements->each(fn (Paiement $paiement) => $paiement->setAttribute(
            'target_name',
            $names[$paiement->target_id] ?? 'Inconnu',
        ));
    }

    /**
     * Nom lisible de la cible payée (concours, formation ou sujet).
     */
    public function targetName(): string
    {
        $name = match ($this->target_type) {
            PaymentTargetType::Concours => Concours::query()->whereKey($this->target_id)->value('name'),
            PaymentTargetType::Sujet => Sujet::query()->whereKey($this->target_id)->value('title'),
            PaymentTargetType::Formation => Formation::query()->whereKey($this->target_id)->value('name')
                ?? Matiere::query()->whereKey($this->target_id)->value('name'),
        };

        return $name ?? 'Inconnu';
    }
}
