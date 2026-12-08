/**
 * Tests de la bibliothèque zero-knowledge.
 *
 * fixtures/php-v1.json a été produit par le VRAI code crypto du serveur
 * (app/Services/Crypto) : ces tests prouvent que le navigateur relit exactement
 * les comptes, coffres, éléments et partages existants.
 *
 * Lancer : npm run test:js
 */
import 'fake-indexeddb/auto'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { describe, it } from 'node:test'
import {
    changeMasterPassword, createAccount, deriveMasterSecrets, openAccount, CryptoFormatError, decryptElement, decryptElementWithItemKey, deriveMasterKeyBytes,
    encryptNewElement, encryptUpdatedContent, KeyStore, migrateElementToV2, openItemKey, openOwnVaultKey, openSharedItemKey,
    openSharedVaultKey, rotateItemKey, shareItemKey, toHex, unlockAccount, validateKdfParams, WrongMasterPasswordError,
    type AccountKeyMaterial, type ElementRecord,
} from '../../resources/js/zk'

const fx = JSON.parse(readFileSync(new URL('./fixtures/php-v1.json', import.meta.url), 'utf8'))
const alice: AccountKeyMaterial = fx.alice.cles_user
const bob: AccountKeyMaterial = fx.bob.cles_user
const v1Element: ElementRecord = fx.element
const expected = { label: 'GitHub', url: 'https://github.com/login', donnees: fx.element.expected_payload }

describe('Argon2id identique à libsodium', () => {
    it('reproduit le vecteur connu du serveur', async () => {
        const mk = await deriveMasterKeyBytes(fx.kat.password, fx.kat.salt_hex, alice.kdf_params)
        assert.equal(toHex(mk), fx.kat.mk_hex)
    })

    it('reproduit la clé maîtresse d’un compte réel (UTF-8 et emoji compris)', async () => {
        const mk = await deriveMasterKeyBytes(fx.alice.master_password, alice.kdf_salt, alice.kdf_params)
        assert.equal(toHex(mk), fx.alice.mk_hex)
    })

    it('refuse des paramètres affaiblis', () => {
        assert.throws(() => validateKdfParams({ ...alice.kdf_params as object, memoire: 1024 * 1024 }), CryptoFormatError)
        assert.throws(() => validateKdfParams({ ...alice.kdf_params as object, iterations: 1 }), CryptoFormatError)
        assert.throws(() => validateKdfParams({ ...alice.kdf_params as object, algorithme: 'argon2i' }), CryptoFormatError)
    })
})

describe('Comptes existants (format serveur)', () => {
    it('déverrouille un compte créé par le serveur', async () => {
        const account = await unlockAccount(alice, fx.alice.master_password)
        assert.equal(account.kek.extractable, false)
        assert.equal(account.privateKey?.extractable, false)
        assert.match(account.authToken, /^[A-Za-z0-9+/]{43}=$/)
    })

    it('dérive la preuve avec le seul sel, puis ouvre le compte sans relancer Argon2id', async () => {
        const secrets = await deriveMasterSecrets(alice.kdf_salt, alice.kdf_params, fx.alice.master_password)
        assert.equal(secrets.authToken, fx.alice.auth_token)
        assert.equal(secrets.masterKey.extractable, false)
        const account = await openAccount(alice, secrets)
        const dk = await openOwnVaultKey(fx.coffre.data_key_encrypted, account.kek)
        assert.deepEqual(await decryptElement(v1Element, dk), expected)
    })

    it('rejette un mauvais master password', async () => {
        await assert.rejects(unlockAccount(alice, 'pas-le-bon'), WrongMasterPasswordError)
    })

    it('lit un élément v1 du coffre', async () => {
        const account = await unlockAccount(alice, fx.alice.master_password)
        const dk = await openOwnVaultKey(fx.coffre.data_key_encrypted, account.kek)
        assert.deepEqual(await decryptElement(v1Element, dk), expected)
    })

    it('ouvre un partage chiffré par phpseclib (RSA-OAEP-SHA256)', async () => {
        const account = await unlockAccount(bob, fx.bob.master_password)
        const dk = await openSharedVaultKey(fx.share.data_key_destinataire_encrypted, account.privateKey!)
        assert.deepEqual(await decryptElement(v1Element, dk), expected)
    })

    it('calcule le même jeton d’autorisation que le serveur (MasterAuthToken.php)', async () => {
        const account = await unlockAccount(alice, fx.alice.master_password)
        assert.equal(account.authToken, fx.alice.auth_token)
    })

    it('le jeton d’autorisation est stable pour un même master password', async () => {
        const a = await unlockAccount(alice, fx.alice.master_password)
        const b = await unlockAccount(alice, fx.alice.master_password)
        assert.equal(a.authToken, b.authToken)
    })
})

