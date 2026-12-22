import assert from 'node:assert/strict';
import { after, afterEach, before, test } from 'node:test';
import { execFileSync, spawn } from 'node:child_process';
import { mkdtempSync, mkdirSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { createServer } from 'node:net';

const { chromium } = await import(process.env.SOLDIER_PLAYWRIGHT_MODULE ?? 'playwright');
const root = resolve(import.meta.dirname, '../..');
const master = 'Browser-Master-Only-2026!';
let env, origin, server, browser, page, sharing;
const errors = [];
let serverOutput = '';

before(async () => {
    const directory = mkdtempSync(join(tmpdir(), 'soldier-e2e-'));
    mkdirSync(join(directory, 'views'));
    const probe = createServer();
    await new Promise(resolve => probe.listen(0, '127.0.0.1', resolve));
    const port = probe.address().port;
    await new Promise(resolve => probe.close(resolve));
    origin = `http://localhost:${port}`;
    env = { ...process.env, SOLDIER_E2E_DIRECTORY: directory, APP_ENV: 'local', APP_DEBUG: 'false',
        APP_KEY: `base64:${Buffer.alloc(32, 97).toString('base64')}`, APP_URL: origin,
        DB_CONNECTION: 'sqlite', DB_DATABASE: join(directory, 'database.sqlite'), DB_URL: '',
        APP_CONFIG_CACHE: join(directory, 'config.php'), APP_ROUTES_CACHE: join(directory, 'routes.php'),
        VIEW_COMPILED_PATH: join(directory, 'views'), SESSION_DRIVER: 'database', SESSION_DOMAIN: '',
        SESSION_SECURE_COOKIE: 'false', SESSION_COOKIE: 'soldier_browser_test', CACHE_STORE: 'database',
        MAIL_MAILER: 'array', QUEUE_CONNECTION: 'sync', LOG_CHANNEL: 'null',
        STRIPE_KEY: '', STRIPE_SECRET: '', STRIPE_WEBHOOK_SECRET: '', STRIPE_PRICE_FAMILLE: '',
        GOOGLE_CLIENT_ID: '', GOOGLE_CLIENT_SECRET: '', GITHUB_CLIENT_ID: '', GITHUB_CLIENT_SECRET: '',
    };
    execFileSync('php', ['tests/Browser/prepare.php', 'init'], { cwd: root, env });
    server = spawn('php', ['-S', `127.0.0.1:${port}`, join(root, 'vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php')], { cwd: join(root, 'public'), env });
    server.stderr.on('data', chunk => { serverOutput += chunk.toString(); });
    let ready = false;
    for (let i = 0; i < 100; i++) {
        try { if ((await fetch(`${origin}/up`)).ok) { ready = true; break; } } catch {}
        await new Promise(resolve => setTimeout(resolve, 100));
    }
    assert.ok(ready, serverOutput);
    browser = await chromium.launch({ headless: true, ...(process.env.SOLDIER_BROWSER_EXECUTABLE ? { executablePath: process.env.SOLDIER_BROWSER_EXECUTABLE } : {}) });
    page = await browser.newPage();
    page.setDefaultTimeout(10000);
    page.on('pageerror', error => errors.push(error.message));
    // Une page bloquée par notre propre CSP, ou une expression Alpine refusée, est une panne.
    page.on('console', message => {
        if (/Content Security Policy|Content-Security-Policy|Alpine|CSP/.test(message.text())) errors.push(`${page.url()} ${message.text()}`);
    });
    await page.route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.origin !== origin) return route.abort();
        if (url.pathname === '/favicon') return route.fulfill({ status: 204 });
        return route.continue();
    });
});

after(async () => {
    await browser?.close();
    server?.kill();
    // Keep the specifically created temporary directory for diagnostics; never remove broad paths.
});

afterEach(async context => {
    if (! context.passed && page) console.error('Browser diagnostics:', page.url(), errors, await page.locator('.toast-title, .toast-message, .error-msg').allTextContents());
});

