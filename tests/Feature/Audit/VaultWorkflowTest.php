<?php

namespace Tests\Feature\Audit;

use App\Models\ElementCoffre;
use App\Models\PartageElement;
use App\Services\Coffre\CoffreService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BrowserClient;
use Tests\Support\LegacySchemaAuditTestCase;

/**
 * Le coffre côté serveur après la bascule : il range des enveloppes chiffrées par
 * le navigateur et n'en connaît ni le nom, ni l'URL, ni le contenu.
 */
class VaultWorkflowTest extends LegacySchemaAuditTestCase
{
    public static function elementTypes(): array
    {
        return [
            'login' => ['login', 'mot_de_passe', 'Secret-Login-2026'],
            'card' => ['carte', 'numero', '4242424242424242'],
            'note' => ['note', 'contenu', 'Une note privée'],
            'identity' => ['identite', 'passeport', 'AUDIT-PASSPORT'],
            'ssh' => ['cles', 'cle_privee', 'synthetic-private-key'],
            'other' => ['autre', 'contenu', 'synthetic-api-token'],
        ];
    }

    #[DataProvider('elementTypes')]
    public function test_browser_encrypted_items_are_stored_opaque_and_read_back(string $type, string $field, string $secret): void
    {
        [$user, $browser] = $this->registeredUser();
        $vault = $user->coffres()->sole();
        $this->unlock($user);
        $element = BrowserClient::element($browser['data_key'], [
            'label' => 'Élément secret '.$type, 'url' => 'https://secret-site.example', 'donnees' => [$field => $secret],
        ]);

        $id = $this->postJson('/coffre/elements', ['coffre_id' => $vault->id, 'type' => $type, ...BrowserClient::upload($element)])
            ->assertCreated()->assertJsonPath('element.label', null)->json('element.id');

        $row = ElementCoffre::findOrFail($id);
        self::assertSame(['', null, null, 2], [$row->label, $row->url, $row->favicon_url, (int) $row->version_schema]);
        foreach ([$secret, 'Élément secret', 'secret-site'] as $plain) {
            self::assertStringNotContainsString($plain, json_encode($row->getAttributes()));
        }

        // Pages : structure seulement, aucune donnée du coffre.
        foreach (['/services/'.$id, '/services/'.$id.'/modifier', '/dashboard'] as $page) {
            $this->get($page)->assertOk()->assertDontSee($secret)->assertDontSee('Élément secret');
        }

        $snapshot = $this->getJson('/coffre/donnees')->assertOk()->json();
        $stored = collect($snapshot['elements'])->firstWhere('id', $id);
        self::assertSame($secret, BrowserClient::open($stored, $browser['data_key'])['donnees'][$field]);
        self::assertStringNotContainsString($secret, json_encode($snapshot));

        // Modification : même clé d'élément, nouveau contenu chiffré.
        $payload = BrowserClient::encryptV2(json_encode(['v' => 2, 'label' => 'x', 'url' => null, 'donnees' => [$field => $secret.'-new']]),
            $element['item_key'], 'soldier/v2/item/'.$element['uuid']);
        $this->putJson('/coffre/elements/'.$id, ['payload_encrypted' => $payload])->assertOk();
        self::assertSame($secret.'-new', BrowserClient::open($row->fresh(), $browser['data_key'])['donnees'][$field]);
    }

    public function test_vault_data_requires_the_master_password_proof(): void
    {
        [$user] = $this->registeredUser();
        $this->actingAs($user);
        $this->getJson('/coffre/donnees')->assertStatus(423)->assertJsonPath('error', 'vault_locked');
        $this->get('/dashboard')->assertRedirect(route('coffre.deverrouiller', ['retour' => '/dashboard']));
        $this->postJson('/coffre/elements', [])->assertStatus(423);
    }

