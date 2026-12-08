<?php

namespace Tests\Feature\Audit;

use App\Mail\InvitationPartageMail;
use App\Models\Coffre;
use App\Models\ElementCoffre;
use App\Models\FamilyGroup;
use App\Models\FamilyMember;
use App\Models\InvitationPartage;
use App\Services\Crypto\RsaCryptoService;
use App\Services\Notifications\Contracts\MailDeliveryInterface;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BrowserClient;
use Tests\Support\LegacySchemaAuditTestCase;

/**
 * Partage par élément : le navigateur demande les clés publiques, chiffre la clé de
 * chaque élément pour chaque destinataire, puis crée les invitations. Le serveur
 * choisit l'audience (personne ou famille) et refuse toute liste qui ne lui correspond pas.
 */
class SharingAudienceTest extends LegacySchemaAuditTestCase
{
    /** @var array<int, string> clés d'élément en clair, connues du seul « navigateur » */
    private array $itemKeys = [];

    private function v2Element(Coffre $vault, string $key, string $label = 'Service audit'): ElementCoffre
    {
        $element = BrowserClient::element($key, ['label' => $label]);
        $row = $vault->elements()->create(['type' => 'login', 'label' => '', 'iv' => '', 'auth_tag' => '', ...BrowserClient::upload($element)]);
        $this->itemKeys[$row->id] = $element['item_key'];

        return $row;
    }

    private function sender(bool $entitled = true): array
    {
        [$owner, $browser] = $this->registeredUser();
        if ($entitled) {
            $owner->forceFill(['family_granted_at' => now()])->save();
        }
        $vault = $owner->coffres()->sole();
        $key = $browser['data_key'];
        $element = $this->v2Element($vault, $key);
        $this->v2Element($vault, $key, 'Not selected');
        [$familyVault] = $this->vault($owner, $browser['kek']);
        $group = FamilyGroup::create(['owner_id' => $owner->id, 'nom' => 'Audience test', 'coffre_id' => $familyVault->id]);
        FamilyMember::create(['family_group_id' => $group->id, 'user_id' => $owner->id, 'role' => 'owner']);
        $this->unlock($owner);
        $payload = ['coffre_id' => $vault->id, 'element_ids' => [$element->id], 'permission' => 'lecture'];

        return compact('owner', 'vault', 'key', 'group', 'payload', 'browser');
    }

    private function member(FamilyGroup $group): array
    {
        [$user, $browser] = $this->registeredUser();
        FamilyMember::create(['family_group_id' => $group->id, 'user_id' => $user->id, 'role' => 'member']);

        return [$user, $browser];
    }

    /** Les deux requêtes du navigateur. */
    private function browserShare(array $payload): TestResponse
    {
        $lookup = $this->postJson('/partage/destinataires', array_intersect_key($payload, array_flip(['partage_groupe', 'email', 'coffre_id'])));
        if (! $lookup->isOk()) {
            return $lookup;
        }
        $destinataires = collect($lookup->json('destinataires'))->map(fn ($r) => [
            'id' => $r['id'],
            'cles' => collect($payload['element_ids'])->mapWithKeys(fn ($id) => [
                $id => BrowserClient::wrapFor($this->itemKeys[$id] ?? random_bytes(32), $r['public_key']),
            ])->all(),
        ])->all();

        return $this->postJson('/partage', $payload + ['destinataires' => $destinataires]);
    }

    private function unwrap(string $wrapped, array $browser): string
    {
        return app(RsaCryptoService::class)->decrypterAvecClePrivee($wrapped, $browser['private_key']);
    }