test('real registration, email verification and every vault form type', async () => {
    await page.goto(`${origin}/inscription`);
    await page.locator('[name=name]').fill('Browser Audit');
    await page.locator('[name=email]').fill('browser@example.test');
    await page.locator('[name=password]').fill('Browser-Account-Only-2026!');
    await page.locator('[name=password_confirmation]').fill('Browser-Account-Only-2026!');
    // Le master password n'a pas d'attribut name : il ne peut pas être soumis, les clés naissent ici.
    assert.equal(await page.locator('[name=master_password]').count(), 0);
    await page.locator('#master_password').fill(master);
    await page.locator('#master_password_confirmation').fill(master);
    const registration = page.waitForRequest(request => request.url().endsWith('/inscription') && request.method() === 'POST');
    await page.locator('form[action$="/inscription"] button[type=submit]').click();
    assert.ok(! (await registration).postData().includes(master), 'The master password must never leave the browser');
    await page.waitForURL('**/email/verify', { timeout: 60000 });
    const verification = execFileSync('php', ['tests/Browser/prepare.php', 'verification'], { cwd: root, env, encoding: 'utf8' });
    await page.goto(verification.trim());
    await page.waitForURL('**/dashboard');

    const forms = [
        ['note', 'Note sécurisée', { contenu: 'Note réellement conservée : secret de test.' }],
        ['autre', 'Autre', { contenu: 'Token de test conservé', notes: 'Détail de test' }],
        ['login', 'Mot de passe', { identifiant: 'browser@example.test', mot_de_passe: 'Secret-Element-2026!' }],
        ['carte', 'Carte', { numero: '4242424242424242', titulaire: 'TEST ONLY', expiration: '12/30', cvv: '123', code_pin: '1234' }],
        ['identite', "Pièce d'identité", { prenom: 'Test', nom: 'Identity', email: 'identity@example.test' }],
        ['cles', 'Clé SSH', { serveur: 'test.invalid', username: 'test', passphrase_ssh: 'SSH-Secret-2026!', cle_privee: 'Synthetic test key, not a real credential' }],
    ];
    for (const [type, label, fields] of forms) {
        const elementName = type === 'autre' ? `Browser autre "quoted" 'apostrophe' <img src=x onerror="window.auditXss=true">` : `Browser ${type}`;
        await page.goto(`${origin}/services/creer`);
        await page.waitForFunction(() => Boolean(window.Alpine));
        await page.getByRole('button', { name: label, exact: true }).click();
        await page.locator('[name=label]').fill(elementName);
        for (const [name, value] of Object.entries(fields)) await page.locator(`[name=${name}]:visible`).fill(value);
        const submitted = await page.locator('main form').filter({ has: page.locator('[name=label]') }).evaluate(form => [...new FormData(form).entries()]);
        if ('contenu' in fields) assert.deepEqual(submitted.filter(([key]) => key === 'contenu'), [['contenu', fields.contenu]], 'Only the selected content field must be submitted');
        await page.getByRole('button', { name: 'Sauvegarder', exact: true }).click();
        await page.waitForURL('**/dashboard');
        await page.locator('.service-card').filter({ has: page.getByText(elementName, { exact: true }) }).locator('a[title="Voir"]').click();
        await page.waitForURL(/\/services\/\d+$/);
        await page.locator('h1').filter({ hasText: elementName }).waitFor();
        const body = await page.locator('body').textContent();
        for (const [name, value] of Object.entries(fields)) {
            if (! ['mot_de_passe', 'cvv', 'code_pin', 'passphrase_ssh', 'cle_privee'].includes(name)) assert.ok(body.includes(value), `${type}: ${name} was not preserved`);
        }
        const detailUrl = page.url();
        await page.goto(`${detailUrl}/modifier`);
        await page.waitForFunction(name => document.querySelector('[name=label]')?.value === name, elementName);
        await page.locator('[name=label]').fill(`Browser ${type} edited`);
        await page.locator('form').filter({ has: page.locator('[name=label]') }).locator('button[type=submit]').click();
        await page.waitForURL(detailUrl);
        await page.locator('h1').filter({ hasText: `Browser ${type} edited` }).waitFor();
        assert.equal(await page.evaluate(() => window.auditXss), undefined);
    }
    assert.deepEqual(errors, [], 'Pages must not produce JavaScript errors');
});

