<?php

namespace App\Http\Controllers;

use App\Helpers\SessionHelper;
use App\Http\Requests\Settings\ChangerMotDePasseRequest;
use App\Mail\AlerteSecuriteMail;
use App\Mail\MotDePasseChangeMail;
use App\Mail\TotpActiveMail;
use App\Mail\TotpDesactiveMail;
use App\Rules\MotDePasseCompte;
use App\Services\Account\DeleteOwnAccountService;
use App\Services\Auth\AccessRevocation;
use App\Services\Auth\AccountPasswordReset;
use App\Services\Auth\KnownDeviceService;
use App\Services\Auth\MfaService;
use App\Services\Auth\TotpSecretStore;
use App\Services\Crypto\MasterAuthToken;
use App\Services\Logs\ActivityLogService;
use App\Services\Notifications\Contracts\MailDeliveryInterface;
use App\Services\Vault\AccountKeys;
use App\Services\Vault\MasterPasswordProof;
use App\Services\Vault\VaultSession;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use PragmaRX\Google2FA\Google2FA;
use Random\RandomException;

class SettingsController extends Controller
{
    public function __construct(
        private readonly MasterAuthToken $authTokens,
        private readonly AccountKeys $accounts,
        private readonly VaultSession $vault,
        private readonly MfaService $mfaService,
        private readonly TotpSecretStore $totpSecrets,
        private readonly Google2FA $totp,
        private readonly MailDeliveryInterface $mailDelivery,
        private readonly MasterPasswordProof $proof,
        private readonly AccessRevocation $access,
        private readonly KnownDeviceService $devices,
        private readonly AccountPasswordReset $resets,
    ) {}

    public function index(): View
    {
        $user = auth()->user();
        $mfaEmail = $user->mfa()->where('type', 'email')->first();
        $mfaTotp = $user->mfa()->where('type', 'totp')->first();
        $passkeys = auth()->user()->passkeys()->latest()->get();

        return view('settings.index', [
            ...compact('user', 'mfaEmail', 'mfaTotp', 'passkeys'),
            // Affichés une seule fois : le serveur n'en garde ensuite que les hachages.
            'codesRecuperation' => session()->pull('codes_recuperation_afficher', []),
        ]);
    }

    /**
     * @throws RandomException
     */
    public function activerMfaEmail(Request $request): RedirectResponse
    {
        $user = auth()->user();

        $user->mfa()->updateOrCreate(
            ['type' => 'email'],
            ['actif' => true, 'active_le' => now()]
        );

        try {
            $this->mfaService->envoyerCodeEmail($user);
        } catch (\Throwable $exception) {
            return redirect()->route('settings')->with('toast', [
                'type' => 'warning', 'titre' => 'MFA activé',
                'message' => 'La protection est activée, mais le courriel de test n’a pas pu être envoyé.',
            ]);
        }

        return redirect()->route('settings')
            ->with('toast', [
                'type' => 'success',
                'titre' => 'MFA Email activé',
                'message' => 'Un code de vérification vous a été envoyé.',
            ]);
    }

    public function desactiverMfaEmail(Request $request): RedirectResponse
    {
        $user = auth()->user();
        if (! $this->proof->check($request)) {
            return back()->withErrors(['master_password' => 'Le master mot de passe est incorrect.'])
                ->with('tab', 'securite');
        }

        $user->mfa()->where('type', 'email')->update(['actif' => false]);
        ActivityLogService::log('mfa_email_desactive', 'MFA par courriel désactivé', $user->id);
        $this->mailDelivery->send($user->email, new TotpDesactiveMail($user));

        return redirect()->route('settings')
            ->with('toast', [
                'type' => 'warning',
                'titre' => 'MFA Email désactivé',
                'message' => 'Votre compte est moins protégé sans le MFA.',
            ]);
    }

    /**
     * @throws RandomException
     */
    public function configurerTotp(Request $request): JsonResponse
    {
        // Même preuve que pour désactiver : sinon une session ouverte suffirait à poser son propre second facteur.
        if (! $this->proof->check($request)) {
            return response()->json(['error' => 'master_password_incorrect', 'message' => 'Master password incorrect.'], 422);
        }
        $user = $request->user();
        $donnees = $this->mfaService->genererSecretTotp($user);
        session(['totp_secret_pending' => $donnees['secret']]);

        // Le QR code est généré côté client (JS) à partir de otpauth_url — le secret
        // TOTP ne doit jamais transiter par un service tiers de génération de QR code.
        return response()->json([
            'secret' => $donnees['secret'],
            'otpauth_url' => $donnees['otpauth_url'],
        ])->withHeaders(['Cache-Control' => 'no-store']);
    }

