<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Auth\CredentialSessionRevoker;
use App\Support\DockerEnvBootstrap;
use App\Support\DockerSetupState;
use App\Support\HtmlSanitizer;
use App\Support\InstallerGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class CreateFirstAdminController extends Controller
{
    /**
     * Show the form to create the first admin user.
     * P0.6: users vazio NÃO autoriza sozinho — exige prova de instalação.
     */
    public function show(Request $request): Response|RedirectResponse
    {
        if (DockerSetupState::isDocker() && ! DockerSetupState::isSetupDone()) {
            return redirect('/docker-setup');
        }

        DockerEnvBootstrap::ensureAppKey();
        DockerEnvBootstrap::ensureUsersSchemaReady();

        if (User::count() > 0) {
            return redirect()->route('login');
        }

        if (! $this->assertBootstrapAuthorized($request)) {
            abort(403, 'Criação do administrador exige autorização do instalador.');
        }

        return Inertia::render('Auth/CreateFirstAdmin', [
            'admin_bootstrap_required' => true,
        ]);
    }

    /**
     * Create the first admin user. Only when User::count() === 0 + bootstrap auth.
     */
    public function store(Request $request): RedirectResponse
    {
        if (DockerSetupState::isDocker() && ! DockerSetupState::isSetupDone()) {
            return redirect('/docker-setup');
        }

        DockerEnvBootstrap::ensureAppKey();
        DockerEnvBootstrap::ensureUsersSchemaReady();

        if (! $this->assertBootstrapAuthorized($request)) {
            abort(403, 'Criação do administrador exige autorização do instalador.');
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        try {
            $user = DB::transaction(function () use ($validated) {
                // P0.5: lock consultivo — tabela vazia não trava com FOR UPDATE em “first()”.
                $driver = DB::connection()->getDriverName();
                if ($driver === 'pgsql') {
                    DB::select('select pg_advisory_xact_lock(?)', [0x476546795F41444D]); // "GeFy_ADM"
                } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
                    $got = DB::selectOne('select GET_LOCK(?, 10) as l', ['getfy_create_first_admin']);
                    if (! $got || (int) ($got->l ?? 0) !== 1) {
                        abort(429, 'Criação do administrador em andamento. Tente novamente.');
                    }
                }

                if (User::query()->exists()) {
                    abort(403, 'O primeiro administrador já foi criado.');
                }

                return User::create([
                    'name' => HtmlSanitizer::plainText($validated['name'], 255),
                    'email' => $validated['email'],
                    'password' => $validated['password'],
                    'role' => User::ROLE_PLATFORM_ADMIN,
                    'tenant_id' => null,
                ]);
            });
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            $friendly = DockerEnvBootstrap::friendlyDatabaseError($e);
            throw \Illuminate\Validation\ValidationException::withMessages([
                'email' => $friendly ?? 'Não foi possível criar o administrador. Tente novamente em instantes.',
            ]);
        }

        InstallerGuard::consumeAdminBootstrapToken();
        InstallerGuard::clearAdminBootstrapCookie();

        Auth::login($user);
        $request->session()->regenerate();
        CredentialSessionRevoker::stampSession($request, $user);

        return redirect()->intended(route('plataforma.dashboard'));
    }

    private function assertBootstrapAuthorized(Request $request): bool
    {
        $provided = $request->cookie(InstallerGuard::COOKIE_ADMIN_BOOTSTRAP)
            ?? $request->header('X-Installer-Token')
            ?? $request->input('installer_token')
            ?? $request->input('admin_bootstrap_token');

        return InstallerGuard::assertAdminBootstrapValid(is_string($provided) ? $provided : null);
    }
}