test('real generator, settings and trash pages render without script errors', async () => {
    for (const path of ['/pricing', '/privacy', '/services/creer', '/generateur', '/settings', '/settings/sessions', '/partage', '/corbeille', '/dashboard']) {
        const response = await page.goto(origin + path);
        assert.equal(response.status(), 200, path);
        await page.waitForTimeout(100);
        assert.equal(new URL(page.url()).pathname, path);
    }
    await page.locator('.service-card').filter({ has: page.getByText('Browser note edited', { exact: true }) }).locator('a[title="Voir"]').click();
    await page.getByRole('button', { name: 'Supprimer', exact: true }).click();
    await page.locator('#modal-confirmation .m-ok').click();
    await page.waitForURL('**/dashboard');
    await page.goto(origin + '/corbeille');
    await page.getByText('Browser note edited', { exact: true }).waitFor();
    await page.getByRole('button', { name: 'Restaurer' }).click();
    await page.getByText('Votre corbeille est vide.').waitFor();
    await page.goto(origin + '/dashboard');
    await page.getByText('Browser note edited', { exact: true }).waitFor();
    assert.equal(await page.getByText('Browser note edited', { exact: true }).count(), 1);
    const card = page.locator('.service-card').filter({ has: page.getByText('Browser note edited', { exact: true }) });
    const favorite = page.waitForResponse(response => response.url().endsWith('/favori'));
    await card.locator('.favori-btn').click();
    assert.equal((await (await favorite).json()).favori, true);
    await page.getByRole('button', { name: 'Favoris', exact: true }).click();
    await page.waitForFunction(() => [...document.querySelectorAll('.service-card')].filter(card => getComputedStyle(card).display !== 'none').length === 1);
    assert.equal(await page.locator('.service-card:visible').count(), 1);
    assert.deepEqual(errors, []);
});

test('forgotten account password: request, new password, then a normal login', async () => {
    const link = execFileSync('php', ['tests/Browser/prepare.php', 'reset'], { cwd: root, env, encoding: 'utf8' }).trim();
    const context = await browser.newContext({ viewport: { width: 360, height: 740 } });
    const guest = await context.newPage();
    guest.on('pageerror', error => errors.push(error.message));
    guest.on('console', message => { if (/Content.Security.Policy|Alpine/.test(message.text())) errors.push(`${guest.url()} ${message.text()}`); });
    const shot = async name => {
        await guest.waitForTimeout(700);
        assert.equal(await guest.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, `${name} must fit a phone`);
        await guest.screenshot({ path: join(env.SOLDIER_E2E_DIRECTORY, `oublie-${name}.png`), fullPage: true });
    };
    await guest.goto(`${origin}/connexion`);
    await guest.locator('[name=email]').fill('unknown@example.test');
    await guest.getByRole('button', { name: 'Continuer →' }).click();
    await shot('connexion');
    await guest.getByRole('link', { name: 'Mot de passe oublié ?' }).click();
    assert.equal(await guest.locator('[name=email]').inputValue(), 'unknown@example.test');
    await shot('demande');
    await guest.getByRole('button', { name: 'Recevoir le lien' }).click();
    await guest.getByRole('heading', { name: 'Vérifiez vos courriels' }).waitFor();
    await shot('envoye');

    await guest.goto(origin + link);
    await guest.waitForURL('**/mot-de-passe/nouveau');
    const choose = async password => {
        await guest.locator('[name=nouveau_mot_de_passe]').fill(password);
        await guest.locator('[name=nouveau_mot_de_passe_confirmation]').fill(password);
        await guest.getByRole('button', { name: 'Changer le mot de passe' }).click();
    };
    await choose('123456789012');
    await guest.locator('.error-msg').waitFor();
    await guest.getByRole('button', { name: 'Afficher ou masquer le mot de passe' }).click();
    assert.equal(await guest.locator('[name=nouveau_mot_de_passe]').getAttribute('type'), 'text');
    await shot('nouveau');
    await choose('velours-tambour-92-orage');
    await guest.waitForURL('**/connexion/password');
    await guest.locator('[name=password]').fill('velours-tambour-92-orage');
    await guest.getByRole('button', { name: 'Continuer' }).click();
    await guest.waitForURL('**/deverrouiller**');
    await guest.goto(origin + link);
    await guest.getByText('Ce lien n’est plus valable').waitFor();
    await context.close();
    assert.deepEqual(errors, []);
});

test('TOTP setup asks for the master password and draws the QR code', async () => {
    await page.goto(origin + '/settings');
    await page.getByRole('button', { name: 'Configurer', exact: true }).click();
    await page.locator('#modal-master-champ').fill(master);
    await page.locator('#modal-master button[type=submit]').click();
    await page.locator('code').filter({ hasText: /^[A-Z2-7]{32}$/ }).waitFor();
    assert.deepEqual(errors, []);
});

