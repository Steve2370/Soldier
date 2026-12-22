<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Rules\MotDePasseCompte;
use App\Services\Auth\AccountPasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

use function Illuminate\Support\defer;

/**
 * Mot de passe du compte oublié : demande d'un lien, puis choix d'un nouveau mot de passe.
 * Ouvert aussi aux personnes connectées : changer le mot de passe dans les paramètres exige l'actuel.
 */
final class PasswordResetController extends Controller
{
    /** Le lien ouvert attend en session : le jeton ne reste ni dans l'adresse, ni dans la page. */
    private const string LIEN = 'mot_de_passe_oublie';

    public function __construct(private readonly AccountPasswordReset $resets) {}

    public function show(Request $request): View
    {
        return view('auth.mot-de-passe-oublie', [
            'email' => $request->user()?->email ?? $request->session()->get('login_email', ''),
        ]);
    }

    /** Même réponse, dans le même délai, que l'adresse ait un compte ou non. */
    public function send(Request $request): RedirectResponse
    {
        $email = $request->validate(['email' => ['required', 'string', 'email', 'max:255']])['email'];
        defer(fn () => $this->resets->sendLink($email));

        return redirect()->route('mot-de-passe.oublie')->with('lien_demande', $email);
    }

    /** Ouvrir le lien ne l'utilise pas : les antivirus de messagerie visitent les liens avant la personne. */
    public function open(Request $request, int $user, string $token): RedirectResponse
    {
        if (! $this->resets->owner($user, $token)) {
            return $this->expired();
        }
        $request->session()->put(self::LIEN, ['user' => $user, 'token' => $token]);

        return redirect()->route('mot-de-passe.nouveau');
    }

    public function edit(Request $request): View|RedirectResponse
    {
        $user = $this->pending($request);

        return $user ? view('auth.mot-de-passe-nouveau', ['email' => $user->email]) : $this->expired();
    }

    public function update(Request $request): RedirectResponse
    {
        if (! $user = $this->pending($request)) {
            return $this->expired();
        }
        $password = $request->validate([
            'nouveau_mot_de_passe' => ['required', 'string', 'confirmed', new MotDePasseCompte([$user->email, $user->name])],
        ])['nouveau_mot_de_passe'];

        $token = $request->session()->get(self::LIEN)['token'];
        if (! $this->resets->reset($user, $token, $password, $request->ip(), $request->userAgent())) {
            return $this->expired();
        }

        // Jamais de connexion directe : le mot de passe, puis le second facteur, sont redemandés.
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $request->session()->put('login_email', $user->email);

        return redirect()->route('connexion.password')->with('toast', [
            'type' => 'success',
            'titre' => 'Mot de passe modifié',
            'message' => 'Connectez-vous avec votre nouveau mot de passe.',
        ]);
    }

    private function pending(Request $request): ?User
    {
        $link = $request->session()->get(self::LIEN);

        return is_array($link) ? $this->resets->owner($link['user'], $link['token']) : null;
    }

    private function expired(): RedirectResponse
    {
        session()->forget(self::LIEN);

        return redirect()->route('mot-de-passe.oublie')
            ->withErrors(['email' => 'Ce lien n’est plus valable : il a expiré, a déjà servi ou a été remplacé par un plus récent. Demandez-en un nouveau.']);
    }
}
