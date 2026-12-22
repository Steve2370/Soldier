<?php

namespace Tests\Feature\Audit;

use App\Models\FamilyGroup;
use App\Models\FamilyMember;
use App\Models\ShareCoffre;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Stripe\ApiRequestor;
use Tests\Support\BrowserClient;
use Tests\Support\FakeStripeHttpClient;
use Tests\Support\LegacySchemaAuditTestCase;

/** Suppression par le titulaire : preuve du master password, puis résiliation Stripe, puis effacement. */
class AccountDeletionTest extends LegacySchemaAuditTestCase
{
    private FakeStripeHttpClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();
        $this->stripe = new FakeStripeHttpClient;
        ApiRequestor::setHttpClient($this->stripe);
    }

    private function subscribe(User $user, string $id = 'sub_test', string $status = 'active'): void
    {
        $user->subscriptions()->create(['type' => 'famille', 'stripe_id' => $id, 'stripe_status' => $status, 'stripe_price' => 'price_x', 'quantity' => 1]);
    }

    private function cancelled(string $id = 'sub_test'): array
    {
        return ['method' => 'delete', 'path' => "/v1/subscriptions/$id", 'body' => ['object' => 'subscription', 'id' => $id, 'status' => 'canceled']];
    }

    public function test_deletion_requires_the_master_password_proof_and_removes_everything(): void
    {
        [$user, $browser] = $this->registeredUser();
        $user->createToken('audit');
        $vault = $user->coffres()->sole();
        $this->element($vault, $browser['data_key']);
        $this->element($vault, $browser['data_key'])->delete(); // corbeille
        DB::table('sessions')->insert(['id' => 'autre', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);
        $this->unlock($user);

        $this->delete('/settings/compte')->assertSessionHasErrors('auth_token');
        $this->delete('/settings/compte', ['auth_token' => BrowserClient::account('faux')['auth_token']])
            ->assertSessionHasErrors('suppression')->assertSessionDoesntHaveErrors('master_password');
        $this->assertDatabaseCount('cles_user', 1);

        $this->delete('/settings/compte', ['auth_token' => $browser['auth_token']])->assertRedirect(route('welcome'));
        $this->assertSoftDeleted('users', ['id' => $user->id]);
        foreach (['cles_user', 'personal_access_tokens', 'elements_coffres'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertDatabaseMissing('sessions', ['id' => 'autre']);
        $this->assertGuest();
        self::assertSame([], $this->stripe->requests);
    }

    public function test_proof_attempts_are_rate_limited(): void
    {
        [$user, $browser] = $this->registeredUser();
        $this->unlock($user);
        $wrong = BrowserClient::account('faux')['auth_token'];
        for ($i = 0; $i < 5; $i++) {
            $this->delete('/settings/compte', ['auth_token' => $wrong])->assertSessionHasErrors('suppression');
        }
        $this->delete('/settings/compte', ['auth_token' => $browser['auth_token']])->assertStatus(429);
        $this->assertNotSoftDeleted('users', ['id' => $user->id]);
    }

    public function test_google_account_can_delete_itself(): void
    {
        [$user, $browser] = $this->registeredUser(['oauth_provider' => 'google', 'oauth_id' => '1', 'password' => 'mot-de-passe-aleatoire']);
        $this->unlock($user);
        $this->delete('/settings/compte', ['auth_token' => $browser['auth_token']])->assertRedirect(route('welcome'));
        $this->assertSoftDeleted('users', ['id' => $user->id]);
    }

    public function test_subscriptions_are_cancelled_at_stripe_before_the_account_is_deleted(): void
    {
        [$user, $browser] = $this->registeredUser(['stripe_id' => 'cus_test']);
        $this->subscribe($user, 'sub_old', 'canceled');
        $this->subscribe($user, 'sub_late', 'past_due');
        $this->subscribe($user);
        $this->stripe->responses = [$this->cancelled('sub_late'), $this->cancelled()];
        $this->unlock($user);

        $this->delete('/settings/compte', ['auth_token' => $browser['auth_token']])->assertRedirect(route('welcome'));
        self::assertCount(2, $this->stripe->requests);
        self::assertSame(['canceled'], DB::table('subscriptions')->distinct()->pluck('stripe_status')->all());
        $this->assertSoftDeleted('users', ['id' => $user->id]);
        $this->artisan('soldier:abonnements-orphelins')->expectsOutputToContain('Aucun compte supprimé')->assertSuccessful();
    }

    public function test_stripe_outage_keeps_the_account_and_its_data(): void
    {
        [$user, $browser] = $this->registeredUser(['stripe_id' => 'cus_test']);
        $this->subscribe($user);
        $this->stripe->responses = [['method' => 'delete', 'path' => '/v1/subscriptions/sub_test', 'status' => 401,
            'body' => ['error' => ['type' => 'authentication_error', 'message' => 'secret-provider-details']]]];
        $this->unlock($user);

        $this->from('/settings')->delete('/settings/compte', ['auth_token' => $browser['auth_token']])
            ->assertRedirect('/settings')->assertSessionHasErrors('suppression');
        self::assertStringNotContainsString('secret-provider', session('errors')->first('suppression'));
        $this->assertNotSoftDeleted('users', ['id' => $user->id]);
        $this->assertDatabaseCount('cles_user', 1);
        $this->assertAuthenticatedAs($user);
    }

    public function test_subscription_already_gone_at_stripe_does_not_block_deletion(): void
    {
        [$user, $browser] = $this->registeredUser(['stripe_id' => 'cus_test']);
        $this->subscribe($user);
        $this->stripe->responses = [['method' => 'delete', 'path' => '/v1/subscriptions/sub_test', 'status' => 404,
            'body' => ['error' => ['type' => 'invalid_request_error', 'code' => 'resource_missing', 'message' => 'No such subscription']]]];
        $this->unlock($user);
        $this->delete('/settings/compte', ['auth_token' => $browser['auth_token']])->assertRedirect(route('welcome'));
        $this->assertSoftDeleted('users', ['id' => $user->id]);
    }

    public function test_family_members_lose_access_when_the_owner_leaves(): void
    {
        [$owner, $browser] = $this->registeredUser(['family_granted_at' => now()]);
        [$member] = $this->registeredUser();
        $vault = $owner->coffres()->sole();
        $group = FamilyGroup::create(['owner_id' => $owner->id, 'nom' => 'F', 'coffre_id' => $vault->id]);
        FamilyMember::create(['family_group_id' => $group->id, 'user_id' => $owner->id, 'role' => 'owner']);
        FamilyMember::create(['family_group_id' => $group->id, 'user_id' => $member->id, 'role' => 'member']);
        $this->share($owner, $member, $vault, $browser['data_key'], ['family_group_id' => $group->id]);
        $this->unlock($owner);

        $this->delete('/settings/compte', ['auth_token' => $browser['auth_token']])->assertRedirect(route('welcome'));
        self::assertSame(0, ShareCoffre::where('destinataire_id', $member->id)->count());
        $this->assertDatabaseCount('family_groups', 0);
        $this->assertDatabaseCount('family_members', 0);
        $this->assertNotSoftDeleted('users', ['id' => $member->id]);
    }

    public function test_member_leaving_marks_the_family_vault_for_rotation(): void
    {
        [$owner, $ownerBrowser] = $this->registeredUser(['family_granted_at' => now()]);
        [$member, $browser] = $this->registeredUser();
        $vault = $owner->coffres()->sole();
        $group = FamilyGroup::create(['owner_id' => $owner->id, 'nom' => 'F', 'coffre_id' => $vault->id]);
        FamilyMember::create(['family_group_id' => $group->id, 'user_id' => $member->id, 'role' => 'member']);
        $this->share($owner, $member, $vault, $ownerBrowser['data_key'], ['family_group_id' => $group->id]);
        $this->unlock($member);

        $this->delete('/settings/compte', ['auth_token' => $browser['auth_token']])->assertRedirect(route('welcome'));
        $this->assertDatabaseCount('shares_coffre', 0);
        self::assertEquals(1, DB::table('coffres')->where('id', $vault->id)->value('rotation_requise'));
        $this->assertDatabaseCount('family_groups', 1);
    }

    public function test_command_lists_deleted_accounts_still_billed(): void
    {
        [$user] = $this->registeredUser(['stripe_id' => 'cus_test']);
        $this->subscribe($user, 'sub_orphelin');
        $user->delete();
        $this->artisan('soldier:abonnements-orphelins')->expectsOutputToContain('sub_orphelin')->assertSuccessful();
    }
}