test('attack: script injected in a page cannot run nor send data out', async () => {
    await page.goto(origin + '/dashboard');
    const before = errors.length;
    const result = await page.evaluate(async () => {
        const blocked = [];
        document.addEventListener('securitypolicyviolation', event => blocked.push(event.effectiveDirective));
        const holder = document.createElement('div');
        holder.innerHTML = '<img src="data:image/gif;base64,x" onerror="window.pirate=1"><a href="javascript:window.pirate=2">x</a>';
        document.body.append(holder);
        const inline = document.createElement('script');
        inline.textContent = 'window.pirate=3';
        document.body.append(inline);
        const remote = document.createElement('script');
        remote.src = 'https://pirate.example/x.js';
        document.body.append(remote);
        holder.querySelector('a').click();
        let evalBlocked = false;
        // Hors de l'appel de Playwright, qui lève lui-même l'interdiction d'eval.
        await new Promise(resolve => setTimeout(() => {
            try { (0, eval)('window.pirate=4'); } catch { evalBlocked = true; }
            resolve();
        }, 50));
        const sent = await fetch('https://pirate.example/vol', { method: 'POST', body: 'x', mode: 'no-cors' }).then(() => true, () => false);
        await new Promise(resolve => setTimeout(resolve, 300));
        return { pirate: window.pirate ?? null, evalBlocked, sent, blocked: [...new Set(blocked)].sort() };
    });
    errors.length = before;
    assert.equal(result.pirate, null);
    assert.equal(result.evalBlocked, true);
    assert.equal(result.sent, false);
    assert.ok(result.blocked.includes('connect-src'), 'The browser itself must refuse to send data to another site');
    assert.ok(result.blocked.some(directive => directive.startsWith('script-src')));
});

test('real WebAuthn registration, logout, assertion and vault unlock', async () => {
    await page.goto(origin + '/settings');
    const cdp = await page.context().newCDPSession(page);
    await cdp.send('WebAuthn.enable');
    await cdp.send('WebAuthn.addVirtualAuthenticator', { options: { protocol: 'ctap2', transport: 'internal', hasResidentKey: true, hasUserVerification: true, isUserVerified: true, automaticPresenceSimulation: true } });
    const registration = page.waitForResponse(response => response.url().endsWith('/passkeys/inscrire'));
    await page.locator('[data-passkey-register]').click();
    await page.locator('#modal-master-champ').fill('Not-The-Master-2026!');
    await page.locator('#modal-master button[type=submit]').click();
    await page.locator('.toast-message').filter({ hasText: 'Master password incorrect' }).waitFor();
    await page.locator('[data-passkey-register]').click();
    await page.locator('#modal-master-champ').fill(master);
    await page.locator('#modal-master button[type=submit]').click();
    const response = await registration;
    assert.equal(response.status(), 200, await response.text());
    assert.equal((await response.json()).success, true);
    const csrf = () => page.locator('meta[name="csrf-token"]').getAttribute('content');
    const replay = await page.request.post(origin + '/passkeys/inscrire', { data: response.request().postDataJSON(), headers: { 'X-CSRF-TOKEN': await csrf(), Accept: 'application/json' } });
    assert.equal(replay.status(), 422, 'Attestation challenge must be single-use');
    await page.locator('form[action$="/deconnexion"] button').first().click();
    await page.waitForURL('**/connexion');
    const assertion = page.waitForResponse(response => response.url().endsWith('/passkeys/connecter'));
    await page.locator('[data-passkey-login]').click();
    const loggedIn = await assertion;
    assert.equal(loggedIn.status(), 200, await loggedIn.text());
    // Une passkey remplace le mot de passe du compte, jamais le master password.
    await page.waitForURL('**/deverrouiller**');
    await page.locator('#master_password').fill(master);
    await page.getByRole('button', { name: 'Déverrouiller', exact: true }).click();
    await page.waitForURL('**/dashboard', { timeout: 60000 });
    const assertionReplay = await page.request.post(origin + '/passkeys/connecter', { data: loggedIn.request().postDataJSON(), headers: { 'X-CSRF-TOKEN': await csrf(), Accept: 'application/json' } });
    assert.equal(assertionReplay.status(), 422, 'Assertion challenge must be single-use');
    assert.deepEqual(errors, []);
});

test('mobile navigation opens, closes and reaches the vault', async () => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto(origin + '/dashboard');
    await page.getByRole('button', { name: 'Menu', exact: true }).click();
    await page.waitForFunction(() => document.querySelector('.sidebar').classList.contains('sidebar-open'));
    await page.locator('.sidebar a[href$="/corbeille"]').click();
    await page.waitForURL('**/corbeille');
    await page.getByRole('button', { name: 'Menu', exact: true }).click();
    await page.waitForFunction(() => document.querySelector('.sidebar').classList.contains('sidebar-open'));
    await page.locator('.sidebar a[href$="/dashboard"]').click();
    await page.waitForURL('**/dashboard');
    assert.deepEqual(errors, []);
});

