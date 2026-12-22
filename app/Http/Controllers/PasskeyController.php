<?php

namespace App\Http\Controllers;

use App\Helpers\SessionHelper;
use App\Mail\AlerteSecuriteMail;
use App\Models\Passkey;
use App\Services\Auth\LoginAlertService;
use App\Services\Auth\MfaChallengeService;
use App\Services\Auth\PasskeyService;
use App\Services\Logs\ActivityLogService;
use App\Services\Notifications\Contracts\MailDeliveryInterface;
use App\Services\Vault\MasterPasswordProof;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Random\RandomException;
use Throwable;
use Webauthn\Exception\WebauthnException;

/**
 * Ne fait plus aucune vérification cryptographique elle-même : toute la logique
 * d'enregistrement/vérification WebAuthn (parsing CBOR, vérification de signature,
 * anti-rejeu du compteur) est déléguée à PasskeyService (SRP + DIP).
 */
class PasskeyController extends Controller
{
    public function __construct(
        private readonly PasskeyService $passkeyService,
        private readonly MfaChallengeService $mfaChallenge,
        private readonly LoginAlertService $loginAlert,
        private readonly MasterPasswordProof $proof,
        private readonly MailDeliveryInterface $mail,
    ) {}

    /**
     * @throws RandomException
     */
    public function optionsInscription(Request $request): Response|JsonResponse
    {
        // Une passkey ouvre le compte : l'ajouter exige le master password, pas seulement une session ouverte.
        if (! $this->proof->check($request)) {
            return response()->json(['error' => 'master_password_incorrect', 'message' => 'Master password incorrect.'], 422);
        }
        $options = $this->passkeyService->optionsInscription(auth()->user());

        session(['passkey_challenge' => $options['challenge']]);
        session(['passkey_challenge_expires' => now()->addMinute()->timestamp, 'passkey_challenge_user' => auth()->id()]);

        return response($options['json'], 200)->header('Content-Type', 'application/json');
    }

    public function inscrire(Request $request): JsonResponse
    {
        $request->validate([
            'credential' => ['required', 'array'],
            'nom' => ['nullable', 'string', 'max:100'],
        ]);

        $user = auth()->user();
        $challenge = session()->pull('passkey_challenge');
        $expires = session()->pull('passkey_challenge_expires', 0);
        $challengeUser = session()->pull('passkey_challenge_user');

        if (! $challenge || $expires <= now()->timestamp || $challengeUser !== $user->id) {
            return response()->json(['error' => 'Challenge expiré.'], 422);
        }

        try {
            $source = $this->passkeyService->verifierInscription(
                json_encode($request->input('credential')),
                $challenge,
                $user,
            );

            $nom = $request->input('nom') ?: $this->detecterNomAppareil($request);

            Passkey::create([
                'user_id' => $user->id,
                'nom' => $nom,
                'credential_id' => $this->passkeyService->credentialIdString($source),
                'cle_publique' => $this->passkeyService->serialiserSource($source),
                'compteur' => $source->counter,
                'type_authenticator' => $source->attestationType,
                'algorithme_cose' => null,
                'derniere_utilisation' => now(),
            ]);

            session()->forget('passkey_challenge');
            ActivityLogService::log('passkey_ajoutee', 'Passkey ajoutée', $user->id);
            $this->mail->send($user->email, new AlerteSecuriteMail($user, 'Nouvelle passkey ajoutée',
                "La passkey « {$nom} » peut maintenant ouvrir votre compte.", $request->ip()));

            return response()->json(['success' => true, 'nom' => $nom]);
        } catch (WebauthnException $e) {
            Log::warning('Échec de vérification WebAuthn à l\'enregistrement d\'une passkey', [
                'user_id' => $user->id,
                'exception' => $e->getMessage(),
            ]);

            return response()->json(['error' => 'La vérification de la passkey a échoué.'], 422);
        } catch (Throwable $e) {
            Log::error('Erreur inattendue lors de l\'enregistrement d\'une passkey', [
                'user_id' => $user->id,
                'exception' => $e->getMessage(),
            ]);

            return response()->json(['error' => 'Une erreur est survenue.'], 422);
        }
    }

    /**
     * @throws RandomException
     */
    public function optionsConnexion(Request $request): Response
    {
        $options = $this->passkeyService->optionsConnexion();

        session()->put('passkey_challenge_auth', $options['challenge']);
        session()->put('passkey_challenge_auth_expires', now()->addMinute()->timestamp);
        session()->save();

        return response($options['json'], 200)->header('Content-Type', 'application/json');
    }

