<?php

namespace App\Http\Controllers;

use App\Http\Requests\AdminDeleteUserRequest;
use App\Mail\AdminMailMasse;
use App\Models\User;
use App\Services\Admin\DeleteUserService;
use App\Services\Auth\AccessRevocation;
use App\Services\Logs\ActivityLogService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;

class AdminController extends Controller
{
    /** Compte volé ou appareil perdu : ferme toutes les sessions, l'extension et le rappel de connexion. */
    public function deconnecterUser(Request $request, User $user, AccessRevocation $access): RedirectResponse
    {
        $access->revokeAll($user, $user->is($request->user()) ? $request->session()->getId() : null);
        ActivityLogService::log('admin_sessions_fermees', 'Sessions fermées par un administrateur', $request->user()->id, ['target_user_id' => $user->id]);

        return redirect()->route('admin.users.show', $user)->with('toast', [
            'type' => 'success', 'titre' => 'Sessions fermées',
            'message' => "{$user->name} devra se reconnecter sur tous ses appareils.",
        ]);
    }

    public function supprimerUser(AdminDeleteUserRequest $request, User $user, DeleteUserService $deletion): RedirectResponse
    {
        $nom = $user->name;
        $deletion->delete($request->user(), $user);

        return redirect()->route('admin.users')->with('toast', [
            'type' => 'warning',
            'titre' => 'Utilisateur supprimé',
            'message' => "{$nom} a été supprimé définitivement.",
        ]);
    }

    public function envoyerMail(Request $request): RedirectResponse
    {
        $request->validate([
            'sujet' => ['required', 'string', 'max:255'],
            'contenu' => ['required', 'string'],
            'destinataire' => ['required', 'in:tous,abonnes,user'],
            'user_id' => ['nullable', 'exists:users,id'],
        ]);

        $users = match ($request->destinataire) {
            'tous' => User::whereNull('deleted_at')->get(),
            'abonnes' => User::whereHas('subscriptions', fn ($q) => $q->where('stripe_status', 'active'))->get(),
            'user' => User::where('id', $request->user_id)->get(),
        };

        foreach ($users as $user) {
            Mail::to($user->email)->send(new AdminMailMasse(
                $request->sujet,
                $request->contenu,
                $user->name,
            ));
        }

        ActivityLogService::log('admin_mail_masse', "Mail envoyé à {$users->count()} utilisateur(s) — sujet: {$request->sujet}");

        return back()->with('toast', [
            'type' => 'success',
            'titre' => 'Emails envoyés',
            'message' => "{$users->count()} email(s) envoyé(s) avec succès.",
        ]);
    }
}
