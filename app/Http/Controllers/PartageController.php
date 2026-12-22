<?php

namespace App\Http\Controllers;

use App\Http\Requests\SendShareInvitationRequest;
use App\Mail\InvitationAccepteeMail;
use App\Models\FamilyGroup;
use App\Models\InvitationPartage;
use App\Models\PartageElement;
use App\Models\ShareCoffre;
use App\Models\User;
use App\Services\Logs\ActivityLogService;
use App\Services\Notifications\Contracts\MailDeliveryInterface;
use App\Services\Partage\AcceptShareInvitation;
use App\Services\Partage\RevokeShare;
use App\Services\Partage\SendShareInvitations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Partage par élément. Les noms des éléments sont chiffrés : la page reçoit les
 * identifiants, le navigateur affiche les noms après déchiffrement.
 */
class PartageController extends Controller
{
    public function __construct(
        private readonly SendShareInvitations $sendInvitations,
        private readonly MailDeliveryInterface $mailDelivery,
        private readonly AcceptShareInvitation $acceptInvitation,
        private readonly RevokeShare $revokeShare,
    ) {}

    public function index(Request $request): View
    {
        /** @var User $user */
        $user = $request->user();

        $partagesEnvoyes = ShareCoffre::with(['coffre', 'destinataire'])
            ->where('proprietaire_id', $user->id)->orderByDesc('created_at')->get();
        $partagesRecus = ShareCoffre::with(['coffre', 'proprietaire'])
            ->where('destinataire_id', $user->id)->actifs()->orderByDesc('created_at')->get();
        $elementsEnvoyes = PartageElement::with(['destinataire', 'element'])
            ->where('proprietaire_id', $user->id)->whereHas('element')->orderByDesc('created_at')->get();
        $elementsRecus = PartageElement::with(['proprietaire', 'element'])
            ->where('destinataire_id', $user->id)->actifs()->whereHas('element')->orderByDesc('created_at')->get();
        $invitationsEnAttente = InvitationPartage::with('coffre')
            ->where('expediteur_id', $user->id)->where('statut', 'en_attente')
            ->where('expire_le', '>', now())->orderByDesc('created_at')->get();

        $coffres = $user->coffres()->withCount('elements')->get(['id', 'nom']);
        $familyGroup = FamilyGroup::where('owner_id', $user->id)->with(['members' => fn ($q) => $q->acceptes(), 'members.user'])->first();
        $familyMembers = $familyGroup ? $familyGroup->members->where('role', 'member') : collect();

        return view('partage.index', compact(
            'partagesEnvoyes', 'partagesRecus', 'elementsEnvoyes', 'elementsRecus',
            'invitationsEnAttente', 'coffres', 'familyGroup', 'familyMembers',
        ));
    }

    /** Clés publiques des destinataires, pour chiffrer la clé de chaque élément dans le navigateur. */
    public function destinataires(Request $request): JsonResponse
    {
        $family = $request->boolean('partage_groupe');
        abort_if($family && ! $request->user()->hasFamilyPlan(), 403);
        if (is_string($request->input('email'))) {
            $request->merge(['email' => mb_strtolower(trim($request->input('email')))]);
        }
        $request->validate([
            'partage_groupe' => ['sometimes', 'boolean'],
            'coffre_id' => ['sometimes', 'nullable', 'integer'],
            'email' => [Rule::excludeIf($family), 'required', 'string', 'email', 'max:255'],
        ]);

        return response()->json(['destinataires' => $this->sendInvitations->recipients(
            $request->user(), $family, $request->input('email'),
            $request->filled('coffre_id') ? (int) $request->input('coffre_id') : null,
        )]);
    }

    public function envoyer(SendShareInvitationRequest $request): JsonResponse
    {
        $result = $this->sendInvitations->send($request->user(), $request->validated());
        ActivityLogService::log('partage_envoye', "{$result['created']} invitation(s) de partage créée(s)");

        $complet = $result['sent'] === $result['created'];
        session()->flash('toast', [
            'type' => $complet ? 'success' : 'warning',
            'titre' => $complet ? 'Invitations envoyées' : 'Envoi incomplet',
            'message' => "{$result['created']} invitation(s) créée(s), {$result['sent']} email(s) envoyé(s)."
                .($complet ? '' : ' Annulez puis renvoyez les invitations non reçues lorsque le service est rétabli.'),
        ]);

        return response()->json([...$result, 'redirect' => route('partage.index')], 201);
    }

    public function accepter(string $token): RedirectResponse
    {
        $user = auth()->user();
        $result = $this->acceptInvitation->accept($user, $token);
        $invitation = $result['invitation'];
        $coffre = $invitation->coffre;
        if ($result['nouveau'] && $invitation->expediteur) {
            $this->mailDelivery->send($invitation->expediteur->email, new InvitationAccepteeMail($invitation->expediteur, $user, $coffre->nom));
        }
        ActivityLogService::log('partage_accepte', "Partage accepté — {$result['elements']} élément(s)");

        return redirect()->route('dashboard')->with('toast', [
            'type' => 'success', 'titre' => 'Invitation acceptée',
            'message' => "{$result['elements']} élément(s) partagé(s) par {$invitation->expediteur->name} sont maintenant dans votre dashboard.",
        ]);
    }

    /** Ancien partage de coffre entier. */
    public function revoquer(ShareCoffre $share): RedirectResponse
    {
        abort_if($share->proprietaire_id !== auth()->id(), 403);

        $nomDestinataire = $share->destinataire->name;
        $this->revokeShare->revokeVault($share);
        ActivityLogService::log('partage_revoque', "Accès révoqué pour {$nomDestinataire}");

        return redirect()->route('partage.index')->with('toast', [
            'type' => 'warning', 'titre' => 'Accès révoqué', 'message' => "{$nomDestinataire} n'a plus accès à ce coffre.",
        ]);
    }

    public function revoquerElement(Request $request, PartageElement $partage): JsonResponse|RedirectResponse
    {
        abort_if($partage->proprietaire_id !== $request->user()->id, 403);

        $nomDestinataire = $partage->destinataire?->name ?? 'Le destinataire';
        $this->revokeShare->revokeItem($partage);
        ActivityLogService::log('partage_revoque', "Accès à un élément révoqué pour {$nomDestinataire}");

        $toast = ['type' => 'warning', 'titre' => 'Accès révoqué', 'message' => "{$nomDestinataire} n'a plus accès à cet élément."];

        return $request->expectsJson()
            ? response()->json(['revoque' => true])
            : redirect()->route('partage.index')->with('toast', $toast);
    }

    public function annulerInvitation(InvitationPartage $invitation): RedirectResponse
    {
        abort_if($invitation->expediteur_id !== auth()->id(), 403);

        $invitation->update(['statut' => 'expiree']);
        ActivityLogService::log('invitation_annulee', 'Invitation annulée (#'.$invitation->id.')');

        return redirect()->route('partage.index')->with('toast', [
            'type' => 'info', 'titre' => 'Invitation annulée', 'message' => 'L\'invitation a été annulée.',
        ]);
    }
}
