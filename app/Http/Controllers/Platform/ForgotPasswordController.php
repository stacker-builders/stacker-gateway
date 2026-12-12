<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\PlatformAuditService;
use App\Services\TenantMailConfigService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Throwable;

class ForgotPasswordController extends Controller
{
    public const STATUS_SENT = 'A senha foi enviada para o e-mail do administrador.';

    public function __construct(
        protected TenantMailConfigService $mailConfig
    ) {}

    /**
     * Envia o link de redefinição somente para as contas que acessam o painel da plataforma.
     * O endereço digitado na requisição é ignorado e nunca volta na resposta.
     */
    public function sendResetLink(Request $request): RedirectResponse
    {
        $admins = User::query()
            ->where(function ($query) {
                $query->where(function ($platform) {
                    $platform->where('role', User::ROLE_PLATFORM_ADMIN)->whereNull('tenant_id');
                })->orWhere('role', User::ROLE_ADMIN);
            })
            ->orderBy('id')
            ->get()
            ->filter(fn (User $user) => $user->canAccessPlatformPanel() && filter_var($user->email, FILTER_VALIDATE_EMAIL))
            ->values();

        if ($admins->isEmpty()) {
            return back()->with('status', self::STATUS_SENT);
        }

        try {
            $this->mailConfig->applyForPasswordReset($admins->first());
            $this->mailConfig->assertSmtpHostIsConfigured();
            config(['mail.default' => 'smtp']);
            Mail::purge('smtp');
            app()->instance('password_reset_redirect', '/plataforma/login');
        } catch (Throwable $e) {
            Log::warning('PlatformForgotPassword: SMTP não aplicado.', [
                'admin_ids' => $admins->pluck('id')->all(),
                'message' => $e->getMessage(),
            ]);

            return back()->withErrors([
                'email' => 'Não foi possível enviar o e-mail. Tente novamente mais tarde.',
            ]);
        }

        $sent = false;
        $throttled = false;

        foreach ($admins as $admin) {
            try {
                $status = Password::sendResetLink(['email' => $admin->getEmailForPasswordReset()]);
            } catch (Throwable $e) {
                Log::error('PlatformForgotPassword: falha ao enviar link.', [
                    'user_id' => $admin->id,
                    'message' => $e->getMessage(),
                ]);

                return back()->withErrors([
                    'email' => 'Não foi possível enviar o e-mail. Tente novamente mais tarde.',
                ]);
            }

            if ($status === Password::RESET_LINK_SENT) {
                $sent = true;
                PlatformAuditService::log('platform.auth.password_reset_link_sent', [
                    'user_id' => $admin->id,
                ], $request);
            } elseif ($status === Password::RESET_THROTTLED) {
                $throttled = true;
            }
        }

        if (! $sent && $throttled) {
            return back()->withErrors([
                'email' => 'Aguarde um minuto antes de solicitar um novo link.',
            ]);
        }

        return back()->with('status', self::STATUS_SENT);
    }
}
