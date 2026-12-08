<?php

namespace Tests\Feature\Audit;

use App\Mail\InvitationPartageMail;
use App\Models\InvitationPartage;
use App\Models\PartageElement;
use App\Policies\ElementCoffrePolicy;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BrowserClient;
use Tests\Support\LegacySchemaAuditTestCase;

class SharingAuthorizationTest extends LegacySchemaAuditTestCase
{
    public static function accessMatrix(): array
    {
        return [
            'reader' => ['lecture', 'accepte', false, true, false],
            'editor' => ['ecriture', 'accepte', false, true, true],
            'expired reader' => ['lecture', 'accepte', true, false, false],
            'expired editor' => ['ecriture', 'accepte', true, false, false],
            'revoked' => ['ecriture', 'revoque', false, false, false],
            'pending' => ['ecriture', 'en_entente', false, false, false],
            'refused' => ['ecriture', 'refuse', false, false, false],
        ];
    }

    #[DataProvider('accessMatrix')]
    public function test_vault_share_permissions_status_and_expiry(string $permission, string $status, bool $expired, bool $view, bool $write): void
    {
        $owner = $this->user();
        $recipient = $this->user();
        [$vault, $key] = $this->vault($owner);
        $element = $this->element($vault, $key);
        $this->share($owner, $recipient, $vault, $key, [
            'permission' => $permission, 'statut' => $status,
            'expire_le' => $expired ? now()->subMinute() : now()->addDay(),
        ]);
        $policy = new ElementCoffrePolicy;
        self::assertSame($view, $policy->view($recipient, $element));
        self::assertSame($write, $policy->update($recipient, $element));
        self::assertSame($write, $policy->rewrite($recipient, $element));
        self::assertSame($write, $policy->delete($recipient, $element));
        self::assertTrue($policy->view($owner, $element));
        self::assertFalse($policy->view($this->user(), $element));
    }

    public static function itemShareMatrix(): array
    {
        return [
            'reader' => ['lecture', false, true, false],
            'editor' => ['ecriture', false, true, true],
            'expired editor' => ['ecriture', true, false, false],
        ];
    }

    #[DataProvider('itemShareMatrix')]
    public function test_item_share_never_allows_rekeying_or_deleting(string $permission, bool $expired, bool $view, bool $write): void
    {
        $owner = $this->user();
        $recipient = $this->user();
        [$vault, $key] = $this->vault($owner);
        $element = $this->element($vault, $key);
        PartageElement::create(['element_id' => $element->id, 'proprietaire_id' => $owner->id, 'destinataire_id' => $recipient->id,
            'item_key_encrypted' => 'wrapped', 'permission' => $permission, 'expire_le' => $expired ? now()->subMinute() : null]);
        $policy = new ElementCoffrePolicy;
        self::assertSame($view, $policy->view($recipient, $element));
        self::assertSame($write, $policy->update($recipient, $element));
        self::assertFalse($policy->rewrite($recipient, $element));
        self::assertFalse($policy->delete($recipient, $element));
    }

    public function test_selected_vault_share_cannot_open_an_unselected_item(): void
    {
        $owner = $this->user();
        $recipient = $this->user();
        [$vault, $key] = $this->vault($owner);
        $selected = $this->element($vault, $key);
        $hidden = $this->element($vault, $key);
        $this->share($owner, $recipient, $vault, $key, ['element_ids' => [$selected->id], 'permission' => 'ecriture']);
        $this->unlock($recipient);
        $this->get('/services/'.$selected->id)->assertOk();
        $this->get('/services/'.$hidden->id)->assertRedirect();
        $this->putJson('/coffre/elements/'.$hidden->id, ['payload_encrypted' => '2.AAAAAAAAAAAAAAAA.BBBBBBBBBBBBBBBBBBBBBB=='])->assertForbidden();
        $this->deleteJson('/services/'.$hidden->id)->assertForbidden();
    }

