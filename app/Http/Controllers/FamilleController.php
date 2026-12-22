<?php

namespace App\Http\Controllers;

use App\Http\Requests\SendShareInvitationRequest;
use App\Http\Requests\Vault\ClientCryptoRules;
use App\Mail\MembreFamilleAjouteMail;
use App\Mail\MembreInviteFamilleMail;
use App\Models\Coffre;
use App\Models\FamilyGroup;
use App\Models\FamilyMember;
use App\Models\ShareCoffre;
use App\Models\User;
use App\Services\Famille\FamilyAccessRevocationService;
use App\Services\Famille\FamilyMembershipService;
use App\Services\Logs\ActivityLogService;
use App\Services\Notifications\Contracts\MailDeliveryInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Groupe Famille. La clé du coffre familial est créée et chiffrée pour chaque
 * membre dans le navigateur du propriétaire ; le serveur ne la voit jamais.
 */
class FamilleController extends Controller
{
    public function __construct(
        private readonly FamilyAccessRevocationService $revocation,
        private readonly FamilyMembershipService $memberships,
        private readonly MailDeliveryInterface $mailDelivery,
    ) {}

    public function index(Request $request): View
    {
        /** @var User $user */
        $user = $request->user();
        $group = FamilyGroup::where('owner_id', $user->id)->with('members.user')->first();
        $membership = FamilyMember::where('user_id', $user->id)->where('role', 'member')->acceptes()->with('group.owner')->first();
        $invitations = FamilyMember::where('user_id', $user->id)->where('role', 'member')->invites()->with('group.owner')->get();
        $enAttente = $group ? $group->members()->invites()->pluck('id')->all() : [];
        $membership?->group->load(['members' => fn ($q) => $q->acceptes(), 'members.user']);
        $familyGroup = $group ?? $membership?->group;

        $secretsPartages = collect();
        if ($group) {
            $secretsPartages = ShareCoffre::with(['coffre', 'proprietaire', 'destinataire'])
                ->where('proprietaire_id', $user->id)
                ->whereIn('destinataire_id', $group->members->pluck('user_id'))
                ->actifs()
                ->whereNotIn('coffre_id', array_filter([$group->coffre_id]))
                ->get()->unique('coffre_id');
        }

        return view('famille.index', [
            'user' => $user,
            'group' => $group,
            'membership' => $membership,
            'invitations' => $invitations,
            'enAttente' => $enAttente,
            'secretsPartages' => $secretsPartages,
            'familyVaultId' => $familyGroup?->coffre_id,
            'rotationRequise' => $group && $group->coffre_id
                ? (bool) Coffre::whereKey($group->coffre_id)->value('rotation_requise') : false,
        ]);
    }

    /** Le navigateur a généré la clé du coffre Famille et l'a chiffrée avec la KEK du propriétaire. */
    public function creerGroupe(Request $request): JsonResponse
    {
        $request->validate(ClientCryptoRules::envelopeV1('data_key_encrypted', 44));
        /** @var User $user */
        $user = $request->user();

        if (FamilyGroup::where('owner_id', $user->id)->exists()) {
            return response()->json(['message' => 'Vous avez déjà un groupe famille.'], 409);
        }

        DB::transaction(function () use ($user, $request): void {
            $coffre = Coffre::create([
                'user_id' => $user->id,
                'nom' => 'Famille',
                'couleur' => '#2d9fd4',
                'data_key_encrypted' => $request->input('data_key_encrypted'),
            ]);
            $group = FamilyGroup::create(['owner_id' => $user->id, 'nom' => 'Ma famille', 'coffre_id' => $coffre->id]);
            FamilyMember::create(['family_group_id' => $group->id, 'user_id' => $user->id, 'role' => 'owner', 'joined_at' => now()]);
        });
        ActivityLogService::log('famille_groupe_cree', 'Groupe famille créé avec coffre familial');
        session()->flash('toast', ['type' => 'success', 'titre' => 'Groupe créé !', 'message' => 'Votre coffre familial est prêt. Invitez vos membres.']);

        return response()->json(['redirect' => route('famille.index')], 201);
    }

