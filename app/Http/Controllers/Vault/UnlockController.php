<?php

namespace App\Http\Controllers\Vault;

use App\Http\Controllers\Controller;
use App\Http\Requests\Vault\ClientCryptoRules;
use App\Mail\BienvenueMail;
use App\Models\User;
use App\Services\Auth\ExtensionHandoffService;
use App\Services\Logs\ActivityLogService;
use App\Services\Notifications\Contracts\MailDeliveryInterface;
use App\Services\Vault\AccountKeys;
use App\Services\Vault\LegacyVaultConfirmation;
use App\Services\Vault\VaultSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * Déverrouillage du coffre dans le navigateur (après le mot de passe du compte et le MFA).
 *
 *  1. POST /coffre/kdf          → sel et paramètres Argon2id (rien de secret) ;
 *  2. le navigateur dérive la clé maîtresse et le jeton d'autorisation ;
 *  3. POST /coffre/deverrouiller → le serveur vérifie le jeton et renvoie le
 *     matériel chiffré ; le navigateur l'ouvre et garde des clés non exportables.
 *
 * Un compte antérieur à la bascule n'a pas encore de jeton enregistré : le premier jeton
 * reçu fait foi. Il n'est donc accepté qu'après un code envoyé par courriel
 * (LegacyVaultConfirmation), sinon le mot de passe du compte suffirait à s'approprier le coffre.
 *
 * Un compte sans clés (nouvel utilisateur OAuth) crée son master password ici :
 * le navigateur génère toutes les clés et n'envoie que des données chiffrées.
 */
final class UnlockController extends Controller
{
    public function __construct(
        private readonly VaultSession $vault,
        private readonly AccountKeys $accounts,
        private readonly ExtensionHandoffService $handoff,
        private readonly MailDeliveryInterface $mail,
        private readonly LegacyVaultConfirmation $legacy,
    ) {}

    public function show(Request $request): View
    {
        /** @var User $user */
        $user = $request->user();

        return view('auth.deverrouiller', [
            'nouveau' => ! $user->clesUser()->exists(),
            'retour' => self::safeReturn($request->query('retour')),
        ]);
    }

    public function kdf(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $keys = $user->clesUser()->first();
        if (! $keys) {
            return response()->json(['nouveau' => true]);
        }

        $legacy = $this->legacy->concerns($keys);
        if ($legacy && ! $this->legacy->isConfirmed($user)) {
            return response()->json(['nouveau' => false, 'confirmation_requise' => true])
                ->withHeaders(['Cache-Control' => 'no-store']);
        }

        return response()->json(array_filter([
            'nouveau' => false,
            'kdf_salt' => $keys->kdf_salt,
            'kdf_params' => $keys->kdf_params,
            // Compte créé avant la bascule : aucun jeton à comparer. Le matériel reste
            // chiffré par la clé maîtresse et n'est remis qu'après le code reçu par courriel ;
            // le navigateur vérifie le master password localement avant d'enregistrer son premier jeton.
            'cles' => $legacy ? $this->accounts->material($keys) : null,
        ], fn ($v) => $v !== null))->withHeaders(['Cache-Control' => 'no-store']);
    }

    /** Compte antérieur à la bascule : envoie le code qui autorise l'enregistrement du premier jeton. */
    public function sendLegacyCode(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $this->legacy->concerns($user->clesUser()->first())) {
            return response()->json(['error' => 'confirmation_inutile'], 409);
        }
        if (! $this->legacy->send($user)) {
            return response()->json(['error' => 'courriel_indisponible', 'message' => 'Le code n’a pas pu être envoyé. Réessayez plus tard.'], 503);
        }

