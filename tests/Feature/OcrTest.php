<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\TransactionOcr;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\TestCase;

class OcrTest extends TestCase
{
    use RefreshDatabase;

    public function test_extracts_transaction_from_a_screenshot(): void
    {
        $this->mock(TransactionOcr::class, function (MockInterface $mock): void {
            $mock->shouldReceive('extract')
                ->once()
                ->with('aW1hZ2U=', 'image/png', 'Wave')
                ->andReturn(['transactionId' => 'TX42', 'montant' => '5000']);
        });

        $this->actingAs(User::factory()->create())->postJson('/api/v1/payments/ocr', [
            'imageBase64' => 'aW1hZ2U=',
            'mimeType' => 'image/png',
            'network' => 'Wave',
        ])->assertOk()->assertExactJson(['transactionId' => 'TX42', 'montant' => '5000']);
    }

    public function test_requires_authentication(): void
    {
        $this->postJson('/api/v1/payments/ocr', ['imageBase64' => 'x'])->assertUnauthorized();
    }
}