    /** Clé publique du futur membre, pour chiffrer la clé du coffre Famille dans le navigateur. */
    public function destinataire(Request $request): JsonResponse
    {
        $request->validate(['email' => ['required', 'email', 'max:255']]);
        /** @var User $user */
        $user = $request->user();
        $group = FamilyGroup::where('owner_id', $user->id)->firstOrFail();
        $recipient = $this->memberships->candidate($group, $user, (string) $request->input('email'));
        $vault = $user->coffres()->findOrFail($group->coffre_id);

        return response()->json([
            'destinataire' => ['id' => $recipient->id, 'name' => $recipient->name, 'email' => $recipient->email, 'public_key' => $recipient->clesUser->public_key],
            'coffre' => ['id' => $vault->id, 'data_key_encrypted' => $vault->data_key_encrypted],
        ]);
    }

    public function inviter(Request $request): JsonResponse
    {
        $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'data_key_encrypted' => ['required', 'string', 'regex:'.SendShareInvitationRequest::WRAPPED_KEY],
        ]);
        /** @var User $user */
        $user = $request->user();
        $group = FamilyGroup::where('owner_id', $user->id)->with('members')->firstOrFail();
        $destinataire = $this->memberships->candidate($group, $user, (string) $request->input('email'));
        $this->memberships->invite($group, $destinataire, (string) $request->input('data_key_encrypted'));

        $this->mailDelivery->send($destinataire->email, new MembreInviteFamilleMail($user, $destinataire));
        ActivityLogService::log('famille_membre_invite', 'Invitation envoyée au compte #'.$destinataire->id);
        session()->flash('toast', ['type' => 'success', 'titre' => 'Invitation envoyée', 'message' => "{$destinataire->name} rejoindra votre groupe après avoir accepté."]);

        return response()->json(['redirect' => route('famille.index')], 201);
    }

    /** Accord de la personne invitée : sans lui, le coffre Famille n'apparaît jamais chez elle. */
    public function accepter(Request $request, FamilyMember $member): RedirectResponse
    {
        abort_unless($member->user_id === $request->user()->id && $member->estInvite(), 403);
        $this->memberships->accept($member);
        $owner = $member->group->owner;
        $this->mailDelivery->send($owner->email, new MembreFamilleAjouteMail($owner, $request->user()));
        ActivityLogService::log('famille_rejointe', 'A rejoint un groupe famille');

        return redirect()->route('famille.index')->with('toast', ['type' => 'success', 'titre' => 'Groupe rejoint', 'message' => "Vous faites partie du groupe de {$owner->name}."]);
    }

    public function refuser(Request $request, FamilyMember $member): RedirectResponse
    {
        abort_unless($member->user_id === $request->user()->id && $member->estInvite(), 403);
        $this->revocation->remove($member);
        ActivityLogService::log('famille_refusee', 'Invitation famille refusée');

        return redirect()->route('dashboard')->with('toast', ['type' => 'info', 'titre' => 'Invitation refusée', 'message' => 'Vous n’avez pas rejoint ce groupe.']);
    }

    public function retirer(FamilyMember $member): RedirectResponse
    {
        $user = auth()->user();
        $group = FamilyGroup::where('owner_id', $user->id)->firstOrFail();

        if ($member->family_group_id !== $group->id || $member->role === 'owner') {
            abort(403);
        }

        $nom = $member->user->name;
        $this->revocation->remove($member);
        ActivityLogService::log('famille_membre_retire', "Membre retiré : {$nom}");

        return back()->with('toast', ['type' => 'warning', 'titre' => 'Membre retiré', 'message' => "{$nom} a été retiré du groupe."]);
    }

    public function quitter(): RedirectResponse
    {
        $user = auth()->user();
        $membership = FamilyMember::where('user_id', $user->id)->where('role', 'member')->acceptes()->firstOrFail();
        $this->revocation->remove($membership);
        ActivityLogService::log('famille_quitte', 'A quitté le groupe famille');

        return redirect()->route('famille.index')->with('toast', ['type' => 'info', 'titre' => 'Groupe quitté', 'message' => 'Vous avez quitté le groupe famille.']);
    }
}