    /**
     * @throws \SodiumException
     * @throws RandomException
     */
    public function validerTotp(Request $request): RedirectResponse
    {
        $request->validate(['code' => ['required', 'string', 'size:6']]);

        $user = auth()->user();
        $secret = session('totp_secret_pending');

        if (! $secret) {
            return back()->withErrors(['code' => 'Session expirée. Recommencez.']);
        }

        try {
            $valide = $this->totp->verifyKeyNewer($secret, $request->input('code'), 0, 1);
        } catch (\Exception $e) {
            $valide = false;
        }

        if (! $valide) {
            return back()->withErrors(['code' => 'Code incorrect. Vérifiez votre application authenticator.']);
        }

        $user->mfa()->updateOrCreate(
            ['type' => 'totp'],
            [
                'actif' => true,
                'totp_secret_serveur' => $this->totpSecrets->seal($secret),
                'totp_secret_chiffre' => null,
                'last_totp_step' => $valide,
                'active_le' => now(),
            ]);
        sodium_memzero($secret);
        $this->mailDelivery->send($user->email, new TotpActiveMail($user));
        session()->forget('totp_secret_pending');
        $codes = $this->mfaService->genererCodesRecuperation($user);
        session(['codes_recuperation_afficher' => $codes]);
        SessionHelper::marquerMfaVerifie();
        ActivityLogService::log('mfa_totp_active', 'Application d’authentification activée', $user->id);

        return redirect()->route('settings')
            ->with('toast', [
                'type' => 'success',
                'titre' => 'Authenticator configuré',
                'message' => 'Sauvegardez vos codes de récupération.',
            ]);
    }

    /** Nouveau master password : nouvelles clés calculées dans le navigateur, ancienne preuve exigée. */
    public function changerMotDePasse(ChangerMotDePasseRequest $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->clesUser || ! $this->authTokens->verify($user->clesUser, (string) $request->validated('auth_token'))) {
            return response()->json(['errors' => ['ancien_master_password' => ['L\'ancien master password est incorrect.']]], 422);
        }

        $this->accounts->replace($user, $request->validated('cles'), $request->validated('coffres'), (string) $request->validated('nouveau_auth_token'));
        // Les autres sessions et l'extension ont été ouvertes avec l'ancien master password : elles se referment.
        $this->access->revokeAll($user, $request->session()->getId());
        // L'ancien identifiant est détruit : un cookie copié avant ce moment ne sert plus.
        $request->session()->regenerate(true);
        $this->vault->grant($user);
        $this->mailDelivery->send($user->email, new AlerteSecuriteMail($user, 'Master password modifié',
            'Le master password de votre compte vient d’être changé. Vos autres appareils et l’extension ont été déconnectés.', $request->ip()));
        ActivityLogService::log('master_password_change', 'Master password changé (nouvelle KEK)', $user->id);
        session()->flash('toast', [
            'type' => 'success',
            'titre' => 'Master password modifié',
            'message' => 'Vos clés ont été rechiffrées avec le nouveau master password.',
        ]);

