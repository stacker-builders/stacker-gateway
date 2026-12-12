<?php

namespace Tests\Feature;

use App\Http\Controllers\Platform\ForgotPasswordController;
use App\Mail\PasswordResetMail;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PlatformAdminForgotPasswordTest extends TestCase
{
    public function test_reset_link_goes_only_to_platform_admin_and_screen_hides_the_address(): void
    {
        Mail::fake();
        $this->withoutVite();
        $this->configurePlatformSmtp();

        $admin = User::factory()->create([
            'role' => User::ROLE_PLATFORM_ADMIN,
            'tenant_id' => null,
            'email' => 'admin.oculto@example.test',
        ]);
        $seller = User::factory()->create([
            'role' => User::ROLE_INFOPRODUTOR,
            'email' => 'seller.nao.receber@example.test',
        ]);
        $seller->forceFill(['tenant_id' => $seller->id])->save();

        $response = $this->from('/plataforma/login')->post(route('plataforma.password.email'), [
            'email' => 'atacante@example.test',
        ]);

        $response->assertRedirect('/plataforma/login');
        $response->assertSessionHas('status', ForgotPasswordController::STATUS_SENT);
        $this->assertStringNotContainsString('@', (string) session('status'));
        $this->assertStringNotContainsString($admin->email, (string) session('status'));

        Mail::assertSent(PasswordResetMail::class, function (PasswordResetMail $mail) use ($admin) {
            return $mail->hasTo($admin->email)
                && str_contains($mail->resetUrl, 'redirect='.urlencode('/plataforma/login'));
        });
        Mail::assertNotSent(PasswordResetMail::class, fn (PasswordResetMail $mail) => $mail->hasTo($seller->email));
        Mail::assertNotSent(PasswordResetMail::class, fn (PasswordResetMail $mail) => $mail->hasTo('atacante@example.test'));

        if (Schema::hasTable('password_reset_tokens')) {
            $this->assertSame(1, (int) DB::table('password_reset_tokens')->where('email', $admin->email)->count());
            $this->assertSame(0, (int) DB::table('password_reset_tokens')->where('email', $seller->email)->count());
            $this->assertSame(0, (int) DB::table('password_reset_tokens')->where('email', 'atacante@example.test')->count());
        }

        $this->get('/plataforma/login')
            ->assertOk()
            ->assertSee(ForgotPasswordController::STATUS_SENT)
            ->assertDontSee($admin->email)
            ->assertDontSee('atacante@example.test');
    }

    private function configurePlatformSmtp(): void
    {
        Setting::set('email_provider', 'smtp', null);
        Setting::set('smtp_host', 'smtp.example.com', null);
        Setting::set('smtp_port', '587', null);
        Setting::set('smtp_encryption', 'tls', null);
        Setting::set('smtp_username', 'mailer@example.com', null);
        Setting::set('smtp_password', encrypt('secret'), null);
    }
}