        return response()->json(['envoye' => true]);
    }

    public function confirmLegacyCode(Request $request): JsonResponse
    {
        $request->validate(['code' => ['required', 'string', 'digits:6']]);
        /** @var User $user */
        $user = $request->user();
        if (! $this->legacy->confirm($user, (string) $request->input('code'))) {
            ActivityLogService::log('zk_confirmation_echec', 'Code de confirmation du coffre refusé', $user->id);

            return response()->json(['error' => 'code_incorrect', 'message' => 'Code incorrect ou expiré.'], 422);
        }

        return response()->json(['confirme' => true]);
    }

    public function unlock(Request $request): JsonResponse
    {
        $request->validate(ClientCryptoRules::authToken());
        /** @var User $user */
        $user = $request->user();
        $keys = $user->clesUser()->first();
        if (! $keys) {
            return response()->json(['error' => 'coffre_absent'], 409);
        }
        $token = (string) $request->input('auth_token');

        if ($this->legacy->concerns($keys)) {
            if (! $this->legacy->isConfirmed($user)) {
                return response()->json([
                    'error' => 'confirmation_requise',
                    'message' => 'Confirmez d’abord avec le code envoyé par courriel.',
                ], 409);
            }
            if ($this->accounts->claimAuthHash($keys, $token)) {
                ActivityLogService::log('zk_jeton_enregistre', 'Premier déverrouillage zero-knowledge', $user->id);
            }
            $this->legacy->forget();
            $keys->refresh();
        }

        if (! $this->vault->prove($user->fresh(), $token)) {
            ActivityLogService::log('coffre_deverrouillage_echec', 'Master password incorrect (preuve refusée)', $user->id);

            return response()->json(['error' => 'master_password_incorrect', 'message' => 'Master password incorrect.'], 422);
        }

        $request->session()->regenerate();
        ActivityLogService::log('coffre_deverrouille', 'Coffre déverrouillé dans le navigateur', $user->id);

        return response()->json([
            'user_id' => $user->id,
            'cles' => $this->accounts->material($keys->refresh()),
            'redirect' => $this->afterUnlock($request, $user),
        ])->withHeaders(['Cache-Control' => 'no-store']);
    }

    /** Nouveau compte OAuth : master password choisi ici, clés générées par le navigateur. */
    public function initialize(Request $request): JsonResponse
    {
        $request->validate([
            ...ClientCryptoRules::accountKeys('cles'),
            ...ClientCryptoRules::envelopeV1('coffre.data_key_encrypted', 44),
            ...ClientCryptoRules::authToken(),
        ]);
        /** @var User $user */
        $user = $request->user();
        if ($user->clesUser()->exists()) {
            return response()->json(['error' => 'coffre_existant'], 409);
        }

        $this->accounts->initialize($user, $request->input('cles'), $request->input('coffre.data_key_encrypted'), (string) $request->input('auth_token'));
        $this->vault->grant($user);
        $request->session()->regenerate();
        $request->session()->forget('oauth_new_user');
        $this->mail->send($user->email, new BienvenueMail($user));
        ActivityLogService::log('inscription', 'Coffre créé (clés générées dans le navigateur)', $user->id);

        return response()->json([
            'user_id' => $user->id,
            'redirect' => $this->afterUnlock($request, $user),
        ], 201);
    }

    public function lock(Request $request): JsonResponse|RedirectResponse
    {
        $this->vault->forget();

        return $request->expectsJson()
            ? response()->json(['verrouille' => true])
            : redirect()->route('coffre.deverrouiller');
    }

    /** Ouverture depuis l'extension : remet un code d'échange à usage unique puis ferme la session web. */
    private function afterUnlock(Request $request, User $user): string
    {
        $extension = $request->session()->pull('extension_redirect');
        if (is_string($extension) && $extension !== '') {
            $code = $this->handoff->genererCode($user);
            $this->vault->forget();
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $extension.'?'.http_build_query(['code' => $code]);
        }

        return self::safeReturn($request->input('retour')) ?? route('dashboard');
    }

    /** Uniquement un chemin local (jamais « //hôte » ni une URL absolue). */
    public static function safeReturn(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('#^/(?![/\\\\])[^\s]*$#', $value) || strlen($value) > 500) {
            return null;
        }

        return str_starts_with($value, '/deverrouiller') || str_starts_with($value, '/coffre/') ? null : $value;
    }
}
