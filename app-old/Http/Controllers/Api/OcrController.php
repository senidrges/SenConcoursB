<?php

namespace App\Http\Controllers\Api;

use App\Enums\PaymentNetwork;
use App\Http\Controllers\Controller;
use App\Services\TransactionOcr;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Lecture automatique d'une capture de confirmation Mobile Money.
 */
class OcrController extends Controller
{
    /**
     * @return array{transactionId: ?string, montant: ?string}
     */
    public function __invoke(Request $request, TransactionOcr $ocr): array
    {
        $data = $request->validate([
            'imageBase64' => ['required', 'string', 'max:14000000'],
            'mimeType' => ['nullable', Rule::in(['image/jpeg', 'image/png', 'image/gif', 'image/webp'])],
            'network' => ['nullable', Rule::enum(PaymentNetwork::class)],
        ]);

        return $ocr->extract($data['imageBase64'], $data['mimeType'] ?? 'image/jpeg', $data['network'] ?? null);
    }
}