    public function test_individual_mode_sends_only_the_item_keys_to_the_chosen_person(): void
    {
        $f = $this->sender();
        [$member] = $this->member($f['group']);
        [$recipient] = $this->registeredUser();
        $this->browserShare($f['payload'] + ['partage_groupe' => false, 'email' => strtoupper($recipient->email)])->assertCreated();

        $invitation = InvitationPartage::sole();
        self::assertSame($recipient->email, $invitation->email_destinataire);
        self::assertNull($invitation->family_group_id);
        self::assertNull($invitation->data_key_encrypted, 'La clé du coffre ne doit jamais être partagée.');
        self::assertSame($f['payload']['element_ids'], $invitation->element_ids);
        $id = $f['payload']['element_ids'][0];
        self::assertSame([(string) $id], array_map('strval', array_keys($invitation->item_keys)));
        self::assertSame($this->itemKeys[$id], app(RsaCryptoService::class)->decrypterAvecClePrivee($invitation->item_keys[$id], BrowserClient::keyPair()['cle_privee']));
        Mail::assertSent(InvitationPartageMail::class, 1);
        Mail::assertSent(InvitationPartageMail::class, fn ($mail) => $mail->hasTo($recipient->email) && ! $mail->hasTo($member->email));
    }

    public static function familyPlans(): array
    {
        return ['offered' => [false], 'paid' => [true]];
    }

    #[DataProvider('familyPlans')]
    public function test_family_mode_targets_only_its_members_and_accepting_gives_only_those_items(bool $paid): void
    {
        $f = $this->sender(! $paid);
        if ($paid) {
            $f['owner']->subscriptions()->create(['type' => 'famille', 'stripe_id' => 'sub_audience', 'stripe_status' => 'active', 'stripe_price' => 'price_test']);
        }
        $members = [$this->member($f['group']), $this->member($f['group'])];
        [$outsider] = $this->registeredUser();
        $otherGroup = FamilyGroup::create(['owner_id' => $outsider->id, 'nom' => 'Other family', 'coffre_id' => $outsider->coffres()->first()->id]);
        $this->browserShare($f['payload'] + ['partage_groupe' => true, 'email' => 'invalid-stale-email', 'family_group_id' => $otherGroup->id])->assertCreated();

        $invitations = InvitationPartage::all();
        self::assertEqualsCanonicalizing(array_map(fn ($member) => $member[0]->email, $members), $invitations->pluck('email_destinataire')->all());
        $id = $f['payload']['element_ids'][0];
        foreach ($members as [$member, $browser]) {
            $invitation = $invitations->firstWhere('email_destinataire', $member->email);
            self::assertSame($f['group']->id, $invitation->family_group_id);
            $link = Mail::sent(InvitationPartageMail::class)->first(fn ($mail) => $mail->hasTo($member->email))->lienAcceptation;
            $this->unlock($member);
            $this->get($link)->assertRedirect(route('dashboard'));

            $snapshot = $this->getJson('/coffre/donnees')->json();
            $received = collect($snapshot['partages_elements'])->sole();
            self::assertSame($id, $received['element']['id']);
            $itemKey = app(RsaCryptoService::class)->decrypterAvecClePrivee($received['item_key_encrypted'], BrowserClient::keyPair()['cle_privee']);
            self::assertSame($this->itemKeys[$id], $itemKey);
            self::assertFalse(collect($snapshot['coffres'])->contains('id', $f['vault']->id), 'Le destinataire ne voit pas le coffre.');
            self::assertCount(0, $member->sharesRecus()->get());
        }
        Mail::assertSent(InvitationPartageMail::class, 2);
    }

    public function test_individual_share_to_one_family_member_does_not_include_the_others(): void
    {
        $f = $this->sender();
        [$chosen] = $this->member($f['group']);
        $this->member($f['group']);
        $this->browserShare($f['payload'] + ['partage_groupe' => false, 'email' => $chosen->email])->assertCreated();
        self::assertSame($chosen->email, InvitationPartage::sole()->email_destinataire);
        self::assertNull(InvitationPartage::sole()->family_group_id);
        Mail::assertSent(InvitationPartageMail::class, 1);
    }

    public static function invalidModes(): array
    {
        return [['2'], ['famille'], [['0', '1']], [null]];
    }

    #[DataProvider('invalidModes')]
    public function test_invalid_mode_cannot_fall_back_to_another_audience(mixed $mode): void
    {
        $f = $this->sender();
        $this->postJson('/partage', $f['payload'] + ['partage_groupe' => $mode, 'email' => 'recipient@example.test', 'destinataires' => []])
            ->assertJsonValidationErrors('partage_groupe');
        $this->assertDatabaseCount('invitations_partage', 0);
        Mail::assertNothingSent();
    }

