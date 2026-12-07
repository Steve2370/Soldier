/**
 * Conversions binaires partagées par toute la bibliothèque zero-knowledge.
 * Toutes les fonctions renvoient des Uint8Array adossés à un ArrayBuffer neuf,
 * directement acceptés par WebCrypto.
 */

const encoder = new TextEncoder()
const decoder = new TextDecoder('utf-8', { fatal: true })

export function utf8(text: string): Uint8Array<ArrayBuffer> {
    return copy(encoder.encode(text))
}

export function fromUtf8(bytes: Uint8Array): string {
    return decoder.decode(bytes)
}

export function toBase64(bytes: Uint8Array): string {
    let binary = ''
    for (let i = 0; i < bytes.length; i += 0x8000) {
        binary += String.fromCharCode(...bytes.subarray(i, i + 0x8000))
    }
    return btoa(binary)
}

export function fromBase64(value: string): Uint8Array<ArrayBuffer> {
    if (typeof value !== 'string' || !/^[A-Za-z0-9+/]*={0,2}$/.test(value) || value.length % 4 !== 0) {
        throw new CryptoFormatError('Encodage base64 invalide.')
    }
    const binary = atob(value)
    const out = new Uint8Array(binary.length)
    for (let i = 0; i < binary.length; i++) out[i] = binary.charCodeAt(i)
    return out
}

export function fromHex(value: string): Uint8Array<ArrayBuffer> {
    if (typeof value !== 'string' || !/^(?:[0-9a-fA-F]{2})*$/.test(value)) {
        throw new CryptoFormatError('Encodage hexadécimal invalide.')
    }
    const out = new Uint8Array(value.length / 2)
    for (let i = 0; i < out.length; i++) out[i] = parseInt(value.substr(i * 2, 2), 16)
    return out
}

export function toHex(bytes: Uint8Array): string {
    return Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('')
}

export function concat(...parts: Uint8Array[]): Uint8Array<ArrayBuffer> {
    const out = new Uint8Array(parts.reduce((n, p) => n + p.length, 0))
    let offset = 0
    for (const part of parts) {
        out.set(part, offset)
        offset += part.length
    }
    return out
}

export function copy(bytes: Uint8Array): Uint8Array<ArrayBuffer> {
    const out = new Uint8Array(bytes.length)
    out.set(bytes)
    return out
}

export function randomBytes(length: number): Uint8Array<ArrayBuffer> {
    return crypto.getRandomValues(new Uint8Array(length))
}

/** Écrase un tampon sensible. JavaScript ne garantit rien de plus, mais cela réduit la fenêtre. */
export function wipe(...buffers: (Uint8Array | null | undefined)[]): void {
    for (const buffer of buffers) buffer?.fill(0)
}

/** Erreur de format : données corrompues ou falsifiées, jamais un mauvais mot de passe. */
export class CryptoFormatError extends Error {
    constructor(message: string) {
        super(message)
        this.name = 'CryptoFormatError'
    }
}
