<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureInstalled;
use App\Http\Middleware\EnsureStackerLicense;
use App\Models\KycDocument;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * P2.3 — R2-16 antiabuso upload KYC (rate + quota + limpeza supersede).
 */
class P2_3KycUploadAbuseTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([
            EnsureInstalled::class,
            EnsureStackerLicense::class,
            ValidateCsrfToken::class,
        ]);
    }

    private function createSeller(): User
    {
        $seller = User::query()->create([
            'name' => 'Seller KYC Abuse',
            'email' => 'kyc-abuse-'.uniqid('', true).'@example.test',
            'password' => Hash::make('password'),
            'role' => User::ROLE_INFOPRODUTOR,
            'person_type' => 'pf',
            'identity_document_type' => 'rg',
            'kyc_status' => User::KYC_NOT_SUBMITTED,
            'account_status' => 'pending',
        ]);
        $seller->update(['tenant_id' => $seller->id]);

        return $seller->fresh();
    }

    private function jpeg(): UploadedFile
    {
        return UploadedFile::fake()->image('doc.jpg', 800, 600);
    }

    public function test_kyc_upload_limiter_registers_user_and_ip_buckets(): void
    {
        $seller = $this->createSeller();
        $request = \Illuminate\Http\Request::create('/kyc/document', 'POST');
        $request->setUserResolver(fn () => $seller);

        $callback = RateLimiter::limiter('kyc-upload');
        $this->assertNotNull($callback);
        $limits = $callback($request);
        $this->assertIsArray($limits);
        $this->assertCount(4, $limits);
        foreach ($limits as $limit) {
            $this->assertInstanceOf(Limit::class, $limit);
        }
    }

    public function test_kyc_document_route_uses_named_kyc_upload_throttle(): void
    {
        $route = app('router')->getRoutes()->getByName('kyc.document');
        $this->assertNotNull($route);
        $middleware = $route->gatherMiddleware();
        $this->assertContains('throttle:kyc-upload', $middleware);
        $this->assertNotContains('throttle:30,1', $middleware);

        $store = app('router')->getRoutes()->getByName('kyc.store');
        $this->assertContains('throttle:kyc-upload', $store->gatherMiddleware());
    }

    public function test_upload_returns_429_after_user_burst(): void
    {
        Storage::fake('local');
        config([
            'getfy.kyc_security.rate_limits.upload_per_minute_user' => 2,
            'getfy.kyc_security.rate_limits.upload_per_hour_user' => 100,
            'getfy.kyc_security.rate_limits.upload_per_day_user' => 100,
            'getfy.kyc_security.rate_limits.upload_per_minute_ip' => 100,
            'getfy.kyc_security.max_uploads_per_day' => 100,
            'getfy.kyc_security.max_replacements_per_kind_per_day' => 100,
        ]);

        $seller = $this->createSeller();

        $this->actingAs($seller)
            ->postJson(route('kyc.document'), [
                'field' => 'rg_front',
                'rg_front' => $this->jpeg(),
            ])
            ->assertOk();

        $this->actingAs($seller)
            ->postJson(route('kyc.document'), [
                'field' => 'rg_back',
                'rg_back' => $this->jpeg(),
            ])
            ->assertOk();

        $this->actingAs($seller)
            ->postJson(route('kyc.document'), [
                'field' => 'address_proof',
                'address_proof' => $this->jpeg(),
            ])
            ->assertStatus(429)
            ->assertJsonPath('message', fn ($m) => is_string($m) && $m !== '');
    }

    public function test_daily_kind_quota_blocks_flood_without_pii(): void
    {
        Storage::fake('local');
        config([
            'getfy.kyc_security.rate_limits.upload_per_minute_user' => 100,
            'getfy.kyc_security.rate_limits.upload_per_hour_user' => 100,
            'getfy.kyc_security.rate_limits.upload_per_day_user' => 100,
            'getfy.kyc_security.rate_limits.upload_per_minute_ip' => 100,
            'getfy.kyc_security.max_uploads_per_day' => 100,
            'getfy.kyc_security.max_replacements_per_kind_per_day' => 2,
            'getfy.kyc_security.max_total_bytes_per_user' => 104_857_600,
        ]);

        $seller = $this->createSeller();

        $this->actingAs($seller)->postJson(route('kyc.document'), [
            'field' => 'rg_front',
            'rg_front' => $this->jpeg(),
        ])->assertOk();

        $this->actingAs($seller)->postJson(route('kyc.document'), [
            'field' => 'rg_front',
            'rg_front' => $this->jpeg(),
        ])->assertOk();

        $denied = $this->actingAs($seller)->postJson(route('kyc.document'), [
            'field' => 'rg_front',
            'rg_front' => $this->jpeg(),
        ]);
        $denied->assertStatus(422);
        $body = $denied->json();
        $this->assertStringContainsString('Limite', json_encode($body));
        $this->assertStringNotContainsString($seller->email, json_encode($body));
    }

    public function test_supersede_removes_previous_blob_and_keeps_tenant_isolation(): void
    {
        Storage::fake('local');
        config([
            'getfy.kyc_security.rate_limits.upload_per_minute_user' => 100,
            'getfy.kyc_security.rate_limits.upload_per_hour_user' => 100,
            'getfy.kyc_security.rate_limits.upload_per_day_user' => 100,
            'getfy.kyc_security.rate_limits.upload_per_minute_ip' => 100,
            'getfy.kyc_security.max_replacements_per_kind_per_day' => 100,
        ]);

        $a = $this->createSeller();
        $b = $this->createSeller();

        $this->actingAs($a)->postJson(route('kyc.document'), [
            'field' => 'rg_front',
            'rg_front' => $this->jpeg(),
        ])->assertOk();

        $first = KycDocument::query()->where('user_id', $a->id)->where('kind', 'rg_front')->active()->first();
        $this->assertNotNull($first);
        $oldPath = $first->disk_path;
        Storage::disk('local')->assertExists($oldPath);

        $this->actingAs($a)->postJson(route('kyc.document'), [
            'field' => 'rg_front',
            'rg_front' => $this->jpeg(),
        ])->assertOk();

        $first->refresh();
        $this->assertNotNull($first->superseded_at);
        $this->assertSame('', (string) $first->disk_path);
        Storage::disk('local')->assertMissing($oldPath);

        $active = KycDocument::query()->where('user_id', $a->id)->where('kind', 'rg_front')->active()->first();
        $this->assertNotNull($active);
        Storage::disk('local')->assertExists($active->disk_path);

        $this->actingAs($b)->postJson(route('kyc.document'), [
            'field' => 'rg_front',
            'rg_front' => $this->jpeg(),
        ])->assertOk();

        $this->assertSame(1, KycDocument::query()->where('user_id', $b->id)->whereNull('superseded_at')->count());
        $this->assertSame(1, KycDocument::query()->where('user_id', $a->id)->whereNull('superseded_at')->count());
        $this->assertNotEquals(
            KycDocument::query()->where('user_id', $a->id)->active()->value('disk_path'),
            KycDocument::query()->where('user_id', $b->id)->active()->value('disk_path')
        );
    }

    public function test_guest_cannot_upload_kyc_document(): void
    {
        Storage::fake('local');

        $this->postJson(route('kyc.document'), [
            'field' => 'rg_front',
            'rg_front' => $this->jpeg(),
        ])->assertUnauthorized();
    }

    public function test_defaults_stricter_than_pre_p23_throttle_30(): void
    {
        $perMin = (int) config('getfy.kyc_security.rate_limits.upload_per_minute_user');
        $perHour = (int) config('getfy.kyc_security.rate_limits.upload_per_hour_user');
        $this->assertLessThanOrEqual(6, $perMin);
        $this->assertLessThanOrEqual(15, $perHour);
        $this->assertLessThan(30, $perMin);
    }
}