    public function test_legacy_items_are_migrated_to_their_own_key(): void
    {
        [$user, $browser] = $this->registeredUser();
        $vault = $user->coffres()->sole();
        $legacy = app(CoffreService::class)->ajouterElement($vault, [
            'type' => 'login', 'label' => 'Ancien nom en clair', 'url' => 'https://ancien.example', 'mot_de_passe' => 'old-secret',
        ], $browser['data_key']);
        self::assertSame('Ancien nom en clair', $legacy->label);
        $this->unlock($user);

        $v2 = BrowserClient::element($browser['data_key'], ['label' => 'Ancien nom en clair', 'donnees' => ['mot_de_passe' => 'old-secret']]);
        $this->postJson('/coffre/migration', ['elements' => [['id' => $legacy->id, ...BrowserClient::upload($v2)]]])
            ->assertOk()->assertJsonPath('migres', 1);

        $row = $legacy->fresh();
        self::assertSame(['', null, null, 2, $v2['uuid']], [$row->label, $row->url, $row->favicon_url, (int) $row->version_schema, $row->uuid]);
        self::assertSame('old-secret', BrowserClient::open($row, $browser['data_key'])['donnees']['mot_de_passe']);

        // Une seconde migration ne touche plus rien.
        $again = BrowserClient::element($browser['data_key']);
        $this->postJson('/coffre/migration', ['elements' => [['id' => $legacy->id, ...BrowserClient::upload($again)]]])->assertJsonPath('migres', 0);
        self::assertSame($v2['uuid'], $row->fresh()->uuid);
    }

    public function test_migration_ignores_items_of_other_users(): void
    {
        [$owner, $ownerBrowser] = $this->registeredUser();
        [$attacker, $attackerBrowser] = $this->registeredUser();
        $victim = app(CoffreService::class)->ajouterElement($owner->coffres()->sole(), ['type' => 'login', 'label' => 'Victime'], $ownerBrowser['data_key']);
        $this->unlock($attacker);
        $forged = BrowserClient::element($attackerBrowser['data_key']);
        $this->postJson('/coffre/migration', ['elements' => [['id' => $victim->id, ...BrowserClient::upload($forged)]]])->assertJsonPath('migres', 0);
        self::assertSame(1, (int) $victim->fresh()->version_schema);
    }

    public function test_payload_only_update_is_refused_for_a_legacy_item(): void
    {
        [$user, $browser] = $this->registeredUser();
        $legacy = app(CoffreService::class)->ajouterElement($user->coffres()->sole(), ['type' => 'login', 'label' => 'Ancien'], $browser['data_key']);
        $this->unlock($user);
        $this->putJson('/coffre/elements/'.$legacy->id, ['payload_encrypted' => '2.AAAAAAAAAAAAAAAA.BBBBBBBBBBBBBBBBBBBBBB=='])
            ->assertUnprocessable()->assertJsonValidationErrors('payload_encrypted');
    }

    public static function invalidUploads(): array
    {
        return [
            'clear text payload' => ['payload_encrypted', '{"label":"en clair"}'],
            'v1 envelope as v2' => ['payload_encrypted', 'AAAA'],
            'bad item key' => ['item_key_encrypted', 'not-an-envelope'],
            'bad uuid' => ['uuid', 'abc'],
            'version 1' => ['version_schema', 1],
            'unknown type' => ['type', 'admin'],
        ];
    }

    #[DataProvider('invalidUploads')]
    public function test_only_well_formed_v2_envelopes_are_accepted(string $field, mixed $value): void
    {
        [$user, $browser] = $this->registeredUser();
        $this->unlock($user);
        $body = ['coffre_id' => $user->coffres()->sole()->id, 'type' => 'login', ...BrowserClient::upload(BrowserClient::element($browser['data_key']))];
        $this->postJson('/coffre/elements', [...$body, $field => $value])->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertDatabaseCount('elements_coffres', 0);
    }

    public function test_user_cannot_create_an_item_in_another_users_vault(): void
    {
        [$owner] = $this->registeredUser();
        [$attacker, $browser] = $this->registeredUser();
        $this->unlock($attacker);
        $this->postJson('/coffre/elements', ['coffre_id' => $owner->coffres()->sole()->id, 'type' => 'login',
            ...BrowserClient::upload(BrowserClient::element($browser['data_key']))])->assertNotFound();
        $this->assertDatabaseCount('elements_coffres', 0);
    }