    public function test_family_mode_requires_an_active_paid_or_offered_plan(): void
    {
        $f = $this->sender(false);
        $this->member($f['group']);
        $this->postJson('/partage/destinataires', ['partage_groupe' => true])->assertForbidden();
        $this->postJson('/partage', $f['payload'] + ['partage_groupe' => true, 'destinataires' => []])->assertForbidden();
        $this->assertDatabaseCount('invitations_partage', 0);
        Mail::assertNothingSent();
    }

    public function test_empty_family_reports_an_error_not_a_successful_send(): void
    {
        $f = $this->sender();
        $this->browserShare($f['payload'] + ['partage_groupe' => true])->assertJsonValidationErrors('partage_groupe');
        $this->assertDatabaseCount('invitations_partage', 0);
        Mail::assertNothingSent();
    }

    public function test_member_cannot_use_another_owners_group_as_the_sender(): void
    {
        $f = $this->sender();
        $f['group']->update(['owner_id' => $this->user()->id]);
        $this->browserShare($f['payload'] + ['partage_groupe' => true, 'family_group_id' => $f['group']->id])->assertJsonValidationErrors('partage_groupe');
        $this->assertDatabaseCount('invitations_partage', 0);
        Mail::assertNothingSent();
    }

    public function test_uppercase_self_address_is_rejected(): void
    {
        $f = $this->sender();
        $this->browserShare($f['payload'] + ['partage_groupe' => false, 'email' => strtoupper($f['owner']->email)])->assertJsonValidationErrors('email');
        $this->assertDatabaseCount('invitations_partage', 0);
        Mail::assertNothingSent();
    }

    public function test_another_owners_vault_cannot_be_shared(): void
    {
        $f = $this->sender();
        [$recipient] = $this->registeredUser();
        [$other, $otherBrowser] = $this->registeredUser();
        $element = $this->v2Element($other->coffres()->sole(), $otherBrowser['data_key']);
        $this->browserShare(['coffre_id' => $other->coffres()->sole()->id, 'element_ids' => [$element->id], 'permission' => 'lecture',
            'partage_groupe' => false, 'email' => $recipient->email])->assertForbidden();
        $this->assertDatabaseCount('invitations_partage', 0);
        Mail::assertNothingSent();
    }

    public static function unreadyRecipients(): array
    {
        return ['unknown account' => [false], 'uninitialized account' => [true]];
    }

    #[DataProvider('unreadyRecipients')]
    public function test_no_invitation_for_an_unready_recipient(bool $exists): void
    {
        $f = $this->sender();
        if ($exists) {
            $this->user(['email' => 'unready@example.test']);
        }
        $this->browserShare($f['payload'] + ['email' => 'unready@example.test'])->assertJsonValidationErrors('email');
        $this->assertDatabaseCount('invitations_partage', 0);
        Mail::assertNothingSent();
    }

    public function test_a_family_member_without_keys_prevents_a_partial_batch(): void
    {
        $f = $this->sender();
        $this->member($f['group']);
        FamilyMember::create(['family_group_id' => $f['group']->id, 'user_id' => $this->user()->id, 'role' => 'member']);
        $this->browserShare($f['payload'] + ['partage_groupe' => true])->assertJsonValidationErrors('partage_groupe');
        $this->assertDatabaseCount('invitations_partage', 0);
        Mail::assertNothingSent();
    }

    public function test_existing_access_is_preserved_and_only_the_remaining_member_is_invited(): void
    {
        $f = $this->sender();
        [$existing] = $this->member($f['group']);
        [$remaining] = $this->member($f['group']);
        [$share] = $this->share($f['owner'], $existing, $f['vault'], $f['key']);
        $before = $share->fresh()->getAttributes();
        $this->browserShare($f['payload'] + ['partage_groupe' => true])->assertCreated();
        self::assertSame($remaining->email, InvitationPartage::sole()->email_destinataire);
        self::assertSame($before, $share->fresh()->getAttributes());
        Mail::assertSent(InvitationPartageMail::class, 1);
    }

