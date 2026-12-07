/**
 * Clés de compte : création, déverrouillage et changement de master password,
 * entièrement dans le navigateur. Le master password et la clé maîtresse ne
 * quittent jamais cette couche.
 */
import { decryptV1, encryptV1, generateAesKey, importAesKey, parseEnvelopeV1, unwrapKeyV1, wrapKeyV1, type EnvelopeV1 } from './aes'
import { DEFAULT_KDF_PARAMS, deriveMasterKeyBytes, newSaltHex, validateKdfParams, type KdfParams } from './argon2'
import { CryptoFormatError, fromUtf8, toBase64, utf8, wipe } from './encoding'
import { generateKeyPairPem, importPrivateKeyPem } from './rsa'

export const VERIFIER_TEXT = 'soldier-password-manager-verificateur-v1'
const AUTH_INFO = 'soldier/v2/auth'

/** Données de cles_user telles que le serveur les renvoie (objets ou JSON). */
export interface AccountKeyMaterial {
    kdf_salt: string
    kdf_params: unknown
    encrypted_kek: EnvelopeV1 | string
    encrypted_private_key: EnvelopeV1 | string | null
    public_key: string
    verification_master_key: EnvelopeV1 | string
}

/** Ce que le client envoie au serveur : uniquement des données chiffrées ou publiques. */
export interface AccountKeyUpload {
    kdf_salt: string
    kdf_algorithme: 'argon2id'
    kdf_params: KdfParams
    encrypted_kek: EnvelopeV1
    encrypted_private_key: EnvelopeV1
    public_key: string
    verification_master_key: EnvelopeV1
}

export interface UnlockedAccount {
    /** KEK non exportable : déchiffre les clés de coffre, ne peut pas être relue. */
    kek: CryptoKey
    /** Clé privée RSA non exportable : ouvre les partages reçus. */
    privateKey: CryptoKey | null
    /** Jeton dérivé de la clé maîtresse, prouvé au serveur pour les opérations sensibles. */
    authToken: string
}

export class WrongMasterPasswordError extends Error {
    constructor() {
        super('Master password incorrect.')
        this.name = 'WrongMasterPasswordError'
    }
}

async function masterKeyFrom(bytes: Uint8Array<ArrayBuffer>): Promise<CryptoKey> {
    return importAesKey(bytes, false, ['encrypt', 'decrypt', 'wrapKey', 'unwrapKey'])
}


/** HKDF-SHA256(clé maîtresse, info « soldier/v2/auth ») en base64. */
export async function deriveAuthToken(masterKeyBytes: Uint8Array<ArrayBuffer>): Promise<string> {
    const ikm = await crypto.subtle.importKey('raw', masterKeyBytes, 'HKDF', false, ['deriveBits'])
    const bits = await crypto.subtle.deriveBits(
        { name: 'HKDF', hash: 'SHA-256', salt: new Uint8Array(0), info: utf8(AUTH_INFO) }, ikm, 256)
    return toBase64(new Uint8Array(bits))
}

async function verify(masterKey: CryptoKey, verification: EnvelopeV1 | string): Promise<void> {
    let text: string
    try {
        text = fromUtf8(await decryptV1(parseEnvelopeV1(verification), masterKey))
    } catch {
        throw new WrongMasterPasswordError()
    }
    if (text !== VERIFIER_TEXT) throw new WrongMasterPasswordError()
}

async function openPrivateKey(material: AccountKeyMaterial, kek: CryptoKey): Promise<CryptoKey | null> {
    if (!material.encrypted_private_key) return null
    const pem = await decryptV1(parseEnvelopeV1(material.encrypted_private_key), kek)
    try {
        return await importPrivateKeyPem(fromUtf8(pem))
    } finally {
        wipe(pem)
    }
}

/** Clé maîtresse (non exportable) et jeton d'autorisation, dérivés une seule fois. */
export interface MasterSecrets {
    masterKey: CryptoKey
    authToken: string
}

/**
 * Étape 1 du déverrouillage : seuls le sel et les paramètres sont nécessaires.
 * Le jeton sert à prouver au serveur la connaissance du master password ; le
 * serveur ne remet les clés chiffrées qu'après cette preuve.
 */
export async function deriveMasterSecrets(kdfSalt: string, kdfParams: unknown, masterPassword: string): Promise<MasterSecrets> {
    const mkBytes = await deriveMasterKeyBytes(masterPassword, kdfSalt, kdfParams)
    try {
        return { masterKey: await masterKeyFrom(mkBytes), authToken: await deriveAuthToken(mkBytes) }
    } finally {
        wipe(mkBytes)
    }
}