test('public and error pages respect the content security policy', async () => {
    const context = await browser.newContext();
    const guest = await context.newPage();
    const problems = [];
    guest.on('pageerror', error => problems.push(error.message));
    guest.on('console', message => { if (/Content.Security.Policy|Alpine|CSP/.test(message.text())) problems.push(`${guest.url()} ${message.text()}`); });
    await guest.route('**/*', route => new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
    for (const path of ['/', '/pricing', '/privacy', '/connexion', '/inscription', '/mot-de-passe/oublie', '/page-absente']) {
        await guest.goto(origin + path);
        await guest.waitForTimeout(150);
    }
    await context.close();
    assert.deepEqual(problems, []);
});

test('admin grants and revokes complimentary access, confirms deletion, and enforces CSRF', async () => {
    await page.setViewportSize({ width: 1440, height: 1000 });
    assert.equal((await page.request.get(origin + '/admin', { headers: { Accept: 'application/json' } })).status(), 403);
    const target = JSON.parse(execFileSync('php', ['tests/Browser/prepare.php', 'admin'], { cwd: root, env, encoding: 'utf8' }));
    // Anciens favoris : l'onglet mène à la nouvelle liste, puis à la fiche du compte.
    await page.goto(origin + '/admin?tab=users');
    await page.waitForURL('**/admin/utilisateurs');
    await page.screenshot({ path: join(env.SOLDIER_E2E_DIRECTORY, 'admin-desktop.png'), fullPage: true });
    const listed = () => page.locator('tr').filter({ has: page.getByText(target.email, { exact: true }) });
    await listed().getByRole('link').click();
    await page.waitForURL(`**/admin/utilisateurs/${target.id}`);
    const row = () => page.locator('.adm');
    await row().getByRole('button', { name: 'Offrir le forfait Famille', exact: true }).click();
    await row().getByText('Famille offert', { exact: true }).waitFor();
    await row().locator('summary').filter({ hasText: 'Retirer l’accès offert' }).click();
    await row().locator('[name=confirmation]').check();
    await row().getByRole('button', { name: 'Retirer l’accès offert', exact: true }).click();
    await row().getByRole('button', { name: 'Offrir le forfait Famille', exact: true }).waitFor();

    const csrfFailure = await page.request.post(origin + `/admin/users/${target.id}`, {
        form: { _method: 'DELETE', confirmation_email: target.email }, headers: { Accept: 'application/json' },
    });
    assert.equal(csrfFailure.status(), 419, 'A forged request without a CSRF token must fail');
    await row().locator('summary').filter({ hasText: 'Supprimer le compte' }).click();
    await row().getByRole('button', { name: 'Annuler', exact: true }).click();
    assert.equal(await row().locator('form[action$="/users/' + target.id + '"]').isVisible(), false);
    await row().locator('summary').filter({ hasText: 'Supprimer le compte' }).click();
    await row().locator('[name=confirmation_email]').fill('wrong@example.test');
    await row().getByRole('button', { name: 'Supprimer définitivement', exact: true }).click();
    await page.getByRole('alert').filter({ hasText: 'L’adresse de confirmation' }).waitFor();
    assert.equal(new URL(page.url()).pathname, `/admin/utilisateurs/${target.id}`);
    await row().locator('summary').filter({ hasText: 'Supprimer le compte' }).click();
    await row().locator('[name=confirmation_email]').fill(target.email);
    await row().getByRole('button', { name: 'Supprimer définitivement', exact: true }).click();
    await page.locator('.toast-title').filter({ hasText: 'Utilisateur supprimé' }).waitFor();
    await page.waitForURL('**/admin/utilisateurs');
    assert.equal(await listed().count(), 0);
    await page.locator('tr').filter({ has: page.getByText('browser@example.test', { exact: true }) }).getByRole('link').click();
    await page.getByText('Votre propre compte ne peut pas être supprimé ici.').waitFor();
    assert.equal(await page.locator('summary').filter({ hasText: 'Supprimer le compte' }).count(), 0);
    assert.deepEqual(errors, []);
});

test('admin charts, light theme and every dashboard page work without console errors', async () => {
    const problems = [];
    const watch = message => { if (['error', 'warning'].includes(message.type()) && !/404/.test(message.text())) problems.push(`${page.url()} ${message.text()}`); };
    page.on('console', watch);
    for (const path of ['en-direct', 'audience', 'coffres', 'finances', 'export', 'connexions', 'logs', 'familles', 'courriels']) {
        assert.equal((await page.goto(`${origin}/admin/${path}`)).status(), 200, path);
    }
    await page.goto(origin + '/admin');
    const plot = page.locator('[data-chart-plot]').first();
    await plot.locator('svg path.line').waitFor({ state: 'attached' });
    await plot.focus();
    await page.keyboard.press('ArrowLeft');
    assert.match(await page.locator('.adm-tip').textContent(), /Visiteurs : \d/);
    await page.locator('[data-chart-select]').selectOption('Inscriptions');
    await page.locator('.adm-data summary').click();
    assert.equal(await page.locator('[data-chart-table] tr').count(), 31);
    assert.match(await page.locator('[data-chart-table]').textContent(), /Inscriptions/);

    const background = () => page.evaluate(() => getComputedStyle(document.body).backgroundColor);
    const dark = await background();
    await page.getByRole('button', { name: 'Thème clair' }).click();
    const light = await background();
    assert.notEqual(light, dark);
    await page.reload();
    assert.equal(await background(), light, 'The choice must survive a reload');
    await page.getByRole('button', { name: 'Thème clair' }).click();
    assert.equal(await background(), dark);
    page.off('console', watch);
    assert.deepEqual(problems, []);
    assert.deepEqual(errors, []);
});

test('payment pages handle missing Stripe config honestly and expose a safe coffee link', async () => {
    await page.goto(origin + '/pricing');
    const coffee = page.locator('a[href="https://paypal.me/BriceSteve"]');
    assert.equal(await coffee.count(), 1);
    assert.equal(await coffee.getAttribute('rel'), 'noopener noreferrer');
    await page.locator('form[action$="/pricing/checkout"] button').click();
    await page.getByRole('alert').filter({ hasText: 'Le service de paiement est indisponible' }).waitFor();
    const response = await page.goto(origin + '/pricing/succes?session_id=cs_fake');
    assert.equal(response.status(), 200);
    await page.getByRole('heading', { name: 'Confirmation du paiement en attente' }).waitFor();
    assert.deepEqual(errors, []);
});

test('complimentary owner can create a family and the admin user table remains usable on mobile', async () => {
    const listed = () => page.locator('tr').filter({ has: page.getByText('browser@example.test', { exact: true }) });
    const selfRow = page.locator('.adm');
    await page.goto(origin + '/admin/utilisateurs');
    await listed().getByRole('link').click();
    await selfRow.getByRole('button', { name: 'Offrir le forfait Famille', exact: true }).click();
    await selfRow.getByText('Famille offert', { exact: true }).waitFor();
    await page.goto(origin + '/famille');
    await page.getByRole('tab', { name: /^Coffre famille/ }).click();
    const created = page.waitForResponse(response => response.url().endsWith('/famille/creer'));
    await page.locator('button:visible', { hasText: 'Créer mon groupe →' }).click();
    assert.equal((await created).status(), 201);
    await page.waitForURL('**/famille');
    await page.locator('input[placeholder="Inviter par email..."]:visible').first().waitFor();
    assert.equal(await page.locator('input[placeholder="Inviter par email..."]:visible').count(), 1);
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto(origin + '/admin/utilisateurs');
    await listed().getByText('Famille offert', { exact: true }).waitFor();
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true);
    await page.screenshot({ path: join(env.SOLDIER_E2E_DIRECTORY, 'admin-mobile.png'), fullPage: true });
    await listed().getByRole('link').click();
    await selfRow.getByText('Famille offert', { exact: true }).waitFor();
    await selfRow.locator('summary').filter({ hasText: 'Retirer l’accès offert' }).click();
    await selfRow.locator('[name=confirmation]').check();
    await selfRow.getByRole('button', { name: 'Retirer l’accès offert', exact: true }).click();
    await selfRow.getByRole('button', { name: 'Offrir le forfait Famille', exact: true }).waitFor();
    console.info('Admin browser screenshots:', env.SOLDIER_E2E_DIRECTORY);
    assert.deepEqual(errors, []);
});

