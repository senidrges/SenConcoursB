<?php

namespace App\Services;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIException;
use App\Exceptions\BusinessRuleException;

/**
 * Extrait l'ID de transaction et le montant d'une capture d'écran de
 * confirmation Mobile Money, grâce à la vision de Claude.
 */
class TransactionOcr
{
    private const PROMPT = <<<'PROMPT'
Tu analyses une capture d'écran d'un SMS ou message de confirmation de paiement Mobile Money en Afrique de l'Ouest (Bénin, Côte d'Ivoire, Sénégal, Burkina Faso, etc.).
%s

Extrais exactement :
1. L'identifiant unique de transaction (aussi appelé ID transaction, numéro de référence, code de confirmation, numéro de reçu). Formats typiques : "MP240101.1234.A56789", "CI240501.0930.AB12345", "TXN123456789", codes alphanumériques mixtes.
2. Le montant en FCFA (chiffres uniquement, sans espace ni séparateur).

Si une valeur n'est pas clairement visible, renvoie null pour ce champ. Ne devine pas et n'invente aucune donnée.
PROMPT;

    public function __construct(private Client $client) {}

    /**
     * @return array{transactionId: ?string, montant: ?string}
     */
    public function extract(string $imageBase64, string $mimeType, ?string $network): array
    {
        $networkHint = $network ? "Réseau Mobile Money spécifié : {$network}." : '';

        try {
            $message = $this->client->messages->create(
                model: config('services.anthropic.ocr_model'),
                maxTokens: 2048,
                outputConfig: [
                    'effort' => 'low',
                    'format' => [
                        'type' => 'json_schema',
                        'schema' => [
                            'type' => 'object',
                            'properties' => [
                                'transactionId' => ['type' => ['string', 'null']],
                                'montant' => ['type' => ['string', 'null']],
                            ],
                            'required' => ['transactionId', 'montant'],
                            'additionalProperties' => false,
                        ],
                    ],
                ],
                messages: [[
                    'role' => 'user',
                    'content' => [
                        ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => $mimeType, 'data' => $imageBase64]],
                        ['type' => 'text', 'text' => sprintf(self::PROMPT, $networkHint)],
                    ],
                ]],
            );
        } catch (APIException $exception) {
            report($exception);

            throw new BusinessRuleException('Erreur lors de l’analyse de l’image.', 502);
        }

        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $parsed = json_decode($block->text, true);

                return [
                    'transactionId' => is_string($parsed['transactionId'] ?? null) ? $parsed['transactionId'] : null,
                    'montant' => isset($parsed['montant']) ? preg_replace('/\D/', '', (string) $parsed['montant']) ?: null : null,
                ];
            }
        }

        return ['transactionId' => null, 'montant' => null];
    }
}