/** Étape 2 : vérifie le master password localement et ouvre KEK et clé privée. */
export async function openAccount(material: AccountKeyMaterial, secrets: MasterSecrets): Promise<UnlockedAccount> {
    await verify(secrets.masterKey, material.verification_master_key)
    const kek = await unwrapKeyV1(parseEnvelopeV1(material.encrypted_kek), secrets.masterKey, false)
    const privateKey = await openPrivateKey(material, kek)
    return { kek, privateKey, authToken: secrets.authToken }
}

export async function unlockAccount(material: AccountKeyMaterial, masterPassword: string): Promise<UnlockedAccount> {
    return openAccount(material, await deriveMasterSecrets(material.kdf_salt, material.kdf_params, masterPassword))
}

/** Matériel complet d'un nouveau compte, plus la clé chiffrée de son premier coffre. */
export async function createAccount(masterPassword: string): Promise<{
    keys: AccountKeyUpload
    firstVaultKey: EnvelopeV1
    authToken: string
    session: UnlockedAccount
}> {
    const kdf_salt = newSaltHex()
    const kdf_params = validateKdfParams(DEFAULT_KDF_PARAMS)
    const mkBytes = await deriveMasterKeyBytes(masterPassword, kdf_salt, kdf_params)
    try {
        const masterKey = await masterKeyFrom(mkBytes)
        const kek = await generateAesKey(true)
        const { publicKeyPem, privateKeyPem } = await generateKeyPairPem()
        const dataKey = await generateAesKey(true)

        const keys: AccountKeyUpload = {
            kdf_salt,
            kdf_algorithme: 'argon2id',
            kdf_params,
            encrypted_kek: await wrapKeyV1(kek, masterKey),
            encrypted_private_key: await encryptV1(utf8(privateKeyPem), kek),
            public_key: publicKeyPem,
            verification_master_key: await encryptV1(utf8(VERIFIER_TEXT), masterKey),
        }
        const firstVaultKey = await wrapKeyV1(dataKey, kek)
        const authToken = await deriveAuthToken(mkBytes)

        // La session garde des versions non exportables, relues depuis le matériel chiffré.
        const sessionKek = await unwrapKeyV1(keys.encrypted_kek, masterKey, false)
        const session: UnlockedAccount = { kek: sessionKek, privateKey: await importPrivateKeyPem(privateKeyPem), authToken }
        return { keys, firstVaultKey, authToken, session }
    } finally {
        wipe(mkBytes)
    }
}

export interface OwnedVaultKey {
    id: number
    data_key_encrypted: EnvelopeV1 | string
}

/**
 * Nouveau master password ET nouvelle KEK : la clé privée et les clés des coffres
 * possédés sont rechiffrées. Une sauvegarde ancienne ouverte avec l'ancien master
 * password ne donne donc plus accès aux données actuelles.
 */
export async function changeMasterPassword(
    material: AccountKeyMaterial,
    currentPassword: string,
    newPassword: string,
    ownedVaults: OwnedVaultKey[],
): Promise<{
    currentAuthToken: string
    keys: Omit<AccountKeyUpload, 'public_key' | 'kdf_algorithme'> & { kdf_algorithme: 'argon2id' }
    vaults: { id: number; data_key_encrypted: EnvelopeV1 }[]
    newAuthToken: string
    session: UnlockedAccount
}> {
    const current = await unlockAccount(material, currentPassword)
    if (!material.encrypted_private_key) throw new CryptoFormatError('Clé privée du compte absente.')
    const privateKeyPem = await decryptV1(parseEnvelopeV1(material.encrypted_private_key), current.kek)

    const kdf_salt = newSaltHex()
    const kdf_params = validateKdfParams(DEFAULT_KDF_PARAMS)
    const mkBytes = await deriveMasterKeyBytes(newPassword, kdf_salt, kdf_params)
    try {
        const masterKey = await masterKeyFrom(mkBytes)
        const newKek = await generateAesKey(true)
        const vaults = []
        for (const vault of ownedVaults) {
            const dataKey = await unwrapKeyV1(parseEnvelopeV1(vault.data_key_encrypted), current.kek, true)
            vaults.push({ id: vault.id, data_key_encrypted: await wrapKeyV1(dataKey, newKek) })
        }
        const encrypted_kek = await wrapKeyV1(newKek, masterKey)
        const keys = {
            kdf_salt,
            kdf_algorithme: 'argon2id' as const,
            kdf_params,
            encrypted_kek,
            encrypted_private_key: await encryptV1(privateKeyPem, newKek),
            verification_master_key: await encryptV1(utf8(VERIFIER_TEXT), masterKey),
        }
        const newAuthToken = await deriveAuthToken(mkBytes)
        const session: UnlockedAccount = {
            kek: await unwrapKeyV1(encrypted_kek, masterKey, false),
            privateKey: current.privateKey,
            authToken: newAuthToken,
        }
        return { currentAuthToken: current.authToken, keys, vaults, newAuthToken, session }
    } finally {
        wipe(mkBytes, privateKeyPem)
    }
}