const shareStatus = () => JSON.parse(execFileSync('php', ['tests/Browser/prepare.php', 'sharing-status'], { cwd: root, env, encoding: 'utf8' }));
const shareChoices = () => page.locator('.share-element-choice:visible');
async function openSharing(vault = sharing.vault) {
    await page.goto(origin + '/partage');
    await page.getByRole('button', { name: 'Partager des éléments', exact: true }).click();
    await page.locator('#coffre_id').selectOption(String(vault));
    await shareChoices().first().waitFor();
}
async function selectOnly(label) {
    for (const choice of await shareChoices().all()) {
        const wanted = label !== null && (await choice.textContent()).includes(label);
        const input = choice.locator('input');
        if (await input.isChecked() !== wanted) await input.click();
    }
}
const send = async () => {
    const done = page.waitForResponse(response => response.url().endsWith('/partage/destinataires') || response.url().endsWith('/partage'));
    await page.getByRole('button', { name: /Envoyer/ }).click();
    return done;
};

test('sharing form lists only the decrypted elements of the selected vault', async () => {
    sharing = JSON.parse(execFileSync('php', ['tests/Browser/prepare.php', 'sharing'], { cwd: root, env, encoding: 'utf8' }));
    await page.setViewportSize({ width: 1440, height: 1000 });
    // Un élément dans le coffre Famille, chiffré par le navigateur.
    await page.goto(origin + '/services/creer');
    await page.locator('label').filter({ hasText: 'Famille' }).first().click();
    await page.locator('[name=label]').fill('Other vault only');
    await page.getByRole('button', { name: 'Sauvegarder', exact: true }).click();
    await page.waitForURL('**/famille');
    await openSharing(sharing.otherVault);
    assert.deepEqual((await shareChoices().allTextContents()).map(t => t.trim().split('\n')[0].trim()), ['Other vault only']);
    await page.locator('#coffre_id').selectOption(String(sharing.vault));
    assert.ok((await shareChoices().count()) >= 6);
    assert.equal(await page.getByText('Other vault only').count(), 0);
    await page.getByText('Groupe famille', { exact: true }).click();
    await page.locator('#email').waitFor({ state: 'hidden' });
    await page.getByText('Un utilisateur', { exact: true }).click();
    await page.locator('#email').waitFor({ state: 'visible' });
    assert.deepEqual(errors, []);
});