        return response()->json(['redirect' => route('settings')]);
    }

    public function changerMotDePasseCompte(Request $request): RedirectResponse
    {
        $request->validate([
            'mot_de_passe_actuel' => ['required', 'string'],
            'nouveau_mot_de_passe' => ['required', 'string', 'confirmed', new MotDePasseCompte([$request->user()->email, $request->user()->name])],
        ]);

        $user = auth()->user();

        if (! Hash::check($request->mot_de_passe_actuel, $user->password)) {
            return back()->withErrors(['mot_de_passe_actuel' => 'Le mot de passe actuel est incorrect.'])
                ->with('tab', 'compte');
        }

        $appareilConnu = $this->devices->isKnown($request, $user);
        $user->update(['password' => Hash::make($request->nouveau_mot_de_passe)]);
        // Un lien « mot de passe oublié » encore en attente ne doit pas défaire ce changement.
        $this->resets->forgetLink($user);
        $this->access->revokeAll($user, $request->session()->getId());
        // L'ancien identifiant est détruit : un cookie copié avant ce moment ne sert plus.
        $request->session()->regenerate(true);
        ActivityLogService::log('mot_de_passe_change', 'Mot de passe du compte changé, autres appareils déconnectés', $user->id);
        // Les autres appareils sont oubliés ; celui-ci reste connu s'il l'était déjà.
        if ($appareilConnu) {
            $this->devices->remember($user);
        }
        $this->mailDelivery->send($user->email, new MotDePasseChangeMail(
            $user,
            $request->ip(),
            $request->userAgent()
        ));

        return redirect()->route('settings')
            ->with('toast', [
                'type' => 'success',
                'titre' => 'Mot de passe modifié',
                'message' => 'Vos autres appareils et l’extension ont été déconnectés.',
            ]);
    }

    public function changerAvatar(Request $request): RedirectResponse
    {
        $request->validate([
            'avatar' => ['required', 'image', 'mimes:jpeg,png,jpg,gif,webp', 'max:2048'],
        ]);

        $user = auth()->user();
        if ($user->avatar && \Storage::disk('public')->exists($user->avatar)) {
            \Storage::disk('public')->delete($user->avatar);
        }
        $chemin = $request->file('avatar')->store('avatars', 'public');
        $user->update(['avatar' => $chemin]);

        return redirect()->route('settings')->with('toast', [
            'type' => 'success',
            'titre' => 'Photo mise à jour',
            'message' => 'Votre photo de profil a été modifiée.',
        ]);
    }

    public function desactiverTotp(Request $request): RedirectResponse
    {
        $user = auth()->user();
        if (! $this->proof->check($request)) {
            return back()->withErrors(['master_password' => 'Le master mot de passe est incorrect.'])
                ->with('tab', 'securite');
        }

        $user->mfa()->where('type', 'totp')->update(['actif' => false]);
        ActivityLogService::log('mfa_totp_desactive', 'Application d’authentification désactivée', $user->id);
        $this->mailDelivery->send($user->email, new TotpDesactiveMail($user));

        return redirect()->route('settings')->with('toast', [
            'type' => 'warning',
            'titre' => 'TOTP désactivé',
            'message' => 'L\'authentification par Authenticator a été désactivée.',
        ]);
    }

    public function changerNom(Request $request): RedirectResponse
    {
        $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:50'],
        ]);

        auth()->user()->update(['name' => $request->name]);

        return redirect()->route('settings')->with('toast', [
            'type' => 'success',
            'titre' => 'Nom modifié',
            'message' => 'Votre nom a été mis à jour.',
        ]);
    }

    public function supprimerAvatar(Request $request): RedirectResponse
    {
        $user = auth()->user();

        if ($user->avatar && \Storage::disk('public')->exists($user->avatar)) {
            \Storage::disk('public')->delete($user->avatar);
        }

        $user->update(['avatar' => null]);

        return redirect()->route('settings')->with('toast', [
            'type' => 'info',
            'titre' => 'Photo supprimée',
            'message' => 'Votre photo de profil a été supprimée.',
        ]);
    }

    /** Preuve par le master password : fonctionne aussi pour les comptes Google et GitHub, qui n'ont pas de mot de passe connu. */
    public function supprimerCompte(Request $request, DeleteOwnAccountService $deletion): RedirectResponse
    {
        // « suppression » et non « master_password », qui ouvre l'encart de désactivation du MFA.
        if (! $this->proof->check($request)) {
            return back()->withErrors(['suppression' => 'Le master password est incorrect.'])->with('tab', 'compte');
        }

        try {
            $deletion->delete($request->user());
        } catch (ValidationException $exception) {
            return back()->withErrors(['suppression' => $exception->getMessage()])->with('tab', 'compte');
        }

        auth()->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('welcome');
    }

    public function sessions(): View
    {
        $user = auth()->user();
        $currentSessionId = session()->getId();

        $sessions = \DB::table('sessions')
            ->where('user_id', $user->id)
            ->orderByDesc('last_activity')
            ->get()
            ->map(function ($session) use ($currentSessionId) {
                $ua = $session->user_agent ?? '';

                return [
                    'id' => $session->id,
                    'ip' => $session->ip_address,
                    'agent' => $ua,
                    'device' => $this->detectDevice($ua),
                    'browser' => $this->detectBrowser($ua),
                    'last_active' => Carbon::createFromTimestamp($session->last_activity)->diffForHumans(),
                    'is_current' => $session->id === $currentSessionId,
                ];
            });

        return view('settings.sessions', compact('sessions'));
    }

    public function revoquerSession(string $sessionId): RedirectResponse
    {
        $user = auth()->user();

        if ($sessionId === session()->getId()) {
            return back()->with('toast', ['type' => 'error', 'titre' => 'Erreur', 'message' => 'Vous ne pouvez pas révoquer votre session actuelle.']);
        }

        $this->access->revokeSession($user, $sessionId);
        ActivityLogService::log('session_revoquee', 'Session révoquée manuellement');

        return back()->with('toast', ['type' => 'warning', 'titre' => 'Session révoquée', 'message' => 'La session a été déconnectée.']);
    }

    public function revoquerToutesSessions(): RedirectResponse
    {
        $user = auth()->user();
        $this->access->revokeAll($user, session()->getId());
        ActivityLogService::log('sessions_revoquees', 'Toutes les autres sessions révoquées');

        return back()->with('toast', ['type' => 'warning', 'titre' => 'Sessions révoquées', 'message' => 'Les autres navigateurs et l’extension ont été déconnectés.']);
    }

    private function detectDevice(string $ua): string
    {
        if (str_contains($ua, 'iPhone') || (str_contains($ua, 'Android') && str_contains($ua, 'Mobile'))) {
            return 'Mobile';
        }
        if (str_contains($ua, 'iPad') || str_contains($ua, 'Android')) {
            return 'Tablette';
        }

        return 'Ordinateur';
    }

    private function detectBrowser(string $ua): string
    {
        if (str_contains($ua, 'Edg')) {
            return 'Edge';
        }
        if (str_contains($ua, 'Chrome')) {
            return 'Chrome';
        }
        if (str_contains($ua, 'Firefox')) {
            return 'Firefox';
        }
        if (str_contains($ua, 'Safari')) {
            return 'Safari';
        }
        if (str_contains($ua, 'Opera')) {
            return 'Opera';
        }

        return 'Navigateur inconnu';
    }
}
