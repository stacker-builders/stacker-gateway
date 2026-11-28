<?php

namespace Tests\Unit;

use App\Models\Product;
use App\Services\AffiliateConversionPixels;
use Tests\TestCase;

class ProductNormalizePixelIdTest extends TestCase
{
    public function test_normalize_pixel_id_strips_non_digits(): void
    {
        $this->assertSame('123456789012345', Product::normalizePixelIdString('ID: 123456789012345'));
    }

    public function test_normalize_conversion_pixel_block_sanitizes_meta_pixel_id(): void
    {
        $block = Product::normalizeConversionPixelBlock([
            'enabled' => true,
            'entries' => [
                ['id' => 'x', 'pixel_id' => 'Pixel 9876543210987', 'access_token' => ''],
            ],
        ], 'meta');

        $this->assertSame('9876543210987', $block['entries'][0]['pixel_id'] ?? null);
        $this->assertSame('', $block['entries'][0]['name'] ?? null);
    }

    public function test_normalize_conversion_pixel_block_keeps_meta_pixel_name(): void
    {
        $block = Product::normalizeConversionPixelBlock([
            'enabled' => true,
            'entries' => [
                ['id' => 'x', 'name' => '  Campanha principal  ', 'pixel_id' => '1234567890', 'access_token' => 'tok'],
            ],
        ], 'meta');

        $this->assertSame('Campanha principal', $block['entries'][0]['name'] ?? null);
        $this->assertSame('1234567890', $block['entries'][0]['pixel_id'] ?? null);
    }

    public function test_tiktok_pixel_id_keeps_letters(): void
    {
        $block = Product::normalizeConversionPixelBlock([
            'enabled' => true,
            'entries' => [
                ['id' => 'x', 'pixel_id' => ' DC5KH7RC77U0A5LSRITG. ', 'access_token' => 'tok'],
            ],
        ], 'tiktok');

        $this->assertSame('DC5KH7RC77U0A5LSRITG', $block['entries'][0]['pixel_id'] ?? null);
        $this->assertSame('tok', $block['entries'][0]['access_token'] ?? null);
    }

    public function test_meta_pixel_id_still_drops_letters(): void
    {
        $block = Product::normalizeConversionPixelBlock([
            'enabled' => true,
            'entries' => [
                ['id' => 'x', 'pixel_id' => 'DC5KH7RC77U0A5LSRITG', 'access_token' => 'tok'],
            ],
        ], 'meta');

        $this->assertSame('577705', $block['entries'][0]['pixel_id'] ?? null);
    }

    public function test_public_pixel_payload_omits_access_token(): void
    {
        $pixels = [
            'meta' => [
                'enabled' => true,
                'access_token' => 'legacy-meta',
                'entries' => [
                    ['pixel_id' => '1234567890123', 'access_token' => 'meta-secret'],
                ],
            ],
            'tiktok' => [
                'enabled' => true,
                'entries' => [
                    ['pixel_id' => 'DC5KH7RC77U0A5LSRITG', 'access_token' => 'tiktok-secret'],
                ],
            ],
        ];

        $public = AffiliateConversionPixels::forBrowser($pixels);

        $this->assertArrayNotHasKey('access_token', $public['meta']);
        $this->assertArrayNotHasKey('access_token', $public['meta']['entries'][0]);
        $this->assertArrayNotHasKey('access_token', $public['tiktok']['entries'][0]);
        $this->assertSame('1234567890123', $public['meta']['entries'][0]['pixel_id']);
        $this->assertSame('DC5KH7RC77U0A5LSRITG', $public['tiktok']['entries'][0]['pixel_id']);
        $this->assertSame('meta-secret', $pixels['meta']['entries'][0]['access_token']);
        $this->assertSame('tiktok-secret', $pixels['tiktok']['entries'][0]['access_token']);
    }
}
