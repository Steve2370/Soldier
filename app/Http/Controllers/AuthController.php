<?php

namespace App\Http\Controllers;

use App\Helpers\SessionHelper;
use App\Http\Controllers\Vault\UnlockController;
use App\Http\Requests\Auth\ConnexionRequest;
use App\Http\Requests\Auth\InscriptionRequest;
use App\Mail\NouvelleConnexionMail;
use App\Models\User;
use App\Services\Auth\AccountEmailResolver;
use App\Services\Auth\Contracts\UserRegistrationNotificationInterface;
use App\Services\Auth\ExtensionHandoffService;
use App\Services\Auth\KnownDeviceService;
use App\Services\Auth\MfaChallengeService;
use App\Services\Auth\MfaService;
use App\Services\Auth\UnverifiedAccountRelease;
use App\Services\Auth\UserRegistrationService;
use App\Services\Logs\ActivityLogService;
use App\Services\Notifications\Contracts\MailDeliveryInterface;
use App\Services\Vault\VaultSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Laravel\Socialite\Socialite;

/**
 * Authentification du compte (zero-knowledge, docs/ZERO_KNOWLEDGE.md).
 *
 * Le serveur vérifie le mot de passe du COMPTE (ou OAuth, ou une passkey) puis le
 * second facteur. Le master password n'est jamais envoyé : une fois connecté,
 * l'utilisateur déverrouille son coffre dans le navigateur (/deverrouiller).
 */
class AuthController extends Controller
{
    public function __construct(
        private readonly ExtensionHandoffService $extensionHandoff,
        private readonly MfaService $mfaService,
        private readonly UserRegistrationService $userRegistration,
        private readonly UserRegistrationNotificationInterface $registrationNotifications,
        private readonly MfaChallengeService $mfaChallenge,
        private readonly AccountEmailResolver $emails,
        private readonly MailDeliveryInterface $mailDelivery,
        private readonly VaultSession $vault,
        private readonly UnverifiedAccountRelease $squattedAccounts,
        private readonly KnownDeviceService $devices,
    ) {}

    public function showInscription(): View|RedirectResponse
    {
        if (Auth::check()) {
            return redirect()->route('dashboard');
        }

        return view('auth.inscription');
    }

    /** Les clés ont été générées dans le navigateur ; seules leurs versions chiffrées arrivent ici. */
    public function inscrire(InscriptionRequest $request): JsonResponse
    {
        try {
            $user = $this->userRegistration->inscrire($request->validated());
        } catch (\Throwable $exception) {
            \Log::error('Échec de la création d’un compte.', ['exception' => $exception::class]);

            return response()->json(['errors' => [
                'email' => ['La création du compte est momentanément indisponible. Réessayez plus tard.'],
            ]], 503);
        }

        Auth::login($user);
        $request->session()->regenerate();
        $this->vault->grant($user);
        $this->devices->remember($user);

        $notificationEnvoyee = $this->registrationNotifications->envoyer($user);
        ActivityLogService::log('inscription', 'Nouveau compte créé', $user->id);

        session()->flash('toast', [
            'type' => $notificationEnvoyee ? 'info' : 'warning',
            'titre' => 'Vérifiez votre email',
            'message' => $notificationEnvoyee
                ? 'Un lien de vérification a été envoyé à '.$user->email
                : 'Votre compte est créé. L’envoi de l’email a échoué ; demandez un nouveau lien.',
        ]);

        return response()->json(['user_id' => $user->id, 'redirect' => route('verification.notice')], 201);
    }

    public function showConnexion(): View|RedirectResponse
    {
        if (Auth::check()) {
            return redirect()->route('dashboard');
        }

        return view('auth.connexion-email');
    }

    public function verifierEmail(Request $request): RedirectResponse
    {
        $request->validate(['email' => ['required', 'email']]);
        session(['login_email' => strtolower(trim((string) $request->email))]);

        return redirect()->route('connexion.password');
    }

    public function showPassword(): View|RedirectResponse
    {
        if (Auth::check()) {
            return redirect()->route('dashboard');
        }
        if (! session('login_email')) {
            return redirect()->route('connexion');
        }

        return view('auth.connexion-password');
    }

    /** Mot de passe du compte uniquement ; le master password reste dans le navigateur. */
    public function connecter(ConnexionRequest $request): RedirectResponse
    {
        $email = session('login_email');
        if (! $email) {
            return redirect()->route('connexion');
        }

        $candidate = $this->emails->find($email);
        if (! $this->emails->passwordMatches($candidate, (string) $request->password)) {
            ActivityLogService::log('connexion_echec', 'Mot de passe du compte refusé', $candidate?->id);

            return back()->withErrors(['password' => 'Mot de passe du compte incorrect.']);
        }

        \Log::info('Login attempt', ['user_id' => $candidate->id, 'ip' => $request->ip()]);

        if ($this->mfaChallenge->required($candidate)) {
            return $this->mfaChallenge->begin($candidate, $request->boolean('remember'))
                ? redirect()->route('mfa.verify')
                : redirect()->route('connexion')->withErrors(['email' => 'Impossible d’envoyer le code MFA. Réessayez plus tard.']);
        }

        session()->forget('login_email');
        Auth::login($candidate, $request->boolean('remember'));
        $request->session()->regenerate();
        ActivityLogService::log('connexion', 'Connexion par email/mot de passe', $candidate->id);
        $this->notifierConnexion($request, $candidate);

        return $this->versCoffre($request, $candidate);
    }

