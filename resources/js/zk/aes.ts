/**
 * AES-256-GCM : enveloppes v1 (format serveur historique) et v2 (éléments, avec AAD).
 *
 * v1 : { ciphertext, iv, tag } en base64, sans données associées — format de
 *      cles_user et de coffres.data_key_encrypted, que l'extension lit aussi.
 * v2 : "2.<iv b64>.<ciphertext‖tag b64>", données associées obligatoires.
 */
import { concat, CryptoFormatError, fromBase64, fromUtf8, randomBytes, toBase64, utf8 } from './encoding'

export const IV_BYTES = 12
export const TAG_BYTES = 16
export const KEY_BYTES = 32

export interface EnvelopeV1 {
    ciphertext: string
    iv: string
    tag: string
}

export type KeyUsageSet = KeyUsage[]

export const SECRET_KEY_USAGES: KeyUsageSet = ['encrypt', 'decrypt', 'wrapKey', 'unwrapKey']

export function isEnvelopeV1(value: unknown): value is EnvelopeV1 {
    const v = value as EnvelopeV1
    return !!v && typeof v === 'object' && typeof v.ciphertext === 'string'
        && typeof v.iv === 'string' && typeof v.tag === 'string'
}

/** Accepte l'objet ou sa forme JSON (colonnes texte). */
export function parseEnvelopeV1(value: unknown): EnvelopeV1 {
    const parsed = typeof value === 'string' ? safeJson(value) : value
    if (!isEnvelopeV1(parsed)) throw new CryptoFormatError('Enveloppe v1 invalide.')
    return parsed
}

function safeJson(value: string): unknown {
    try {
        return JSON.parse(value)
    } catch {
        throw new CryptoFormatError('Enveloppe v1 illisible.')
    }
}

/** Sépare une enveloppe v1 en IV et ciphertext‖tag, la forme qu'attend WebCrypto. */
function splitV1(envelope: EnvelopeV1): { iv: Uint8Array<ArrayBuffer>; data: Uint8Array<ArrayBuffer> } {
    const iv = fromBase64(envelope.iv)
    const tag = fromBase64(envelope.tag)
    if (iv.length !== IV_BYTES || tag.length !== TAG_BYTES) throw new CryptoFormatError('IV ou tag de taille inattendue.')
    return { iv, data: concat(fromBase64(envelope.ciphertext), tag) }
}

function joinV1(iv: Uint8Array, sealed: Uint8Array): EnvelopeV1 {
    return {
        ciphertext: toBase64(sealed.subarray(0, sealed.length - TAG_BYTES)),
        iv: toBase64(iv),
        tag: toBase64(sealed.subarray(sealed.length - TAG_BYTES)),
    }
}

export async function importAesKey(raw: Uint8Array<ArrayBuffer>, extractable = false, usages: KeyUsageSet = SECRET_KEY_USAGES): Promise<CryptoKey> {
    if (raw.length !== KEY_BYTES) throw new CryptoFormatError('Clé AES-256 de taille inattendue.')
    return crypto.subtle.importKey('raw', raw, { name: 'AES-GCM' }, extractable, usages)
}

export function generateAesKey(extractable = true): Promise<CryptoKey> {
    return crypto.subtle.generateKey({ name: 'AES-GCM', length: 256 }, extractable, SECRET_KEY_USAGES)
}

// ── v1 ──────────────────────────────────────────────────────────────────

export async function decryptV1(envelope: EnvelopeV1, key: CryptoKey): Promise<Uint8Array<ArrayBuffer>> {
    const { iv, data } = splitV1(envelope)
    return new Uint8Array(await crypto.subtle.decrypt({ name: 'AES-GCM', iv, tagLength: 128 }, key, data))
}

export async function encryptV1(plaintext: Uint8Array<ArrayBuffer>, key: CryptoKey): Promise<EnvelopeV1> {
    const iv = randomBytes(IV_BYTES)
    const sealed = new Uint8Array(await crypto.subtle.encrypt({ name: 'AES-GCM', iv, tagLength: 128 }, key, plaintext))
    return joinV1(iv, sealed)
}