describe('Éléments v2', () => {
    async function aliceVaultKey(extractable = false) {
        const account = await unlockAccount(alice, fx.alice.master_password)
        return openOwnVaultKey(fx.coffre.data_key_encrypted, account.kek, extractable)
    }

    it('migre un élément v1 : nom et URL passent dans le contenu chiffré', async () => {
        const dk = await aliceVaultKey()
        const v2 = await migrateElementToV2(v1Element, dk)
        const record: ElementRecord = { ...v2, type: 'login', label: '', url: null, iv: '', auth_tag: '' }
        assert.deepEqual(await decryptElement(record, dk), expected)
        assert.ok(!v2.payload_encrypted.includes('GitHub'))
        assert.match(v2.payload_encrypted, /^2\./)
    })

    it('refuse un contenu déplacé d’un élément à un autre (AAD)', async () => {
        const dk = await aliceVaultKey()
        const a = await encryptNewElement(expected, dk)
        const b = await encryptNewElement({ label: 'Autre', url: null, donnees: { contenu: 'x' } }, dk)
        const swapped: ElementRecord = { ...b, type: 'login', payload_encrypted: a.payload_encrypted }
        await assert.rejects(decryptElement(swapped, dk))
        const keySwapped: ElementRecord = { ...b, type: 'login', item_key_encrypted: a.item_key_encrypted }
        await assert.rejects(decryptElement(keySwapped, dk))
    })

    it('détecte toute modification du chiffré', async () => {
        const dk = await aliceVaultKey()
        const v2 = await encryptNewElement(expected, dk)
        // Un caractère du milieu porte 6 bits utiles (près de la fin, « == » peut n'en laisser que 2,
        // et changer un bit de remplissage ne modifie aucun octet : le test devenait aléatoire).
        const at = v2.payload_encrypted.length - 20
        const flipped = v2.payload_encrypted.slice(0, at) + (v2.payload_encrypted[at] === 'A' ? 'B' : 'A') + v2.payload_encrypted.slice(at + 1)
        await assert.rejects(decryptElement({ ...v2, type: 'login', payload_encrypted: flipped }, dk))
    })

    it('met à jour le contenu avec la même clé d’élément', async () => {
        const dk = await aliceVaultKey()
        const v2 = await encryptNewElement(expected, dk)
        const record: ElementRecord = { ...v2, type: 'login' }
        const ik = await openItemKey(record, dk)
        const changed = { ...expected, donnees: { ...expected.donnees, mot_de_passe: 'nouveau' } }
        const { payload_encrypted } = await encryptUpdatedContent(record, changed, ik)
        assert.deepEqual(await decryptElement({ ...record, payload_encrypted }, dk), changed)
    })

    it('partage un seul élément sans exposer la clé du coffre', async () => {
        const dk = await aliceVaultKey()
        const v2 = await encryptNewElement(expected, dk)
        const record: ElementRecord = { ...v2, type: 'login' }
        const wrapped = await shareItemKey(record, dk, bob.public_key)
        const bobAccount = await unlockAccount(bob, fx.bob.master_password)
        const ik = await openSharedItemKey(wrapped, bobAccount.privateKey!)
        assert.deepEqual(await decryptElementWithItemKey(record, ik), expected)
        // La clé d'élément ne déchiffre pas un autre élément du même coffre.
        const other: ElementRecord = { ...await encryptNewElement(expected, dk), type: 'login' }
        await assert.rejects(decryptElementWithItemKey(other, ik))
    })

    it('après rotation, l’ancienne clé d’élément ne sert plus à rien', async () => {
        const dk = await aliceVaultKey()
        const record: ElementRecord = { ...await encryptNewElement(expected, dk), type: 'login' }
        const bobAccount = await unlockAccount(bob, fx.bob.master_password)
        const oldIk = await openSharedItemKey(await shareItemKey(record, dk, bob.public_key), bobAccount.privateKey!)

        const rotated = await rotateItemKey(record, dk, [{ id: 2, public_key: bob.public_key }])
        const next: ElementRecord = { ...record, ...rotated }
        await assert.rejects(decryptElementWithItemKey(next, oldIk))
        assert.deepEqual(await decryptElement(next, dk), expected)
        const newIk = await openSharedItemKey(rotated.recipients[0].item_key_encrypted, bobAccount.privateKey!)
        assert.deepEqual(await decryptElementWithItemKey(next, newIk), expected)
    })
})

