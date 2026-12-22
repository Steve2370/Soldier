<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Services\Vault\AccountKeys;
use Illuminate\Support\Facades\DB;

/**
 * Crée l'identité, ses clés et son premier coffre comme une seule unité de travail.
 *
 * Les clés ont été générées dans le navigateur à partir du master password ; le
 * serveur n'en reçoit que les versions chiffrées (voir docs/ZERO_KNOWLEDGE.md).
 */
final readonly class UserRegistrationService
{
    public function __construct(private AccountKeys $accounts, private UnverifiedAccountRelease $squatted) {}

    /** @param array $donnees validées par InscriptionRequest */
    public function inscrire(array $donnees): User
    {
        return DB::transaction(function () use ($donnees): User {
            $this->squatted->release($donnees['email']);
            $user = User::create([
                'name' => $donnees['name'],
                'email' => $donnees['email'],
                'password' => $donnees['password'],
            ]);
            $this->accounts->initialize($user, $donnees['cles'], $donnees['coffre']['data_key_encrypted'], $donnees['auth_token']);

            return $user;
        });
    }
}
