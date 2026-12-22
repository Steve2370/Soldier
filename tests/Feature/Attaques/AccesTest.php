<?php

namespace Tests\Feature\Attaques;

use App\Models\FamilyGroup;
use App\Models\FamilyMember;
use App\Models\InvitationPartage;
use App\Models\PartageElement;
use App\Models\User;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\BrowserClient;
use Tests\Support\LegacySchemaAuditTestCase;

/** Une personne connectée qui vise les données ou les droits d'une autre. */
#[Group('attaque')]
class AccesTest extends LegacySchemaAuditTestCase
{
    public function test_lire_modifier_ou_supprimer_l_element_d_autrui(): void
    {
        $victim = $this->user();
        [$vault, $key] = $this->vault($victim);
        $element = $this->element($vault, $key);
        $this->unlock($this->user());
        foreach ([['getJson', "/services/{$element->id}"], ['getJson', "/services/{$element->id}/modifier"], ['deleteJson', "/services/{$element->id}"], ['patchJson', "/services/{$element->id}/favori"]] as [$method, $uri]) {
            self::assertContains($this->$method($uri)->status(), [403, 404], $uri);
        }
        $this->putJson('/coffre/elements/'.$element->id, ['payload_encrypted' => '2.AAAAAAAAAAAAAAAA.BBBBBBBBBBBBBBBBBBBBBB=='])->assertForbidden();
        self::assertStringNotContainsString('"id":'.$element->id, (string) json_encode($this->getJson('/coffre/donnees')->json('elements')));
        self::assertNotNull($element->fresh());
        self::assertFalse($element->fresh()->trashed());
    }

    public function test_deposer_un_element_dans_le_coffre_d_autrui(): void
    {
        [$vault] = $this->vault($this->user());
        [$attacker] = $this->registeredUser();
        $this->unlock($attacker);
        self::assertContains($this->postJson('/coffre/elements', ['coffre_id' => $vault->id, 'type' => 'login',
            'payload_encrypted' => '2.AAAAAAAAAAAAAAAA.BBBBBBBBBBBBBBBBBBBBBB==', 'item_key_encrypted' => '2.AAAAAAAAAAAAAAAA.BBBBBBBBBBBBBBBBBBBBBB=='])->status(), [403, 404, 422]);
        self::assertSame(0, $vault->elements()->count());
    }

    public function test_partager_ou_revoquer_a_la_place_d_autrui(): void
    {
        $owner = $this->user();
        $recipient = $this->user();
        [$vault, $key] = $this->vault($owner);
        [$share] = $this->share($owner, $recipient, $vault, $key);
        $this->unlock($this->user());
        $this->deleteJson('/partage/'.$share->id)->assertForbidden();
        self::assertContains($this->postJson('/partage/destinataires', ['partage_groupe' => false, 'email' => $recipient->email, 'coffre_id' => $vault->id])->status(), [403, 404, 422]);
        $this->assertDatabaseHas('shares_coffre', ['id' => $share->id]);
    }

