/**
 * Dérivation de la clé maîtresse : Argon2id, identique à sodium_crypto_pwhash
 * (ALG_ARGON2ID13, parallélisme 1) utilisé jusqu'ici par le serveur.
 */
import { argon2id } from 'hash-wasm'
import { copy, CryptoFormatError, fromHex, randomBytes, toHex, utf8, wipe } from './encoding'

export interface KdfParams {
    algorithme: 'argon2id'
    version: '1.3'
    memoire: number
    iterations: number
    longueur: number
}

export const SALT_BYTES = 16

/** Paramètres des nouveaux comptes : les mêmes que le serveur (64 Mio, 4 passes). */
export const DEFAULT_KDF_PARAMS: KdfParams = Object.freeze({
    algorithme: 'argon2id',
    version: '1.3',
    memoire: 67_108_864,
    iterations: 4,
    longueur: 32,
}) as KdfParams

const MIN_MEMORY = 67_108_864 // SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE
const MAX_MEMORY = 268_435_456
const MIN_ITERATIONS = 2 // SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE
const MAX_ITERATIONS = 10

/** Mêmes bornes que Argon2CleDerivation::validerParametres() côté serveur. */
export function validateKdfParams(value: unknown): KdfParams {
    const p = value as KdfParams
    if (!p || typeof p !== 'object' || p.algorithme !== 'argon2id' || p.version !== '1.3'
        || Number(p.longueur) !== 32
        || !Number.isInteger(Number(p.memoire)) || Number(p.memoire) < MIN_MEMORY || Number(p.memoire) > MAX_MEMORY
        || Number(p.memoire) % 1024 !== 0
        || !Number.isInteger(Number(p.iterations)) || Number(p.iterations) < MIN_ITERATIONS || Number(p.iterations) > MAX_ITERATIONS) {
        throw new CryptoFormatError('Paramètres Argon2id non autorisés.')
    }
    return { algorithme: 'argon2id', version: '1.3', memoire: Number(p.memoire), iterations: Number(p.iterations), longueur: 32 }
}

export function newSaltHex(): string {
    return toHex(randomBytes(SALT_BYTES))
}

/** Renvoie les 32 octets de la clé maîtresse. L'appelant les efface après usage. */
export async function deriveMasterKeyBytes(masterPassword: string, saltHex: string, rawParams: unknown): Promise<Uint8Array<ArrayBuffer>> {
    const params = validateKdfParams(rawParams)
    const salt = fromHex(saltHex.trim())
    if (salt.length !== SALT_BYTES) throw new CryptoFormatError('Sel Argon2id invalide.')
    const password = utf8(masterPassword)
    try {
        const hash = await argon2id({
            password,
            salt,
            parallelism: 1,
            iterations: params.iterations,
            memorySize: params.memoire / 1024,
            hashLength: params.longueur,
            outputType: 'binary',
        })
        const out = copy(hash)
        wipe(hash)
        return out
    } finally {
        wipe(password)
    }
}
