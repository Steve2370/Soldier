<?php

namespace App\Http\Middleware;

use App\Models\FamilyMember;
use Closure;
use Illuminate\Http\Request;

/**
 * Pages Famille. Paramètre « titulaire » : actions réservées à qui possède lui-même le
 * forfait (créer un groupe, inviter). Sans paramètre, être membre ou invité d'un groupe
 * dont le propriétaire a le forfait suffit.
 */
class HasFamilySubscription
{
    public function handle(Request $request, Closure $next, ?string $portee = null)
    {
        $user = $request->user();
        $allowed = $user?->hasFamilyPlan()
            || ($portee !== 'titulaire' && $user && FamilyMember::with('group.owner')->where('user_id', $user->id)->get()
                ->contains(fn (FamilyMember $member) => (bool) $member->group?->owner?->hasFamilyPlan()));

        if (! $allowed) {
            $message = 'Cette fonctionnalité est réservée au plan Famille.';

            return $request->expectsJson()
                ? response()->json(['message' => $message], 403)
                : redirect()->route('pricing')->with('toast', ['type' => 'warning', 'titre' => 'Abonnement requis', 'message' => $message]);
        }

        return $next($request);
    }
}
