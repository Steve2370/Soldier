<?php

use App\Models\FamilyGroup;
use App\Models\FamilyMember;
use App\Models\InvitationPartage;
use App\Models\User;
use App\Services\Auth\UserRegistrationService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Tests\Support\BrowserClient;

// This helper is only allowed to operate on the disposable browser-test database.
$directory = getenv('SOLDIER_E2E_DIRECTORY');
$database = getenv('DB_DATABASE');
if (! is_string($directory) || ! preg_match('#^/.*soldier-e2e-[^/]+$#', $directory)
    || ! is_dir($directory) || $database !== $directory.'/database.sqlite'
    || getenv('DB_CONNECTION') !== 'sqlite' || getenv('MAIL_MAILER') !== 'array'
    || getenv('APP_ENV') !== 'local' || getenv('DB_URL') !== '') {
    throw new RuntimeException('Refusing to use a non-isolated browser-test environment.');
}

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (($argv[1] ?? '') === 'init') {
    touch($database);
    Artisan::call('migrate', ['--force' => true]);
    echo Artisan::output();
} elseif (($argv[1] ?? '') === 'verification') {
    $user = User::where('email', 'browser@example.test')->sole();
    echo URL::temporarySignedRoute('verification.verify', now()->addMinutes(5), [
        'id' => $user->id, 'hash' => sha1($user->getEmailForVerification()),
    ]);
} elseif (($argv[1] ?? '') === 'admin') {
    $admin = User::where('email', 'browser@example.test')->sole();
    $admin->forceFill(['is_admin' => true])->save();
    $target = User::factory()->create(['name' => 'Disposable Admin Target', 'email' => 'admin-target@example.test']);
    echo json_encode(['id' => $target->id, 'email' => $target->email], JSON_THROW_ON_ERROR);
} elseif (($argv[1] ?? '') === 'reset') {
    // Le courriel reste dans la mémoire du serveur de test : même lien, créé ici.
    $user = User::firstWhere('email', 'forgetful@example.test') ?? User::factory()->create(['name' => 'Forgetful Person', 'email' => 'forgetful@example.test']);
    echo route('mot-de-passe.lien', ['user' => $user->id, 'token' => Password::broker()->createToken($user)], false);
} elseif (($argv[1] ?? '') === 'sharing') {
    $owner = User::where('email', 'browser@example.test')->sole();
    $owner->forceFill(['family_granted_at' => now()])->save();
    $group = FamilyGroup::where('owner_id', $owner->id)->sole();
    $members = [];
    foreach (['member-one', 'member-two', 'outsider'] as $name) {
        // Clés générées comme le ferait le navigateur du destinataire.
        $recipient = app(UserRegistrationService::class)->inscrire([
            'name' => 'Browser '.$name, 'email' => $name.'@example.test',
            'password' => 'Synthetic-Account-Only-2026!', ...BrowserClient::account('Synthetic-Master-Only-2026!')['upload'],
        ]);
        $recipient->forceFill(['email_verified_at' => now()])->save();
        if ($name !== 'outsider') {
            FamilyMember::create(['family_group_id' => $group->id, 'user_id' => $recipient->id, 'role' => 'member']);
            $members[] = $recipient->email;
        }
    }
    $vault = $owner->coffres()->where('id', '!=', $group->coffre_id)->firstOrFail();
    echo json_encode(['vault' => $vault->id, 'otherVault' => $group->coffre_id,
        'members' => $members, 'outsider' => 'outsider@example.test', 'group' => $group->id], JSON_THROW_ON_ERROR);
} elseif (($argv[1] ?? '') === 'sharing-status') {
    $owner = User::where('email', 'browser@example.test')->sole();
    echo InvitationPartage::where('expediteur_id', $owner->id)->orderBy('id')
        ->get(['email_destinataire', 'coffre_id', 'element_ids', 'family_group_id', 'data_key_encrypted', 'item_keys'])
        ->map(fn ($i) => [...$i->only(['email_destinataire', 'coffre_id', 'element_ids', 'family_group_id', 'data_key_encrypted']),
            'item_keys' => array_map('strval', array_keys($i->item_keys ?? []))])->toJson();
} else {
    throw new RuntimeException('Unknown browser-test operation.');
}
