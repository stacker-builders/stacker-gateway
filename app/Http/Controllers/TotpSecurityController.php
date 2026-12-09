<?php

namespace App\Http\Controllers;

use App\Models\TeamAuditLog;
use App\Models\User;
use App\Services\Auth\CredentialSessionRevoker;
use App\Services\Platform\PlatformTotpService;
use App\Services\PlatformAuditService;
use App\Services\SellerActivityLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class TotpSecurityController extends Controller
{
    public function beginTotp(Request $request): JsonResponse
    {
        $user = $this->authorizedUser($request);
        $fresh = $user->fresh();

        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'totp_code' => ['nullable', 'string', 'max:16'],
        ]);

        if (! Hash::check($validated['current_password'], $fresh->password)) {
            return response()->json([
                'message' => 'Senha atual incorreta.',
                'errors' => ['current_password' => ['Senha atual incorreta.']],
            ], 422);
        }

        try {
            $data = PlatformTotpService::beginEnrollment(
                $fresh,
                $validated['totp_code'] ?? null
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'errors' => ['totp_code' => [$e->getMessage()]],
            ], 422);
        } catch (\RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 503);
        }

        return response()->json([
            'secret' => $data['secret'],
            'otpauth_url' => $data['otpauth_url'],
            'replacing_active' => PlatformTotpService::isEnabledFor($fresh),
        ]);
    }

    public function cancelTotpEnrollment(Request $request): JsonResponse|RedirectResponse
    {
        $user = $this->authorizedUser($request);
        PlatformTotpService::cancelPendingEnrollment($user->fresh());

        if ($request->expectsJson()) {
            return response()->json(['success' => true]);
        }

        return redirect()->to($this->profileUrl($user))
            ->with('success', 'Configuração 2FA pendente cancelada. O 2FA ativo foi preservado.');
    }

    public function confirmTotp(Request $request): RedirectResponse
    {
        $user = $this->authorizedUser($request);

        $validated = $request->validate([
            'totp_code' => ['required', 'string', 'max:16'],
            'current_password' => ['required', 'string'],
        ]);

        if (! Hash::check($validated['current_password'], $user->password)) {
            return redirect()->to($this->profileUrl($user))
                ->with('error', 'Senha atual incorreta.');
        }

        if (! PlatformTotpService::confirmEnrollment($user->fresh(), $validated['totp_code'])) {
            return redirect()->to($this->profileUrl($user))
                ->with('error', 'Código 2FA inválido. Tente novamente.');
        }

        $this->logTotpEvent($request, $user, 'enabled');

        return redirect()->to($this->profileUrl($user))
            ->with('success', 'Autenticação em dois fatores ativada.');
    }

    public function disableTotp(Request $request): RedirectResponse
    {
        $user = $this->authorizedUser($request);

        $validated = $request->validate([
            'totp_code' => ['required', 'string', 'max:16'],
            'current_password' => ['required', 'string'],
        ]);

        if (! Hash::check($validated['current_password'], $user->password)) {
            return redirect()->to($this->profileUrl($user))
                ->with('error', 'Senha atual incorreta.');
        }

        if (! PlatformTotpService::disable($user->fresh(), $validated['totp_code'])) {
            return redirect()->to($this->profileUrl($user))
                ->with('error', 'Código 2FA inválido.');
        }

        CredentialSessionRevoker::afterSensitiveIdentityChange($user->fresh(), $request, true);
        $this->logTotpEvent($request, $user, 'disabled');

        return redirect()->to($this->profileUrl($user))
            ->with('success', 'Autenticação em dois fatores desativada.');
    }

    private function authorizedUser(Request $request): User
    {
        $user = $request->user();
        if ($user === null || (! $user->canAccessPlatformPanel() && ! $user->canAccessSellerPanel())) {
            abort(403);
        }

        $fresh = $user->fresh();
        if ($fresh === null || (! $fresh->canAccessPlatformPanel() && ! $fresh->canAccessSellerPanel())) {
            abort(403);
        }

        return $fresh;
    }

    private function profileUrl(User $user): string
    {
        return $user->canAccessPlatformPanel()
            ? route('plataforma.profile.index')
            : route('profile.index');
    }

    private function logTotpEvent(Request $request, User $user, string $action): void
    {
        if ($user->canAccessPlatformPanel()) {
            PlatformAuditService::log('platform.security.totp_'.$action, [], $request);

            return;
        }

        if ($user->tenant_id && $user->canAccessSellerPanel()) {
            TeamAuditLog::create([
                'tenant_id' => $user->tenant_id,
                'actor_user_id' => $user->id,
                'action' => 'auth.security.totp_'.$action,
                'metadata' => [
                    'method' => $request->method(),
                    'path' => $request->path(),
                ],
                'ip' => $request->ip(),
                'user_agent' => (string) $request->userAgent(),
            ]);
            SellerActivityLogService::record(
                actor: $user,
                action: $action === 'enabled'
                    ? SellerActivityLogService::AUTH_TOTP_ENABLED
                    : SellerActivityLogService::AUTH_TOTP_DISABLED,
                request: $request,
            );
        }
    }
}