test('individual sharing reports an error, keeps the selection and sends only the selected item key', async () => {
    await openSharing();
    await selectOnly('Browser login edited');
    await page.locator('#email').fill('BROWSER@EXAMPLE.TEST');
    await send();
    await page.getByText('Vous ne pouvez pas partager avec vous-même.', { exact: true }).waitFor();
    assert.equal(await shareChoices().locator('input:checked').count(), 1);
    assert.deepEqual(shareStatus(), []);
    await page.locator('#email').fill(sharing.outsider);
    await page.getByRole('button', { name: /Envoyer/ }).click();
    await page.getByText('Invitations en attente (1)', { exact: false }).waitFor();
    const [invitation] = shareStatus();
    assert.equal(invitation.email_destinataire, sharing.outsider);
    assert.equal(invitation.family_group_id, null);
    assert.equal(invitation.data_key_encrypted, null, 'The vault key is never shared');
    assert.equal(invitation.element_ids.length, 1);
    assert.deepEqual(invitation.item_keys, invitation.element_ids.map(String));
    assert.deepEqual(errors, []);
});

test('family sharing on mobile refuses an empty selection and invites only members', async () => {
    await page.setViewportSize({ width: 390, height: 844 });
    await openSharing();
    await page.getByText('Groupe famille', { exact: true }).click();
    await selectOnly(null);
    await page.getByRole('button', { name: /Envoyer/ }).click();
    await page.getByText('Sélectionnez au moins un élément à partager.').waitFor();
    assert.equal(shareStatus().length, 1);
    await selectOnly('Browser carte edited');
    await page.screenshot({ path: join(env.SOLDIER_E2E_DIRECTORY, 'sharing-family-mobile.png'), fullPage: true });
    await page.getByRole('button', { name: /Envoyer/ }).click();
    await page.getByText('Invitations en attente (3)', { exact: false }).waitFor();
    const family = shareStatus().filter(invitation => invitation.family_group_id !== null);
    assert.deepEqual(family.map(invitation => invitation.email_destinataire).sort(), [...sharing.members].sort());
    for (const invitation of family) {
        assert.equal(invitation.coffre_id, sharing.vault);
        assert.equal(invitation.family_group_id, sharing.group);
        assert.equal(invitation.element_ids.length, 1);
        assert.deepEqual(invitation.item_keys, invitation.element_ids.map(String));
    }
    assert.deepEqual(errors, []);
});

