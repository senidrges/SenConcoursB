<?php

namespace App\Http\Resources;

use App\Models\Paiement;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Paiement
 */
class PaiementResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'company_id' => $this->company_id,
            'target_type' => $this->target_type,
            'target_id' => $this->target_id,
            'network' => $this->network,
            'phone_number' => $this->phone_number,
            'montant_requis' => $this->montant_requis,
            'montant_paye' => $this->montant_paye,
            'numero_transaction' => $this->numero_transaction ?? '',
            'statut' => $this->statut,
            'session_status' => $this->session_status,
            'provider' => $this->provider,
            'provider_reference' => $this->provider_reference,
            'checkout_url' => $this->checkout_url,
            'expires_at' => $this->expires_at,
            'auto_check_result' => $this->auto_check_result,
            'motif_rejet' => $this->motif_rejet,
            'validated_by' => $this->validated_by,
            'validated_at' => $this->validated_at,
            'access_until' => $this->access_until,
            'deleted_by_user' => $this->deleted_by_user,
            'deleted_at' => $this->deleted_at,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'target_name' => $this->whenHas('target_name'),
            'user' => UserSummaryResource::make($this->whenLoaded('user')),
            'company' => CompanySummaryResource::make($this->whenLoaded('company')),
        ];
    }
}