describe('Création de compte et changement de master password', () => {
    it('crée un compte entièrement dans le navigateur, puis le déverrouille', async () => {
        const created = await createAccount('un master password tout neuf')
        assert.equal(created.session.kek.extractable, false)
        const material: AccountKeyMaterial = created.keys
        const account = await unlockAccount(material, 'un master password tout neuf')
        assert.equal(account.authToken, created.authToken)
        const dk = await openOwnVaultKey(created.firstVaultKey, account.kek)
        const record: ElementRecord = { ...await encryptNewElement(expected, dk), type: 'login' }
        assert.deepEqual(await decryptElement(record, dk), expected)
        assert.ok(!JSON.stringify(created.keys).includes('tout neuf'))
    })

    it('change le master password et fait tourner la KEK', async () => {
        const before = await unlockAccount(alice, fx.alice.master_password)
        const result = await changeMasterPassword(alice, fx.alice.master_password, 'nouveau master password', [
            { id: fx.coffre.id, data_key_encrypted: fx.coffre.data_key_encrypted },
        ])
        assert.equal(result.currentAuthToken, before.authToken)
        assert.notEqual(result.newAuthToken, before.authToken)

        const material: AccountKeyMaterial = { ...result.keys, public_key: alice.public_key }
        await assert.rejects(unlockAccount(material, fx.alice.master_password), WrongMasterPasswordError)
        const after = await unlockAccount(material, 'nouveau master password')
        const dk = await openOwnVaultKey(result.vaults[0].data_key_encrypted, after.kek)
        assert.deepEqual(await decryptElement(v1Element, dk), expected)
        // L'ancienne KEK (sauvegarde + ancien master password) n'ouvre pas la nouvelle clé de coffre.
        await assert.rejects(openOwnVaultKey(result.vaults[0].data_key_encrypted, before.kek))
        // La clé privée est conservée : les partages reçus restent lisibles.
        assert.ok(after.privateKey)
    })
})

describe('KeyStore (IndexedDB)', () => {
    it('conserve, expire et efface les clés', async () => {
        let now = 1_000_000
        const store = new KeyStore(indexedDB, () => now)
        const account = await unlockAccount(alice, fx.alice.master_password)
        await store.save(5, account, 60_000)

        const loaded = await store.load(5)
        assert.ok(loaded)
        const dk = await openOwnVaultKey(fx.coffre.data_key_encrypted, loaded.kek)
        assert.deepEqual(await decryptElement(v1Element, dk), expected)

        assert.equal(await store.load(6), null, 'un autre utilisateur ne récupère rien')
        assert.equal(await store.load(5), null, 'et l’enregistrement a été effacé')

        await store.save(5, account, 60_000)
        now += 30_000
        assert.equal(await store.touch(5, 60_000), true)
        now += 45_000
        assert.ok(await store.load(5), 'l’activité a prolongé l’échéance')
        now += 61_000
        assert.equal(await store.load(5), null, 'verrouillé après inactivité')
    })

    it('une prolongation concurrente ne ressuscite pas un coffre verrouillé', async () => {
        const store = new KeyStore(indexedDB)
        const account = await unlockAccount(alice, fx.alice.master_password)
        await store.save(7, account, 60_000)
        // Le clic sur « Déconnexion » déclenche aussi une prolongation : les deux se croisent.
        await Promise.all([store.touch(7, 60_000), store.clear(), store.touch(7, 60_000)])
        assert.equal(await store.load(7), null)
    })

    it('refuse de conserver une clé exportable', async () => {
        const store = new KeyStore(indexedDB)
        const kek = await crypto.subtle.generateKey({ name: 'AES-GCM', length: 256 }, true, ['encrypt'])
        await assert.rejects(store.save(1, { kek, privateKey: null }))
    })
})
