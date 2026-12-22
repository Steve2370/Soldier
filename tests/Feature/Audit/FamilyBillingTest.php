<?php

namespace Tests\Feature\Audit;

use App\Listeners\StripeEventListener;
use App\Mail\MembreFamilleAjouteMail;
use App\Models\FamilyGroup;
use App\Models\FamilyMember;
use App\Policies\ElementCoffrePolicy;
use App\Services\Crypto\RsaCryptoService;
use Laravel\Cashier\Events\WebhookReceived;
use PHPUnit\Framework\Attributes\DataProvider;
use Illuminate\Support\Facades\Mail;
use Tests\Support\BrowserClient;
use Tests\Support\LegacySchemaAuditTestCase;

class FamilyBillingTest extends LegacySchemaAuditTestCase
{
    private function family(): array
    {
        $owner = $this->user(['stripe_id' => 'cus_audit']);
        $owner->subscriptions()->create([
            'type' => 'famille', 'stripe_id' => 'sub_audit', 'stripe_status' => 'active', 'stripe_price' => 'price_audit',
        ]);
        $member = $this->user();
        [$vault, $key, $kek] = $this->vault($owner);
        $group = FamilyGroup::create(['owner_id' => $owner->id, 'nom' => 'Audit Family', 'coffre_id' => $vault->id]);
        FamilyMember::create(['family_group_id' => $group->id, 'user_id' => $owner->id, 'role' => 'owner']);
        $membership = FamilyMember::create(['family_group_id' => $group->id, 'user_id' => $member->id, 'role' => 'member']);
        $element = $this->element($vault, $key);
        [, $privateKey] = $this->share($owner, $member, $vault, $key, ['permission' => 'ecriture', 'expire_le' => null]);

        return compact('owner', 'member', 'vault', 'key', 'kek', 'group', 'membership', 'element', 'privateKey');
    }

    public function test_family_page_renders_for_subscriber_and_member(): void
    {
        $f = $this->family();
        // La page ne contient que la structure ; les noms sont déchiffrés par le navigateur.
        foreach (['owner', 'member'] as $who) {
            $this->unlock($f[$who]);
            $this->get('/famille')->assertOk()->assertDontSee('Service audit')->assertDontSee('vault-secret-value');
            $snapshot = $this->getJson('/coffre/donnees')->assertOk()->json();
            self::assertContains($f['element']->id, array_column($snapshot['elements'], 'id'));
            self::assertTrue(collect($snapshot['coffres'])->firstWhere('id', $f['vault']->id)['famille']);
        }
    }

    public function test_family_vault_key_is_created_and_shared_only_by_the_browser(): void
    {
        [$owner, $browser] = $this->registeredUser(['family_granted_at' => now()]);
        [$member] = $this->registeredUser();
        $this->unlock($owner);
        $familyKey = random_bytes(32);
        $this->postJson('/famille/creer', ['data_key_encrypted' => BrowserClient::envelopeV1($familyKey, $browser['kek'])])->assertCreated();
        $this->postJson('/famille/creer', ['data_key_encrypted' => BrowserClient::envelopeV1($familyKey, $browser['kek'])])->assertStatus(409);
        $group = FamilyGroup::where('owner_id', $owner->id)->sole();

        $info = $this->postJson('/famille/destinataire', ['email' => $member->email])->assertOk()->json();
        self::assertSame($member->clesUser->public_key, $info['destinataire']['public_key']);
        self::assertSame($group->coffre_id, $info['coffre']['id']);
        $this->postJson('/famille/destinataire', ['email' => $owner->email])->assertJsonValidationErrors('email');
        $this->postJson('/famille/inviter', ['email' => $member->email, 'data_key_encrypted' => 'clé-en-clair'])->assertJsonValidationErrors('data_key_encrypted');

        $wrapped = BrowserClient::wrapFor($familyKey, $info['destinataire']['public_key']);
        $this->postJson('/famille/inviter', ['email' => $member->email, 'data_key_encrypted' => $wrapped])->assertCreated();
        $share = $member->sharesRecus()->sole();
        self::assertSame($familyKey, app(RsaCryptoService::class)->decrypterAvecClePrivee($share->data_key_destinataire_encrypted, BrowserClient::keyPair()['cle_privee']));
        self::assertSame($group->id, $share->family_group_id);

        // Rien n'apparaît chez la personne invitée avant son accord.
        $membership = FamilyMember::where('user_id', $member->id)->sole();
        self::assertTrue($membership->estInvite());
        $this->get('/famille')->assertOk()->assertSee('En attente');
        $this->unlock($member);
        self::assertNotContains($group->coffre_id, array_column($this->getJson('/coffre/donnees')->json('coffres'), 'id'));
        $this->get('/famille')->assertOk()->assertSee('vous invite dans son groupe');
        $this->post('/famille/invitations/'.$membership->id.'/accepter')->assertRedirect(route('famille.index'));
        self::assertContains($group->coffre_id, array_column($this->getJson('/coffre/donnees')->json('coffres'), 'id'));
        Mail::assertSent(MembreFamilleAjouteMail::class, fn ($mail) => $mail->hasTo($owner->email));
    }