    public function connecter(Request $request): JsonResponse
    {
        session()->start();
        $challenge = session()->pull('passkey_challenge_auth');
        $expires = session()->pull('passkey_challenge_auth_expires', 0);

        $request->validate([
            'credential' => ['required', 'array'],
        ]);

        if (! $challenge || $expires <= now()->timestamp) {
            return response()->json(['error' => 'Challenge expiré.'], 422);
        }

        $credentialId = $request->input('credential.id');
        $passkey = Passkey::where('credential_id', $credentialId)->first();

        if (! $passkey) {
            return response()->json(['error' => 'Passkey non reconnu.'], 422);
        }

        try {
            $sourceStockee = $this->passkeyService->desserialiserSource($passkey->cle_publique);

            $sourceMiseAJour = $this->passkeyService->verifierConnexion(
                json_encode($request->input('credential')),
                $challenge,
                $sourceStockee,
            );

            $passkey->update([
                'cle_publique' => $this->passkeyService->serialiserSource($sourceMiseAJour),
                'compteur' => $sourceMiseAJour->counter,
                'derniere_utilisation' => now(),
            ]);

            session()->forget('passkey_challenge_auth');

            $user = $passkey->user;

            if (! $user) {
                return response()->json(['error' => 'Compte indisponible.'], 422);
            }
            SessionHelper::effacer();
            session()->forget(['oauth_new_user', 'oauth_login']);

            // Une passkey remplace le mot de passe du compte, pas le second facteur.
            if ($this->mfaChallenge->required($user)) {
                if (! $this->mfaChallenge->begin($user, false, 'passkey')) {
                    return response()->json(['error' => 'Impossible d’envoyer le code MFA. Réessayez plus tard.'], 503);
                }

                return response()->json(['success' => true, 'redirect' => route('mfa.verify')]);
            }

            Auth::login($user);
            session()->regenerate();
            // Appareil + biométrie ou code (vérification exigée) : deux facteurs en un geste.
            SessionHelper::marquerMfaVerifie();
            ActivityLogService::log('connexion_passkey', 'Connexion par passkey', $user->id);
            $this->loginAlert->connected($request, $user);

            return response()->json([
                'success' => true,
                'redirect' => route('coffre.deverrouiller'),
            ]);
        } catch (WebauthnException $e) {
            Log::warning('Échec de vérification WebAuthn à la connexion par passkey', [
                'passkey_id' => $passkey->id,
                'exception' => $e->getMessage(),
            ]);

            return response()->json(['error' => 'Authentification par passkey refusée.'], 422);
        } catch (Throwable $e) {
            Log::error('Erreur inattendue lors de l\'authentification par passkey', [
                'passkey_id' => $passkey->id,
                'exception' => $e->getMessage(),
            ]);

            return response()->json(['error' => 'Une erreur est survenue.'], 422);
        }
    }

    public function supprimer(Request $request, Passkey $passkey): RedirectResponse
    {
        if ($passkey->user_id !== auth()->id()) {
            abort(403);
        }

        $passkey->delete();
        ActivityLogService::log('passkey_supprimee', 'Passkey supprimée', $passkey->user_id);
        $this->mail->send($request->user()->email, new AlerteSecuriteMail($request->user(), 'Passkey supprimée',
            "La passkey « {$passkey->nom} » ne peut plus ouvrir votre compte.", $request->ip()));

        return redirect()->route('settings')->with('toast', [
            'type' => 'success',
            'titre' => 'Passkey supprimé',
            'message' => "« {$passkey->nom} » a été supprimé.",
        ]);
    }

    private function detecterNomAppareil(Request $request): string
    {
        $ua = $request->userAgent() ?? '';

        if (str_contains($ua, 'iPhone')) {
            return 'iPhone';
        }
        if (str_contains($ua, 'iPad')) {
            return 'iPad';
        }
        if (str_contains($ua, 'Android')) {
            return 'Android';
        }
        if (str_contains($ua, 'Windows Phone')) {
            return 'Windows Phone';
        }
        if (str_contains($ua, 'BlackBerry')) {
            return 'BlackBerry';
        }
        if (str_contains($ua, 'Windows')) {
            return 'Windows';
        }
        if (str_contains($ua, 'Macintosh')) {
            return 'Mac';
        }
        if (str_contains($ua, 'Linux')) {
            return 'Linux';
        }
        if (str_contains($ua, 'CrOS')) {
            return 'Chrome OS';
        }

        return 'Appareil inconnu';
    }
}
