/**
 * RSA-OAEP-SHA256 (MGF1-SHA256), compatible avec phpseclib côté serveur et avec
 * l'extension. Clé privée en PKCS#8 PEM, clé publique en SPKI PEM.
 */
import { CryptoFormatError, fromBase64, toBase64 } from './encoding'

const RSA_ALGORITHM: RsaHashedImportParams = { name: 'RSA-OAEP', hash: 'SHA-256' }
export const RSA_BITS = 4096

function pemBody(pem: string, label: 'PRIVATE KEY' | 'PUBLIC KEY'): Uint8Array<ArrayBuffer> {
    const pattern = new RegExp(`-----BEGIN ${label}-----([A-Za-z0-9+/=\\s]+)-----END ${label}-----`)
    const match = typeof pem === 'string' ? pattern.exec(pem) : null
    if (!match) throw new CryptoFormatError(`Clé ${label === 'PUBLIC KEY' ? 'publique' : 'privée'} PEM invalide.`)
    return fromBase64(match[1].replace(/\s+/g, ''))
}

function toPem(der: ArrayBuffer, label: 'PRIVATE KEY' | 'PUBLIC KEY'): string {
    const body = toBase64(new Uint8Array(der)).replace(/(.{64})/g, '$1\r\n').replace(/\r\n$/, '')
    return `-----BEGIN ${label}-----\r\n${body}\r\n-----END ${label}-----`
}

/** Clé privée non exportable : elle peut déchiffrer, jamais être relue. */
export function importPrivateKeyPem(pem: string): Promise<CryptoKey> {
    return crypto.subtle.importKey('pkcs8', pemBody(pem, 'PRIVATE KEY'), RSA_ALGORITHM, false, ['decrypt', 'unwrapKey'])
}

export function importPublicKeyPem(pem: string): Promise<CryptoKey> {
    return crypto.subtle.importKey('spki', pemBody(pem, 'PUBLIC KEY'), RSA_ALGORITHM, true, ['encrypt', 'wrapKey'])
}

export async function generateKeyPairPem(): Promise<{ publicKeyPem: string; privateKeyPem: string }> {
    const pair = await crypto.subtle.generateKey(
        { name: 'RSA-OAEP', modulusLength: RSA_BITS, publicExponent: new Uint8Array([1, 0, 1]), hash: 'SHA-256' },
        true,
        ['encrypt', 'decrypt', 'wrapKey', 'unwrapKey'],
    )
    const [spki, pkcs8] = await Promise.all([
        crypto.subtle.exportKey('spki', pair.publicKey),
        crypto.subtle.exportKey('pkcs8', pair.privateKey),
    ])
    return { publicKeyPem: toPem(spki, 'PUBLIC KEY'), privateKeyPem: toPem(pkcs8, 'PRIVATE KEY') }
}

/** Chiffre une clé AES (exportable) pour un destinataire. Sortie : base64, comme phpseclib. */
export async function wrapForRecipient(key: CryptoKey, recipientPublicKeyPem: string): Promise<string> {
    const publicKey = await importPublicKeyPem(recipientPublicKeyPem)
    return toBase64(new Uint8Array(await crypto.subtle.wrapKey('raw', key, publicKey, { name: 'RSA-OAEP' })))
}

/** Déchiffre une clé AES reçue en partage, sans exposer ses octets au JavaScript. */
export function unwrapFromSender(wrappedBase64: string, privateKey: CryptoKey, extractable = false): Promise<CryptoKey> {
    return crypto.subtle.unwrapKey('raw', fromBase64(wrappedBase64), privateKey, { name: 'RSA-OAEP' },
        { name: 'AES-GCM' }, extractable, ['encrypt', 'decrypt', 'wrapKey', 'unwrapKey'])
}
