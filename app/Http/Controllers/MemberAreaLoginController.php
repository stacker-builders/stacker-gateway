<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\User;
use App\Services\Auth\CredentialSessionRevoker;
use App\Services\MemberAccessGrantService;
use App\Services\MemberAreaMagicAccessToken;
use App\Services\MemberStudentActivityLogService;
use App\Services\StorageService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class MemberAreaLoginController extends Controller
{
    public function __construct(
        protected MemberAreaMagicAccessToken $magicTokens,
        protected MemberAccessGrantService $memberAccessGrant,
        protected MemberStudentActivityLogService $studentActivity,
    ) {}

    public function showLoginForm(Request $request, string $slug): Response|RedirectResponse
    {
        $product = $request->route('product') ?? $request->attributes->get('member_area_product');
        if (! $product instanceof Product || $product->type !== Product::TYPE_AREA_MEMBROS) {
            abort(404, 'Área de membros não encontrada.');
        }
        $slug = $request->route('slug') ?? $request->attributes->get('member_area_slug') ?? $slug;
        if (Auth::check() && $this->memberAccessGrant->userHasMemberAreaAccess(Auth::user(), $product)) {
            return redirect()->to($this->memberAreaHomePath($request, $slug));
        }
        $config = (new StorageService($product->tenant_id))->resolveMediaUrlsInConfig($product->member_area_config ?? []) ?? [];
        $loginConfig = $config['login'] ?? [];
        $usesPathPrefix = $this->usesPathSlugPrefix($request);

        return Inertia::render('MemberAreaApp/Login', [
            'slug' => $slug,
            'product' => [
                'name' => $product->name,
                'logo_light' => $loginConfig['logo'] ?? ($config['logos']['logo_light'] ?? ''),
                'logo_dark' => $config['logos']['logo_dark'] ?? '',
                'title' => $loginConfig['title'] ?? 'Área de Membros',
                'subtitle' => $loginConfig['subtitle'] ?? 'Entre com seu e-mail e senha',
                'background_image' => $loginConfig['background_image'] ?? '',
                'background_color' => $loginConfig['background_color'] ?? '#18181b',
                'primary_color' => $loginConfig['primary_color'] ?? '#0ea5e9',
                'login_without_password' => (bool) ($loginConfig['login_without_password'] ?? false),
                'login_without_password_url' => ! empty($loginConfig['login_without_password'])
                    ? ($usesPathPrefix ? url('/m/'.$slug.'/login-without-password') : url('/login-without-password'))
                    : null,
            ],
        ]);
    }

    public function login(Request $request, string $slug): RedirectResponse
    {
        $product = $request->route('product') ?? $request->attributes->get('member_area_product');
        if (! $product instanceof Product || $product->type !== Product::TYPE_AREA_MEMBROS) {
            abort(404, 'Área de membros não encontrada.');
        }
        $slug = $request->route('slug') ?? $request->attributes->get('member_area_slug') ?? $slug;
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required'],
        ]);
        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            return back()->withErrors(['email' => 'Credenciais inválidas.'])->onlyInput('email');
        }
        $request->session()->regenerate();
        if (! $this->memberAccessGrant->userHasMemberAreaAccess(Auth::user(), $product)) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return back()->withErrors(['email' => 'Você não tem acesso a esta área.'])->onlyInput('email');
        }

        CredentialSessionRevoker::stampSession($request, Auth::user());
        $this->studentActivity->recordLogin(Auth::user(), $product, $request);

        return redirect()->intended($this->memberAreaHomePath($request, $slug));
    }

    public function loginWithoutPassword(Request $request, string $slug): RedirectResponse
    {
        $product = $request->route('product') ?? $request->attributes->get('member_area_product');
        if (! $product instanceof Product || $product->type !== Product::TYPE_AREA_MEMBROS) {
            abort(404, 'Área de membros não encontrada.');
        }
        $slug = $request->route('slug') ?? $request->attributes->get('member_area_slug') ?? $slug;
        $loginConfig = $product->member_area_config['login'] ?? [];
        if (empty($loginConfig['login_without_password'])) {
            return back()->withErrors(['email' => 'Login apenas com e-mail não está habilitado para esta área.'])->onlyInput('email');
        }
        $request->validate(['email' => ['required', 'email']]);
        $user = User::where('email', $request->input('email'))->first();
        if (! $user || $user->canAccessPanel()) {
            return back()->withErrors(['email' => 'Credenciais inválidas.'])->onlyInput('email');
        }
        if (! $this->memberAccessGrant->userHasMemberAreaAccess($user, $product)) {
            return back()->withErrors(['email' => 'Credenciais inválidas.'])->onlyInput('email');
        }
        Auth::login($user, $request->boolean('remember'));
        $request->session()->regenerate();
        CredentialSessionRevoker::stampSession($request, $user);
        $this->studentActivity->recordLogin($user, $product, $request);

        return redirect()->intended($this->memberAreaHomePath($request, $slug));
    }

    public function magicAccess(Request $request, string $slug): RedirectResponse
    {
        $product = $request->route('product') ?? $request->attributes->get('member_area_product');
        if (! $product instanceof Product || $product->type !== Product::TYPE_AREA_MEMBROS) {
            abort(404, 'Área de membros não encontrada.');
        }
        $slug = $request->route('slug') ?? $request->attributes->get('member_area_slug') ?? $slug;
        $userId = $request->attributes->get('member_area_magic_user_id');
        if ($userId === null) {
            $userId = (int) $request->query('u', 0);
        } else {
            $userId = (int) $userId;
        }
        $user = $userId > 0 ? User::find($userId) : null;
        if (! $user || ! $this->memberAccessGrant->userHasMemberAreaAccess($user, $product)) {
            return redirect()->to($this->memberAreaLoginPath($request, $slug))->with('error', 'Link inválido ou expirado.');
        }
        Auth::login($user);
        $request->session()->regenerate();
        CredentialSessionRevoker::stampSession($request, $user);
        $magicToken = $request->query('m');
        if (is_string($magicToken) && $magicToken !== '') {
            $this->magicTokens->consume($magicToken, $product);
        }
        $this->studentActivity->recordLogin($user, $product, $request);

        return redirect()->intended($this->memberAreaHomePath($request, $slug));
    }

    public function magicAccessHost(Request $request): RedirectResponse
    {
        $product = $request->route('product') ?? $request->attributes->get('member_area_product');
        if (! $product instanceof Product || $product->type !== Product::TYPE_AREA_MEMBROS) {
            abort(404, 'Área de membros não encontrada.');
        }
        $userId = $request->attributes->get('member_area_magic_user_id');
        if ($userId === null) {
            $userId = (int) $request->query('u', 0);
        } else {
            $userId = (int) $userId;
        }
        $user = $userId > 0 ? User::find($userId) : null;
        if (! $user || ! $this->memberAccessGrant->userHasMemberAreaAccess($user, $product)) {
            return redirect()->to('/login')->with('error', 'Link inválido ou expirado.');
        }
        Auth::login($user);
        $request->session()->regenerate();
        CredentialSessionRevoker::stampSession($request, $user);
        $magicToken = $request->query('m');
        if (is_string($magicToken) && $magicToken !== '') {
            $this->magicTokens->consume($magicToken, $product);
        }
        $this->studentActivity->recordLogin($user, $product, $request);

        return redirect()->to('/');
    }

    /**
     * Path relativo da home da área no host atual (evita route() absoluto via APP_URL).
     */
    private function memberAreaHomePath(Request $request, string $slug): string
    {
        return $this->usesPathSlugPrefix($request) ? '/m/'.$slug : '/';
    }

    private function memberAreaLoginPath(Request $request, string $slug): string
    {
        return $this->usesPathSlugPrefix($request) ? '/m/'.$slug.'/login' : '/login';
    }

    private function usesPathSlugPrefix(Request $request): bool
    {
        if ($request->route('slug') !== null) {
            return true;
        }

        $accessType = $request->attributes->get('member_area_access_type');
        if (in_array($accessType, ['subdomain', 'custom'], true)) {
            return false;
        }

        return str_starts_with('/'.$request->path(), '/m/');
    }
}