    public function test_removing_a_member_flags_the_family_key_for_rotation(): void
    {
        $f = $this->family();
        $this->unlock($f['owner']);
        $this->delete('/famille/membres/'.$f['membership']->id)->assertRedirect();
        self::assertTrue((bool) $f['vault']->fresh()->rotation_requise);
        $this->get('/famille')->assertSee('a pu garder la clé du coffre Famille');
    }

    public function test_removing_member_revokes_family_vault_access(): void
    {
        $f = $this->family();
        $this->unlock($f['owner'], $f['kek']);
        $this->delete('/famille/membres/'.$f['membership']->id)->assertRedirect();
        $this->assertDatabaseMissing('family_members', ['id' => $f['membership']->id]);
        self::assertFalse((new ElementCoffrePolicy)->view($f['member'], $f['element']));
    }

    public function test_leaving_family_revokes_vault_access(): void
    {
        $f = $this->family();
        $this->unlock($f['member'], random_bytes(32), $f['privateKey']);
        $this->delete('/famille/quitter')->assertRedirect();
        $this->assertDatabaseMissing('family_members', ['id' => $f['membership']->id]);
        self::assertFalse((new ElementCoffrePolicy)->update($f['member'], $f['element']));
    }

    public static function subscriptionFailures(): array
    {
        return [['customer.subscription.deleted', 'canceled'], ['customer.subscription.updated', 'unpaid']];
    }

    #[DataProvider('subscriptionFailures')]
    public function test_subscription_loss_revokes_family_shares(string $type, string $status): void
    {
        $f = $this->family();
        app(StripeEventListener::class)->handle(new WebhookReceived([
            'type' => $type, 'data' => ['object' => ['id' => 'sub_audit', 'customer' => 'cus_audit', 'status' => $status]],
        ]));
        $this->assertDatabaseMissing('family_members', ['id' => $f['membership']->id]);
        self::assertFalse((new ElementCoffrePolicy)->view($f['member'], $f['element']));
    }

    public function test_non_subscriber_cannot_create_a_family(): void
    {
        $this->unlock($this->user(), random_bytes(32));
        $this->post('/famille/creer', ['data_key_encrypted' => BrowserClient::envelopeV1(random_bytes(32), random_bytes(32))])->assertRedirect(route('pricing'));
        $this->assertDatabaseCount('family_groups', 0);
    }

    public function test_member_cannot_remove_another_family_member(): void
    {
        $f = $this->family();
        $this->unlock($f['member'], random_bytes(32), $f['privateKey']);
        $this->delete('/famille/membres/'.$f['membership']->id)->assertNotFound();
        $this->assertDatabaseHas('family_members', ['id' => $f['membership']->id]);
    }

    public function test_unsigned_stripe_webhook_is_rejected(): void
    {
        $this->postJson('/stripe/webhook', ['type' => 'customer.subscription.deleted'])->assertForbidden();
    }

    public function test_already_subscribed_checkout_redirects_without_creating_another_subscription(): void
    {
        $f = $this->family();
        $this->unlock($f['owner'], $f['kek']);
        $this->post('/pricing/checkout')->assertRedirect(route('pricing.portail'));
        $this->assertDatabaseCount('subscriptions', 1);
    }
}
