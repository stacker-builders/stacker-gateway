<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Services\Auth\CredentialSessionRevoker;
use App\Services\Platform\PlatformTotpService;
use App\Services\PlatformAuditService;
use App\Services\StorageService;
use App\Support\RemoteStorage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        if (! $user) {
            abort(403);
        }

        return Inertia::render('Platform/Profile/Index', [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'username' => $user->username,
                'avatar_url' => $user->avatar ? app(StorageService::class)->url($user->avatar) : null,
            ],
            'totp_enabled' => PlatformTotpService::isEnabledFor($user),
            'totp_pending' => PlatformTotpService::hasPendingEnrollment($user),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $user = $request->user();
        if (! $user) {
            abort(403);
        }
        // Sempre reconsultar: checks sensíveis não podem usar atributos stale da sessão.
        $user = $user->fresh();
        if (! $user) {
            abort(403);
        }

        $emailChanging = strtolower(trim((string) $request->input('email'))) !== strtolower(trim((string) $user->email));

        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user)],
            'avatar' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,gif', 'max:2048'],
        ];
        if ($emailChanging) {
            $rules['current_password'] = ['required', 'string'];
        }

        $validated = $request->validate($rules, [
            'email.unique' => 'Este e-mail já está em uso por outra conta.',
            'current_password.required' => 'Informe a senha atual para alterar o e-mail.',
        ]);

        if ($emailChanging) {
            if (! Hash::check((string) $validated['current_password'], $user->password)) {
                return redirect()->back()->withErrors(['current_password' => 'A senha atual está incorreta.'])->withInput();
            }
            if (PlatformTotpService::isEnabledFor($user)) {
                $totp = trim((string) $request->input('totp_code', ''));
                if ($totp === '' || ! PlatformTotpService::verifyCodeForUser($user, $totp)) {
                    return redirect()->back()->withErrors(['totp_code' => 'Código 2FA inválido.'])->withInput();
                }
            }
        }

        $previousEmail = (string) $user->email;
        $user->name = $validated['name'];
        if ($emailChanging) {
            $user->email = $validated['email'];
            $user->email_verified_at = null;
        }

        if ($request->hasFile('avatar')) {
            try {
                $storage = app(StorageService::class);
                if ($user->avatar && $storage->exists($user->avatar)) {
                    $storage->delete($user->avatar);
                }
                $user->avatar = $storage->putFile('avatars', $request->file('avatar'));
            } catch (\Throwable $e) {
                $message = $e instanceof \RuntimeException
                    ? $e->getMessage()
                    : RemoteStorage::friendlyErrorMessage($e);

                return redirect()->back()->withErrors(['avatar' => $message])->withInput();
            }
        }

        $user->save();

        if ($emailChanging) {
            CredentialSessionRevoker::afterSensitiveIdentityChange(
                $user->fresh(),
                $request,
                true,
                $previousEmail
            );
            PlatformAuditService::log('platform.profile.email_changed', [
                'from' => $previousEmail,
                'to' => $user->email,
            ], $request);
        }

        return redirect()->route('plataforma.profile.index')->with('success', 'Perfil atualizado.');
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        $user = $request->user()?->fresh();
        if (! $user) {
            abort(403);
        }

        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'confirmed', Password::defaults()],
        ], [
            'current_password.required' => 'Informe a senha atual.',
            'password.required' => 'O campo nova senha é obrigatório.',
            'password.confirmed' => 'A confirmação da senha não confere.',
            'password.min' => 'A senha deve ter no mínimo 8 caracteres.',
        ]);

        if (! Hash::check($validated['current_password'], $user->password)) {
            return redirect()->back()->withErrors(['current_password' => 'A senha atual está incorreta.']);
        }

        $user->password = Hash::make($validated['password']);
        $user->save();

        CredentialSessionRevoker::afterPasswordChange($user->fresh(), $request, $validated['password'], true);
        PlatformAuditService::log('platform.profile.password_changed', [], $request);

        return redirect()->route('plataforma.profile.index')->with('success', 'Senha alterada. Outras sessões foram encerradas.');
    }
}