    public function test_item_share_recipient_can_edit_but_not_rekey_nor_delete(): void
    {
        [$owner, $ownerBrowser] = $this->registeredUser();
        [$recipient] = $this->registeredUser();
        $element = BrowserClient::element($ownerBrowser['data_key']);
        $row = $owner->coffres()->sole()->elements()->create(['type' => 'login', 'label' => '', 'iv' => '', 'auth_tag' => '', ...BrowserClient::upload($element)]);
        PartageElement::create(['element_id' => $row->id, 'proprietaire_id' => $owner->id, 'destinataire_id' => $recipient->id,
            'item_key_encrypted' => BrowserClient::wrapFor($element['item_key'], BrowserClient::keyPair()['cle_publique']), 'permission' => 'ecriture']);
        $this->unlock($recipient);

        $payload = BrowserClient::encryptV2('{"v":2,"label":"modifié","url":null,"donnees":{}}', $element['item_key'], 'soldier/v2/item/'.$element['uuid']);
        $this->putJson('/coffre/elements/'.$row->id, ['payload_encrypted' => $payload])->assertOk();
        $this->putJson('/coffre/elements/'.$row->id, BrowserClient::upload(BrowserClient::element(random_bytes(32), [], $element['uuid'])))->assertForbidden();
        $this->deleteJson('/services/'.$row->id)->assertForbidden();
        $this->get('/services/'.$row->id)->assertOk();
    }

    public function test_read_only_item_share_cannot_edit(): void
    {
        [$owner, $ownerBrowser] = $this->registeredUser();
        [$recipient] = $this->registeredUser();
        $element = BrowserClient::element($ownerBrowser['data_key']);
        $row = $owner->coffres()->sole()->elements()->create(['type' => 'login', 'label' => '', 'iv' => '', 'auth_tag' => '', ...BrowserClient::upload($element)]);
        PartageElement::create(['element_id' => $row->id, 'proprietaire_id' => $owner->id, 'destinataire_id' => $recipient->id,
            'item_key_encrypted' => 'wrapped', 'permission' => 'lecture']);
        $this->unlock($recipient);
        $this->putJson('/coffre/elements/'.$row->id, ['payload_encrypted' => $row->payload_encrypted])->assertForbidden();
        // Une page refusée renvoie vers une page autorisée (gestionnaire d'exceptions du site).
        $this->get('/services/'.$row->id.'/modifier')->assertRedirect();
    }

    public function test_delete_retains_the_item_for_the_trash_and_restore_works(): void
    {
        [$user, $browser] = $this->registeredUser();
        $this->unlock($user);
        $id = $this->postJson('/coffre/elements', ['coffre_id' => $user->coffres()->sole()->id, 'type' => 'note',
            ...BrowserClient::upload(BrowserClient::element($browser['data_key']))])->json('element.id');
        $this->deleteJson('/services/'.$id)->assertOk();
        $this->assertSoftDeleted('elements_coffres', ['id' => $id]);
        self::assertNotNull(collect($this->getJson('/coffre/donnees')->json('elements'))->firstWhere('id', $id)['supprime_le']);
        $this->patchJson('/corbeille/'.$id.'/restaurer')->assertOk();
        $this->assertNotSoftDeleted('elements_coffres', ['id' => $id]);
    }

    public function test_favorite_toggles_both_directions(): void
    {
        $user = $this->user();
        [$vault, $key] = $this->vault($user);
        $element = $this->element($vault, $key);
        $this->unlock($user);
        $this->patchJson('/services/'.$element->id.'/favori')->assertOk()->assertJsonPath('favori', true);
        $this->patchJson('/services/'.$element->id.'/favori')->assertOk()->assertJsonPath('favori', false);
    }

    public function test_the_old_form_endpoints_are_gone(): void
    {
        [$user] = $this->registeredUser();
        $this->unlock($user);
        self::assertContains($this->post('/services', ['type' => 'login', 'label' => 'en clair'])->getStatusCode(), [404, 405]);
        $this->assertDatabaseCount('elements_coffres', 0);
    }

    public function test_rate_limits_are_counted_per_feature(): void
    {
        [$user, $browser] = $this->registeredUser();
        $this->unlock($user);
        for ($i = 0; $i < 12; $i++) {
            $this->postJson('/coffre/elements', ['coffre_id' => $user->coffres()->sole()->id, 'type' => 'note',
                ...BrowserClient::upload(BrowserClient::element($browser['data_key']))])->assertCreated();
        }
        // Douze écritures ne doivent pas épuiser la limite (10/min) du partage.
        $this->postJson('/partage/destinataires', ['email' => 'absent@example.test'])->assertJsonValidationErrors('email');
        $this->postJson('/partage', [])->assertUnprocessable();
    }
}
