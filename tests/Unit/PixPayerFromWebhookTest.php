<?php

namespace Tests\Unit;

use App\Support\PixPayerFromWebhook;
use PHPUnit\Framework\TestCase;

class PixPayerFromWebhookTest extends TestCase
{
    public function test_extracts_okto_name_and_tax_id(): void
    {
        $extracted = PixPayerFromWebhook::extract('okto', [
            'Invoice' => [
                'transactionInfo' => [
                    'taxId' => '015.788.076-11',
                    'name' => 'Jamil Abrão Sobrinho',
                ],
            ],
        ]);

        $this->assertSame('Jamil Abrão Sobrinho', $extracted['name'] ?? null);
        $this->assertSame('01578807611', $extracted['document'] ?? null);
    }

    public function test_extracts_pushinpay_payer_name_and_document(): void
    {
        $extracted = PixPayerFromWebhook::extract('pushinpay', [
            'payer_name' => 'Luana Jaqueline Nanzer',
            'payer_national_registration' => '37342724831',
        ]);

        $this->assertSame('Luana Jaqueline Nanzer', $extracted['name'] ?? null);
        $this->assertSame('37342724831', $extracted['document'] ?? null);
    }

    public function test_ignores_other_gateways_and_empty_payloads(): void
    {
        $this->assertNull(PixPayerFromWebhook::extract('woovi', [
            'payer_name' => 'Alguem',
        ]));
        $this->assertNull(PixPayerFromWebhook::extract('okto', [
            'Invoice' => ['status' => 'paid'],
        ]));
    }
}