/** Textes trop peu contrastés (WCAG AA) : couleur du texte contre les fonds superposés de ses parents. */
const lowContrast = target => target.evaluate(() => {
    const canvas = Object.assign(document.createElement('canvas'), { width: 1, height: 1 }).getContext('2d', { willReadFrequently: true });
    const over = (color, under) => {
        canvas.clearRect(0, 0, 1, 1);
        canvas.fillStyle = `rgb(${under})`; canvas.fillRect(0, 0, 1, 1);
        canvas.fillStyle = color; canvas.fillRect(0, 0, 1, 1);
        return [...canvas.getImageData(0, 0, 1, 1).data].slice(0, 3);
    };
    const light = rgb => rgb.map(v => v / 255).map(v => v <= .04045 ? v / 12.92 : ((v + .055) / 1.055) ** 2.4).reduce((sum, v, i) => sum + v * [.2126, .7152, .0722][i], 0);
    const found = new Set();
    const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
    while (walker.nextNode()) {
        const node = walker.currentNode.parentElement;
        if (!walker.currentNode.textContent.trim() || !node.checkVisibility({ opacityProperty: true, visibilityProperty: true }) || node.closest('[aria-hidden="true"], :disabled, option, script, style, .s-sr')) continue;
        const parents = []; for (let e = node; e; e = e.parentElement) parents.unshift(e);
        const back = parents.reduce((under, e) => over(getComputedStyle(e).backgroundColor, under), [255, 255, 255]);
        const style = getComputedStyle(node); const [a, b] = [light(back), light(over(style.color, back))].sort((x, y) => y - x);
        const ratio = (a + .05) / (b + .05);
        if (ratio < (parseFloat(style.fontSize) >= 24 ? 3 : 4.5)) found.add(`${location.pathname} « ${walker.currentNode.textContent.trim().slice(0, 40)} » ${ratio.toFixed(1)} ${style.color} / ${back}`);
    }
    return [...found];
});

test('light theme covers the whole site with readable text', async () => {
    const service = await (async () => {
        await page.goto(origin + '/dashboard');
        const link = page.locator('a[href*="/services/"]:not([href$="/creer"])').first();
        await link.waitFor();
        return new URL(await link.getAttribute('href'), origin).pathname.replace(/\/modifier$/, '');
    })();
    await page.getByRole('button', { name: 'Thème clair' }).click();
    const context = await browser.newContext({ viewport: { width: 1440, height: 900 } });
    await context.addCookies([{ name: 'soldier-theme', value: 'clair', url: origin }]);
    const guest = await context.newPage();
    const visit = async (target, path) => {
        await target.goto(origin + path);
        assert.equal(await target.evaluate(() => document.documentElement.dataset.theme), 'clair', path);
        await target.waitForTimeout(900);
        const name = path.replace(/\W+/g, '-').replace(/\d+/, 'x');
        await target.screenshot({ path: join(env.SOLDIER_E2E_DIRECTORY, `clair${name}.png`), fullPage: true });
        return lowContrast(target);
    };
    const problems = [];
    await page.setViewportSize({ width: 1440, height: 900 });
    for (const path of ['/dashboard', service, `${service}/modifier`, '/services/creer', '/corbeille', '/generateur', '/partage', '/famille', '/settings', '/settings/sessions', '/admin', '/admin/connexions', '/pricing/succes?session_id=cs_fake']) {
        problems.push(...await visit(page, path));
    }
    for (const path of ['/welcome', '/pricing', '/privacy', '/connexion', '/inscription', '/mot-de-passe/oublie', '/page-absente']) problems.push(...await visit(guest, path));
    await guest.setViewportSize({ width: 360, height: 740 });
    for (const path of ['/welcome', '/pricing', '/privacy', '/connexion']) {
        await guest.goto(origin + path);
        assert.equal(await guest.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, `${path} must fit a phone`);
        const bar = await guest.locator('.navbar :is(a, button), .privacy-guest-nav :is(a, button)').evaluateAll(items => items.map(item => item.getBoundingClientRect()).filter(box => box.width).map(box => [box.left, box.right]).sort((a, b) => a[0] - b[0]));
        assert.ok(bar.length >= 4 && bar[0][1] - bar[0][0] >= 36 && bar.every(([left, right], i) => right <= 360 && left >= (i ? bar[i - 1][1] : 0)), `${path}: ${JSON.stringify(bar)}`);
        await guest.waitForTimeout(700);
        await guest.screenshot({ path: join(env.SOLDIER_E2E_DIRECTORY, `clair-mobile${path.replace('/', '-')}.png`) });
    }
    await context.close();
    await page.goto(origin + '/dashboard');
    await page.getByRole('button', { name: 'Thème clair' }).click();
    assert.equal(await page.evaluate(() => document.documentElement.dataset.theme), 'sombre');
    assert.deepEqual(problems, []);
    assert.deepEqual(errors, []);
});