/** Déchiffre une clé AES-256 enveloppée en v1 sans jamais exposer ses octets au JavaScript. */
export async function unwrapKeyV1(envelope: EnvelopeV1, wrappingKey: CryptoKey, extractable = false): Promise<CryptoKey> {
    const { iv, data } = splitV1(envelope)
    return crypto.subtle.unwrapKey('raw', data, wrappingKey, { name: 'AES-GCM', iv, tagLength: 128 },
        { name: 'AES-GCM' }, extractable, SECRET_KEY_USAGES)
}

export async function wrapKeyV1(key: CryptoKey, wrappingKey: CryptoKey): Promise<EnvelopeV1> {
    const iv = randomBytes(IV_BYTES)
    const sealed = new Uint8Array(await crypto.subtle.wrapKey('raw', key, wrappingKey, { name: 'AES-GCM', iv, tagLength: 128 }))
    return joinV1(iv, sealed)
}

// ── v2 ──────────────────────────────────────────────────────────────────

const V2_PATTERN = /^2\.([A-Za-z0-9+/]+={0,2})\.([A-Za-z0-9+/]+={0,2})$/

function parseV2(envelope: string): { iv: Uint8Array<ArrayBuffer>; data: Uint8Array<ArrayBuffer> } {
    const match = typeof envelope === 'string' ? V2_PATTERN.exec(envelope) : null
    if (!match) throw new CryptoFormatError('Enveloppe v2 invalide.')
    const iv = fromBase64(match[1])
    const data = fromBase64(match[2])
    if (iv.length !== IV_BYTES || data.length < TAG_BYTES) throw new CryptoFormatError('Enveloppe v2 de taille inattendue.')
    return { iv, data }
}

function formatV2(iv: Uint8Array, sealed: Uint8Array): string {
    return `2.${toBase64(iv)}.${toBase64(sealed)}`
}

export function isEnvelopeV2(value: unknown): value is string {
    return typeof value === 'string' && V2_PATTERN.test(value)
}

function params(iv: Uint8Array<ArrayBuffer>, aad: string): AesGcmParams {
    if (!aad) throw new CryptoFormatError('Données associées obligatoires en v2.')
    return { name: 'AES-GCM', iv, additionalData: utf8(aad), tagLength: 128 }
}

export async function encryptV2(plaintext: Uint8Array<ArrayBuffer>, key: CryptoKey, aad: string): Promise<string> {
    const iv = randomBytes(IV_BYTES)
    return formatV2(iv, new Uint8Array(await crypto.subtle.encrypt(params(iv, aad), key, plaintext)))
}

export async function decryptV2(envelope: string, key: CryptoKey, aad: string): Promise<Uint8Array<ArrayBuffer>> {
    const { iv, data } = parseV2(envelope)
    return new Uint8Array(await crypto.subtle.decrypt(params(iv, aad), key, data))
}

export async function encryptJsonV2(value: unknown, key: CryptoKey, aad: string): Promise<string> {
    return encryptV2(utf8(JSON.stringify(value)), key, aad)
}

export async function decryptJsonV2<T>(envelope: string, key: CryptoKey, aad: string): Promise<T> {
    const bytes = await decryptV2(envelope, key, aad)
    try {
        return JSON.parse(fromUtf8(bytes)) as T
    } finally {
        bytes.fill(0)
    }
}

export async function wrapKeyV2(key: CryptoKey, wrappingKey: CryptoKey, aad: string): Promise<string> {
    const iv = randomBytes(IV_BYTES)
    return formatV2(iv, new Uint8Array(await crypto.subtle.wrapKey('raw', key, wrappingKey, params(iv, aad))))
}

export async function unwrapKeyV2(envelope: string, wrappingKey: CryptoKey, aad: string, extractable = false): Promise<CryptoKey> {
    const { iv, data } = parseV2(envelope)
    return crypto.subtle.unwrapKey('raw', data, wrappingKey, params(iv, aad), { name: 'AES-GCM' }, extractable, SECRET_KEY_USAGES)
}