    public function showMfa(): View|RedirectResponse
    {
        if (! SessionHelper::obtenirMfaUserIdPending()) {
            return redirect()->route('connexion');
        }

        return view('auth.mfa', ['typeMfa' => SessionHelper::typeMfaPending()]);
    }

    public function renvoyerMfa(): RedirectResponse
    {
        $id = SessionHelper::obtenirMfaUserIdPending();
        if (! $id || SessionHelper::typeMfaPending() !== 'email') {
            return redirect()->route('connexion')->withErrors(['email' => 'Session MFA expirée. Reconnectez-vous.']);
        }
        try {
            $this->mfaService->envoyerCodeEmail(User::findOrFail($id));
        } catch (\Throwable $exception) {
            \Log::warning('Renvoi MFA indisponible.', ['exception' => $exception::class]);

            return back()->withErrors(['code' => 'Envoi indisponible. Réessayez plus tard.']);
        }

        return redirect()->route('mfa.verify')->with('toast', ['type' => 'info', 'titre' => 'Code envoyé', 'message' => 'Utilisez le dernier code reçu.']);
    }

    public function verifierMfa(Request $request): RedirectResponse
    {
        $request->validate([
            'code' => ['required', 'string', 'regex:/^(?:[0-9]{6}|[A-Z2-9]{4}-[A-Z2-9]{4}-[A-Z2-9]{4})$/i'],
        ]);

        $userId = SessionHelper::obtenirMfaUserIdPending();
        if (! $userId) {
            SessionHelper::effacer();

            return redirect()->route('connexion')->withErrors(['code' => 'Session expirée. Reconnectez-vous.']);
        }

        $user = User::findOrFail($userId);
        if (! $this->mfaChallenge->stillValid($user)) {
            SessionHelper::effacer();

            return redirect()->route('connexion')->withErrors(['email' => 'Le mot de passe de ce compte a changé. Reconnectez-vous.']);
        }
        if (! $this->mfaService->verifierCode($user, (string) $request->input('code'), SessionHelper::typeMfaPending())) {
            ActivityLogService::log('mfa_echec', 'Second facteur refusé', $user->id);

            return back()->withErrors(['code' => 'Code incorrect ou expiré.']);
        }

        $remember = SessionHelper::mfaRemember();
        $via = SessionHelper::mfaVia();
        SessionHelper::effacerMfaPendante();
        session()->forget('login_email');
        Auth::login($user, $remember);
        $request->session()->regenerate();
        SessionHelper::marquerMfaVerifie();
        ActivityLogService::log('connexion_mfa', 'Connexion avec MFA validé', $userId, ['via' => $via]);
        if ($via === 'password') {
            $this->notifierConnexion($request, $user);
        }

        return $this->versCoffre($request, $user);
    }

    public function deconnexion(Request $request): RedirectResponse
    {
        ActivityLogService::log('deconnexion', 'Déconnexion', auth()->id());

        SessionHelper::effacer();
        $this->vault->forget();
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('connexion')->with('toast', [
            'type' => 'info',
            'titre' => 'Déconnecté',
            'message' => 'Vous avez été déconnecté avec succès.',
        ]);
    }

    public function redirectGithub(Request $request): RedirectResponse
    {
        $this->memoriserRedirectionExtension($request);

        return Socialite::driver('github')->redirect();
    }

    public function callbackGithub(Request $request): RedirectResponse
    {
        return $this->handleOauthCallback($request, 'github');
    }

    public function redirectGoogle(Request $request): RedirectResponse
    {
        $this->memoriserRedirectionExtension($request);

        return Socialite::driver('google')->redirect();
    }

    public function callbackGoogle(Request $request): RedirectResponse
    {
        return $this->handleOauthCallback($request, 'google');
    }

    /** Anciens liens vers la page « master password OAuth » : le déverrouillage se fait désormais ici. */
    public function ancienneConfigurationOauth(): RedirectResponse
    {
        return redirect()->route('coffre.deverrouiller');
    }

