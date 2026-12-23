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

    public function test_extracts_woovi_payer_and_ignores_fake_customer(): void
    {
        $extracted = PixPayerFromWebhook::extract('woovi', [
            'event' => 'OPENPIX:CHARGE_COMPLETED',
            'charge' => [
                'customer' => [
                    'name' => 'Consumidor',
                    'email' => 'pixgo+3be3347b-6a1c-49f9-8f54-8b9f6d1d2a83@pixgo.local',
                    'taxID' => [
                        'taxID' => '12345678909',
                        'type' => 'BR:CPF',
                    ],
                ],
                'payer' => [
                    'name' => 'Jamil Abrão Sobrinho',
                    'taxID' => [
                        'taxID' => '01578807611',
                        'type' => 'BR:CPF',
                    ],
                ],
            ],
            'pix' => [
                'debitParty' => [
                    'holder' => [
                        'name' => 'Jamil Abrão Sobrinho',
                        'taxID' => [
                            'taxID' => '01578807611',
                            'type' => 'BR:CPF',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertSame('Jamil Abrão Sobrinho', $extracted['name'] ?? null);
        $this->assertSame('01578807611', $extracted['document'] ?? null);
    }

    public function test_woovi_falls_back_to_debit_party_holder(): void
    {
        $extracted = PixPayerFromWebhook::extract('woovi', [
            'pix' => [
                'debitParty' => [
                    'holder' => [
                        'name' => 'Jamil Abrão Sobrinho',
                        'taxID' => [
                            'taxID' => '015.788.076-11',
                            'type' => 'BR:CPF',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertSame('Jamil Abrão Sobrinho', $extracted['name'] ?? null);
        $this->assertSame('01578807611', $extracted['document'] ?? null);
    }

    public function test_ignores_other_gateways_and_empty_payloads(): void
    {
        $this->assertNull(PixPayerFromWebhook::extract('woovi', [
            'charge' => [
                'customer' => [
                    'name' => 'Consumidor',
                    'taxID' => ['taxID' => '12345678909'],
                ],
            ],
        ]));
        $this->assertNull(PixPayerFromWebhook::extract('okto', [
            'Invoice' => ['status' => 'paid'],
        ]));
        $this->assertNull(PixPayerFromWebhook::extract('bspay', [
            'payer_name' => 'Alguem',
        ]));
    }
}