    public function test_toutes_les_routes_d_administration_par_un_compte_ordinaire(): void
    {
        $target = $this->user();
        $this->actingAs($this->user())->withSession(['auth.mfa_verifie' => true]);
        $count = 0;
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'admin')) {
                continue;
            }
            $method = $route->methods()[0];
            $this->json($method, str_replace('{user}', (string) $target->id, $route->uri()))->assertForbidden();
            $count++;
        }
        self::assertGreaterThan(5, $count);
        $this->assertDatabaseHas('users', ['id' => $target->id, 'deleted_at' => null]);
    }

    public function test_mot_de_passe_admin_vole_sans_second_facteur(): void
    {
        $admin = $this->user(['is_admin' => true]);
        $this->actingAs($admin)->withSession(['zk.preuve' => ['user' => $admin->id, 'at' => time()]]);
        self::assertNotSame(200, $this->get('/admin')->status());
        self::assertNotSame(200, $this->get('/admin/logs/export')->status());
        $this->postJson('/admin/mail', [])->assertForbidden();
    }

    public function test_poste_admin_laisse_ouvert(): void
    {
        $admin = $this->user(['is_admin' => true]);
        $this->actingAs($admin)->withSession(['auth.mfa_verifie' => true, 'zk.preuve' => ['user' => $admin->id, 'at' => now()->subHours(2)->timestamp]]);
        self::assertNotSame(200, $this->get('/admin')->status());
    }

    /** @return array{0: User, 1: array, 2: FamilyGroup} */
    private function famille(): array
    {
        [$owner, $browser] = $this->registeredUser(['family_granted_at' => now(), 'name' => 'Pirate']);
        $this->unlock($owner);
        $this->postJson('/famille/creer', ['data_key_encrypted' => BrowserClient::envelopeV1(random_bytes(32), $browser['kek'])])->assertCreated();

        return [$owner, $browser, FamilyGroup::where('owner_id', $owner->id)->sole()];
    }

    public function test_ajouter_quelqu_un_a_son_groupe_sans_son_accord(): void
    {
        [, , $group] = $this->famille();
        [$victim] = $this->registeredUser();
        $this->postJson('/famille/inviter', ['email' => $victim->email, 'data_key_encrypted' => BrowserClient::wrapFor(random_bytes(32), $victim->clesUser->public_key)]);
        $this->unlock($victim);
        $snapshot = $this->getJson('/coffre/donnees')->assertOk()->json();
        self::assertNotContains($group->coffre_id, array_column($snapshot['coffres'], 'id'), 'Un coffre étranger apparaît chez la victime.');
    }

    public function test_accepter_l_invitation_d_une_autre_personne(): void
    {
        $this->famille();
        [$victim] = $this->registeredUser();
        $this->postJson('/famille/inviter', ['email' => $victim->email, 'data_key_encrypted' => BrowserClient::wrapFor(random_bytes(32), $victim->clesUser->public_key)])->assertCreated();
        $member = FamilyMember::where('user_id', $victim->id)->sole();
        $this->unlock($this->user(['family_granted_at' => now()]));
        self::assertContains($this->postJson("/famille/invitations/{$member->id}/accepter")->status(), [403, 404]);
        self::assertContains($this->deleteJson("/famille/invitations/{$member->id}")->status(), [403, 404]);
        $this->assertDatabaseHas('family_members', ['id' => $member->id]);
    }

    public function test_invite_sans_forfait_cree_son_propre_groupe(): void
    {
        [, , $group] = $this->famille();
        [$member, $browser] = $this->registeredUser();
        FamilyMember::create(['family_group_id' => $group->id, 'user_id' => $member->id, 'role' => 'member']);
        $this->unlock($member);
        $this->postJson('/famille/creer', ['data_key_encrypted' => BrowserClient::envelopeV1(random_bytes(32), $browser['kek'])])->assertForbidden();
        $this->assertDatabaseMissing('family_groups', ['owner_id' => $member->id]);
    }

    public function test_acces_revoque_puis_repris_avec_une_seconde_invitation(): void
    {
        [$owner] = $this->registeredUser();
        [$thief] = $this->registeredUser();
        [$vault, $key] = $this->vault($owner);
        $element = $this->element($vault, $key);
        $element->forceFill(['version_schema' => 2])->save();
        $share = PartageElement::create(['element_id' => $element->id, 'proprietaire_id' => $owner->id, 'destinataire_id' => $thief->id, 'item_key_encrypted' => 'cle', 'permission' => 'lecture']);
        $token = 'seconde-invitation-gardee-en-reserve';
        InvitationPartage::create(['coffre_id' => $vault->id, 'expediteur_id' => $owner->id, 'email_destinataire' => $thief->email,
            'token_hash' => hash('sha256', $token), 'permission' => 'lecture', 'statut' => 'en_attente', 'expire_le' => now()->addDay(),
            'element_ids' => [$element->id], 'item_keys' => [$element->id => 'cle']]);
        $this->unlock($owner);
        $this->deleteJson('/partage/elements/'.$share->id)->assertOk();
        $this->unlock($thief);
        $this->get('/invitation/'.$token);
        self::assertSame(0, PartageElement::where('destinataire_id', $thief->id)->count(), 'L’accès révoqué est revenu.');
    }

    public function test_fermer_les_sessions_d_autrui(): void
    {
        $victim = $this->user();
        \DB::table('sessions')->insert(['id' => 'session-victime', 'user_id' => $victim->id, 'payload' => '', 'last_activity' => time()]);
        $this->unlock($this->user());
        $this->delete('/settings/sessions/session-victime');
        $this->delete('/settings/sessions');
        $this->assertDatabaseHas('sessions', ['id' => 'session-victime']);
    }

    public function test_toutes_les_pages_privees_sans_connexion(): void
    {
        $public = ['/', 'up', 'connexion', 'connexion/password', 'mot-de-passe/oublie', 'inscription', 'pricing', 'privacy', 'welcome', 'verification-mfa', 'verification-mfa/renvoyer',
            'passkeys/options-connexion', 'passkeys/connecter', 'stripe/webhook', 'resend/webhook', 'sanctum/csrf-cookie', 'storage/{path}', 'api/v2/auth/login', 'oauth/master-password'];
        $leaks = [];
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            if (in_array($uri, $public, true) || preg_match('#^(auth/(google|github)/|invitation/|stripe/|_|api/auth/|api/v2/auth/)#', $uri)) {
                continue;
            }
            $status = $this->json($route->methods()[0], preg_replace('/\{[^}]+\}/', '1', $uri))->baseResponse->getStatusCode();
            if (! in_array($status, [401, 403, 404, 302, 410], true)) {
                $leaks[] = "$status $uri";
            }
        }
        self::assertSame([], $leaks);
    }
}