    private function handleOauthCallback(Request $request, string $provider): RedirectResponse
    {
        try {
            $oauthUser = Socialite::driver($provider)->user();
        } catch (\Throwable $e) {
            \Log::warning('Échec de récupération du profil OAuth.', ['provider' => $provider, 'exception' => $e::class]);

            return redirect()->route('connexion')->withErrors(['email' => 'Authentification OAuth échouée. Réessayez.']);
        }

        $user = User::where('oauth_provider', $provider)->where('oauth_id', $oauthUser->getId())->first();

        $oauthEmail = $oauthUser->getEmail();
        $oauthRaw = $oauthUser->getRaw();
        // Socialite's GitHub driver requests user:email and selects only a
        // primary verified address; Google supplies an explicit boolean claim.
        if (! filter_var($oauthEmail, FILTER_VALIDATE_EMAIL)
            || ($provider === 'google' && ($oauthRaw['email_verified'] ?? null) !== true)
            || ($provider === 'github' && isset($oauthRaw['verified']) && $oauthRaw['verified'] !== true)) {
            return redirect()->route('connexion')->withErrors(['email' => 'L’adresse email du fournisseur OAuth n’est pas vérifiée.']);
        }

        // Le fournisseur prouve que l'adresse appartient à cette personne : un compte vide, créé
        // par quelqu'un d'autre et jamais vérifié, ne doit pas lui barrer la route.
        if (! $user) {
            $this->squattedAccounts->releaseForProvenOwner($oauthEmail);
        }

        if (! $user && User::withTrashed()->whereRaw('LOWER(email) = ?', [mb_strtolower($oauthEmail)])->exists()) {
            return redirect()->route('connexion')->withErrors([
                'email' => 'Un compte existe déjà avec cette adresse. Connectez-vous avec ses identifiants avant de lier ce fournisseur.',
            ]);
        }

        $user ??= User::create([
            'name' => $oauthUser->getName() ?? $oauthUser->getNickname() ?? 'Utilisateur',
            'email' => $oauthEmail,
            'password' => Hash::make(Str::random(32)),
            'oauth_provider' => $provider,
            'oauth_id' => $oauthUser->getId(),
            'avatar_url' => $oauthUser->getAvatar(),
        ]);
        if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
        }

        SessionHelper::effacer();
        session()->forget(['oauth_login', 'oauth_new_user']);

        // OAuth est un premier facteur comme un autre : le MFA du compte s'applique.
        if ($this->mfaChallenge->required($user)) {
            $extension = session('extension_redirect');
            $ready = $this->mfaChallenge->begin($user, false, 'oauth');
            if (is_string($extension)) {
                session(['extension_redirect' => $extension]);
            }

            return $ready ? redirect()->route('mfa.verify')
                : redirect()->route('connexion')->withErrors(['email' => 'Impossible d’envoyer le code MFA. Réessayez plus tard.']);
        }

        Auth::login($user);
        $request->session()->regenerate();
        ActivityLogService::log('connexion_oauth', 'Connexion via '.ucfirst($provider), $user->id);

        return $this->versCoffre($request, $user);
    }

    /**
     * Après l'authentification : l'extension reçoit un code d'échange (elle demandera
     * elle-même le master password) ; le site ouvre la page de déverrouillage.
     */
    private function versCoffre(Request $request, User $user): RedirectResponse
    {
        if ($user->clesUser && session()->has('extension_redirect')) {
            return $this->redirectionExtension($request, $user);
        }
        if (! $user->clesUser) {
            session(['oauth_new_user' => true]);
        }
        $intended = UnlockController::safeReturn(parse_url((string) session()->pull('url.intended', ''), PHP_URL_PATH) ?: null);

        return redirect()->route('coffre.deverrouiller', array_filter(['retour' => $intended]))->with('toast', [
            'type' => 'success',
            'titre' => 'Connexion réussie',
            'message' => $user->clesUser ? "Bienvenue, {$user->name} ! Déverrouillez votre coffre." : "Bienvenue, {$user->name} ! Choisissez votre master password.",
        ]);
    }

    /** Alerte par courriel, uniquement si ce navigateur n'a encore jamais servi avec ce compte. */
    private function notifierConnexion(Request $request, User $user): void
    {
        $connuOuAlerte = $this->devices->isKnown($request, $user) || $this->mailDelivery->send($user->email, new NouvelleConnexionMail(
            $user, $request->ip(), $request->userAgent() ?? 'Appareil inconnu', now()->format('d/m/Y à H:i')
        ));

        // Alerte non partie : l'appareil reste inconnu, la prochaine connexion réessaiera.
        if ($connuOuAlerte) {
            $this->devices->remember($user);
        }
    }

    private function redirectionExtension(Request $request, User $user): RedirectResponse
    {
        $redirect = session()->pull('extension_redirect');
        $code = $this->extensionHandoff->genererCode($user);

        Auth::logout();
        SessionHelper::effacer();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect($redirect.'?'.http_build_query(['code' => $code]));
    }

    private function memoriserRedirectionExtension(Request $request): void
    {
        if (! $request->filled('extension_redirect')) {
            return;
        }

        $redirect = (string) $request->input('extension_redirect');
        $autorisees = array_values(array_filter(array_map(
            static fn (string $url): string => rtrim(trim($url), '/'),
            explode(',', (string) config('services.extension.redirect_urls', ''))
        )));

        if (! in_array(rtrim($redirect, '/'), $autorisees, true)) {
            abort(400, 'Destination d’extension non autorisée.');
        }

        session(['extension_redirect' => rtrim($redirect, '/')]);
    }
}