    public function test_recipient_list_must_match_the_audience_exactly(): void
    {
        $f = $this->sender();
        [$a] = $this->member($f['group']);
        [$b] = $this->member($f['group']);
        $id = $f['payload']['element_ids'][0];
        $key = fn ($user) => ['id' => $user->id, 'cles' => [$id => BrowserClient::wrapFor($this->itemKeys[$id], BrowserClient::keyPair()['cle_publique'])]];

        // Un destinataire manquant, puis un intrus.
        $this->postJson('/partage', $f['payload'] + ['partage_groupe' => true, 'destinataires' => [$key($a)]])->assertJsonValidationErrors('destinataires');
        [$intruder] = $this->registeredUser();
        $this->postJson('/partage', $f['payload'] + ['partage_groupe' => true, 'destinataires' => [$key($a), $key($b), $key($intruder)]])->assertJsonValidationErrors('destinataires');
        $this->assertDatabaseCount('invitations_partage', 0);
    }

    public function test_each_selected_item_needs_a_key_and_garbage_keys_are_refused(): void
    {
        $f = $this->sender();
        [$recipient] = $this->registeredUser();
        $second = $this->v2Element($f['vault'], $f['key'], 'Second');
        $payload = array_replace($f['payload'], ['element_ids' => [$f['payload']['element_ids'][0], $second->id], 'partage_groupe' => false, 'email' => $recipient->email]);
        $wrapped = BrowserClient::wrapFor(random_bytes(32), BrowserClient::keyPair()['cle_publique']);

        $this->postJson('/partage', $payload + ['destinataires' => [['id' => $recipient->id, 'cles' => [$second->id => $wrapped]]]])
            ->assertJsonValidationErrors('destinataires');
        $this->postJson('/partage', $payload + ['destinataires' => [['id' => $recipient->id, 'cles' => [
            $payload['element_ids'][0] => 'clé-en-clair', $second->id => $wrapped,
        ]]]])->assertJsonValidationErrors('destinataires.0.cles.'.$payload['element_ids'][0]);
        $this->assertDatabaseCount('invitations_partage', 0);
    }

    public function test_legacy_items_must_be_upgraded_before_sharing(): void
    {
        $f = $this->sender();
        [$recipient] = $this->registeredUser();
        $legacy = $this->element($f['vault'], $f['key']);
        $this->browserShare(array_replace($f['payload'], ['element_ids' => [$legacy->id]]) + ['partage_groupe' => false, 'email' => $recipient->email])
            ->assertJsonValidationErrors('element_ids');
        $this->assertDatabaseCount('invitations_partage', 0);
    }

    public function test_partial_mail_failure_reports_a_warning_and_preserves_both_invitations(): void
    {
        $f = $this->sender();
        $this->member($f['group']);
        $this->member($f['group']);
        $this->instance(MailDeliveryInterface::class, Mockery::mock(MailDeliveryInterface::class)
            ->shouldReceive('send')->twice()->andReturn(true, false)->getMock());
        $this->browserShare($f['payload'] + ['partage_groupe' => true])->assertCreated();
        self::assertSame('warning', session('toast.type'));
        self::assertStringContainsString('2 invitation(s) créée(s), 1 email(s) envoyé(s).', session('toast.message'));
        $this->assertDatabaseCount('invitations_partage', 2);
    }

    public function test_an_element_from_another_vault_cannot_be_included(): void
    {
        $f = $this->sender();
        $this->member($f['group']);
        [$other] = $this->vault($f['owner'], $f['browser']['kek']);
        $element = $this->v2Element($other, random_bytes(32));
        $this->browserShare(array_replace($f['payload'], ['partage_groupe' => true, 'element_ids' => [$element->id]]))->assertJsonValidationErrors('element_ids');
        $this->assertDatabaseCount('invitations_partage', 0);
        Mail::assertNothingSent();
    }

    public function test_family_vault_cannot_issue_an_invitation_to_an_outsider(): void
    {
        $f = $this->sender();
        [$recipient] = $this->registeredUser();
        $f['group']->update(['coffre_id' => $f['vault']->id]);
        $this->browserShare($f['payload'] + ['partage_groupe' => false, 'email' => $recipient->email])->assertJsonValidationErrors('email');
        $this->assertDatabaseCount('invitations_partage', 0);
        Mail::assertNothingSent();
    }
}
