<?php

namespace App\Http\Controllers;

use App\Models\ElementCoffre;
use App\Models\FamilyGroup;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * Pages du coffre. Le serveur ne rend que la structure : le navigateur récupère
 * les données chiffrées (/coffre/donnees), les déchiffre avec ses clés locales et
 * remplit la page. Seuls le type, le favori et le coffre d'un élément sont connus ici.
 */
class DashboardController extends Controller
{
    public function index(): View
    {
        return view('dashboard.index');
    }

    public function creer(Request $request): View
    {
        /** @var User $user */
        $user = $request->user();
        $familyCoffreId = FamilyGroup::where('owner_id', $user->id)->value('coffre_id');
        $coffres = $user->coffres()->get(['id', 'nom']);

        return view('dashboard.creer', compact('coffres', 'familyCoffreId'));
    }

    public function afficher(Request $request, ElementCoffre $element): View
    {
        Gate::authorize('view', $element);

        return view('dashboard.afficher', [
            'element' => $element,
            'peutModifier' => Gate::allows('update', $element),
            'peutSupprimer' => Gate::allows('delete', $element),
        ]);
    }

    public function modifier(ElementCoffre $element): View
    {
        Gate::authorize('update', $element);

        return view('dashboard.modifier', ['element' => $element]);
    }
}