    public function test_extension_snapshot_returns_only_selected_ciphertexts(): void
    {
        $owner = $this->user();
        $recipient = $this->user();
        [$vault, $key] = $this->vault($owner);
        $selected = $this->element($vault, $key);
        $this->element($vault, $key);
        $this->share($owner, $recipient, $vault, $key, ['element_ids' => [$selected->id]]);
        $snapshot = $this->withToken($recipient->createToken('t', ['read:services'])->plainTextToken)->getJson('/api/v2/vault')->assertOk()->json();
        self::assertSame([$selected->id], array_column($snapshot['elements'], 'id'));
        self::assertStringNotContainsString('vault-secret-value', json_encode($snapshot));
    }

    public function test_empty_share_selection_is_not_treated_as_the_entire_vault(): void
    {
        $owner = $this->user();
        $recipient = $this->user();
        [$vault, $key] = $this->vault($owner);
        $this->element($vault, $key);
        $this->share($owner, $recipient, $vault, $key, ['element_ids' => []]);
        $this->unlock($recipient);
        self::assertSame([], $this->getJson('/coffre/donnees')->json('elements'));
    }

    public function test_item_invitation_full_lifecycle_accepts_once_and_revokes_access(): void
    {
        [$owner, $ownerBrowser] = $this->registeredUser();
        [$recipient] = $this->registeredUser();
        $item = BrowserClient::element($ownerBrowser['data_key']);
        $element = $owner->coffres()->sole()->elements()->create(['type' => 'login', 'label' => '', 'iv' => '', 'auth_tag' => '', ...BrowserClient::upload($item)]);
        $this->unlock($owner);
        $recipients = $this->postJson('/partage/destinataires', ['email' => $recipient->email])->assertOk()->json('destinataires');
        self::assertSame($recipient->clesUser->public_key, $recipients[0]['public_key']);
        $this->postJson('/partage', [
            'coffre_id' => $element->coffre_id, 'email' => $recipient->email, 'permission' => 'lecture', 'element_ids' => [$element->id],
            'destinataires' => [['id' => $recipient->id, 'cles' => [$element->id => BrowserClient::wrapFor($item['item_key'], $recipients[0]['public_key'])]]],
        ])->assertCreated();

        $invitation = InvitationPartage::sole();
        $link = Mail::sent(InvitationPartageMail::class)->sole()->lienAcceptation;
        self::assertSame(hash('sha256', basename(parse_url($link, PHP_URL_PATH))), $invitation->token_hash);
        $this->unlock($recipient);
        $this->get($link)->assertRedirect(route('dashboard'));
        $this->get('/services/'.$element->id)->assertOk();
        $this->get($link)->assertNotFound();
        $this->assertDatabaseCount('shares_coffre', 0);
        $partage = PartageElement::sole();

        // Un tiers ne peut pas révoquer ; le propriétaire si.
        $this->unlock($this->user());
        $this->deleteJson('/partage/elements/'.$partage->id)->assertForbidden();
        $this->unlock($owner);
        $this->deleteJson('/partage/elements/'.$partage->id)->assertOk();
        self::assertFalse((new ElementCoffrePolicy)->view($recipient, $element->fresh()));
    }

    public function test_accepting_skips_items_deleted_or_moved_since_the_invitation(): void
    {
        [$owner, $ownerBrowser] = $this->registeredUser();
        [$recipient] = $this->registeredUser();
        $vault = $owner->coffres()->sole();
        $rows = collect([1, 2])->map(fn () => $vault->elements()->create(['type' => 'login', 'label' => '', 'iv' => '', 'auth_tag' => '',
            ...BrowserClient::upload(BrowserClient::element($ownerBrowser['data_key']))]));
        InvitationPartage::create([
            'coffre_id' => $vault->id, 'expediteur_id' => $owner->id, 'email_destinataire' => $recipient->email,
            'token_hash' => hash('sha256', 'tok'), 'item_keys' => [(string) $rows[0]->id => 'k1', (string) $rows[1]->id => 'k2'],
            'permission' => 'lecture', 'statut' => 'en_attente', 'expire_le' => now()->addDay(), 'element_ids' => $rows->pluck('id')->all(),
        ]);
        $rows[1]->forceDelete();
        $this->unlock($recipient);
        $this->get('/invitation/tok')->assertRedirect(route('dashboard'));
        self::assertSame([$rows[0]->id], PartageElement::pluck('element_id')->all());
    }
}
