/**
 * Clés de coffre (DK) et éléments.
 *
 * Élément v1 (historique) : contenu chiffré directement avec la DK, nom et URL en clair.
 * Élément v2 : clé d'élément IK propre, enveloppée par la DK ; nom, URL et contenu
 * chiffrés ensemble avec l'IK. L'AAD lie chaque enveloppe à l'uuid de l'élément.
 */
import {
    decryptJsonV2, decryptV1, encryptJsonV2, generateAesKey, parseEnvelopeV1, unwrapKeyV1, unwrapKeyV2, wrapKeyV1, wrapKeyV2,
    type EnvelopeV1,
} from './aes'
import { CryptoFormatError, fromUtf8, wipe } from './encoding'
import { unwrapFromSender, wrapForRecipient } from './rsa'

// ── Clés de coffre ──────────────────────────────────────────────────────

export function openOwnVaultKey(dataKeyEncrypted: EnvelopeV1 | string, kek: CryptoKey, extractable = false): Promise<CryptoKey> {
    return unwrapKeyV1(parseEnvelopeV1(dataKeyEncrypted), kek, extractable)
}

/** DK reçue par partage de coffre (Famille, ou partage v1 avant migration). */
export function openSharedVaultKey(wrappedBase64: string, privateKey: CryptoKey, extractable = false): Promise<CryptoKey> {
    return unwrapFromSender(wrappedBase64, privateKey, extractable)
}

export async function createVaultKey(kek: CryptoKey): Promise<{ dataKey: CryptoKey; data_key_encrypted: EnvelopeV1 }> {
    const dataKey = await generateAesKey(true)
    return { dataKey, data_key_encrypted: await wrapKeyV1(dataKey, kek) }
}

// ── Éléments ────────────────────────────────────────────────────────────

export interface ElementRecord {
    id?: number
    uuid?: string | null
    type: string
    version_schema: number
    label?: string | null
    url?: string | null
    payload_encrypted: string
    iv?: string | null
    auth_tag?: string | null
    item_key_encrypted?: string | null
}

export interface ElementContent {
    label: string
    url: string | null
    donnees: Record<string, unknown>
}

/** Champs chiffrés d'un élément v2, prêts à envoyer au serveur. */
export interface EncryptedElementV2 {
    uuid: string
    version_schema: 2
    item_key_encrypted: string
    payload_encrypted: string
}

const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/

export const itemKeyAad = (uuid: string) => `soldier/v2/item-key/${checkUuid(uuid)}`
export const itemPayloadAad = (uuid: string) => `soldier/v2/item/${checkUuid(uuid)}`

function checkUuid(uuid: unknown): string {
    if (typeof uuid !== 'string' || !UUID.test(uuid)) throw new CryptoFormatError('Identifiant d’élément invalide.')
    return uuid
}

function checkContent(value: unknown): ElementContent {
    const c = value as ElementContent & { v?: number }
    if (!c || typeof c !== 'object' || typeof c.label !== 'string'
        || (c.url !== null && typeof c.url !== 'string')
        || !c.donnees || typeof c.donnees !== 'object' || Array.isArray(c.donnees)) {
        throw new CryptoFormatError('Contenu d’élément invalide.')
    }
    return { label: c.label, url: c.url ?? null, donnees: c.donnees }
}

function isV2(record: ElementRecord): boolean {
    return Number(record.version_schema) === 2
}

/** Clé d'un élément v2. `extractable` seulement pour la rechiffrer vers un destinataire. */
export function openItemKey(record: ElementRecord, vaultKey: CryptoKey, extractable = false): Promise<CryptoKey> {
    if (!isV2(record) || !record.item_key_encrypted) throw new CryptoFormatError('Élément sans clé propre.')
    const uuid = checkUuid(record.uuid)
    return unwrapKeyV2(record.item_key_encrypted, vaultKey, itemKeyAad(uuid), extractable)
}

/** Clé d'élément reçue par partage individuel (RSA-OAEP). */
export function openSharedItemKey(wrappedBase64: string, privateKey: CryptoKey): Promise<CryptoKey> {
    return unwrapFromSender(wrappedBase64, privateKey, false)
}

async function decryptV1Element(record: ElementRecord, vaultKey: CryptoKey): Promise<ElementContent> {
    const bytes = await decryptV1(parseEnvelopeV1({
        ciphertext: record.payload_encrypted, iv: record.iv ?? '', tag: record.auth_tag ?? '',
    }), vaultKey)
    try {
        const donnees = JSON.parse(fromUtf8(bytes))
        return checkContent({ label: record.label ?? '', url: record.url ?? null, donnees })
    } finally {
        wipe(bytes)
    }
}

/** Déchiffre un élément de son coffre, v1 ou v2. */
export async function decryptElement(record: ElementRecord, vaultKey: CryptoKey): Promise<ElementContent> {
    if (!isV2(record)) return decryptV1Element(record, vaultKey)
    return decryptElementWithItemKey(record, await openItemKey(record, vaultKey))
}

/** Déchiffre un élément v2 avec sa clé propre (partage individuel). */
export async function decryptElementWithItemKey(record: ElementRecord, itemKey: CryptoKey): Promise<ElementContent> {
    if (!isV2(record)) throw new CryptoFormatError('Un partage par élément exige un élément v2.')
    const uuid = checkUuid(record.uuid)
    return checkContent(await decryptJsonV2(record.payload_encrypted, itemKey, itemPayloadAad(uuid)))
}

async function sealContent(content: ElementContent, itemKey: CryptoKey, uuid: string): Promise<string> {
    const clean = checkContent(content)
    return encryptJsonV2({ v: 2, label: clean.label, url: clean.url, donnees: clean.donnees }, itemKey, itemPayloadAad(uuid))
}

/** Nouvel élément v2 : uuid et clé propre générés ici. */
export async function encryptNewElement(content: ElementContent, vaultKey: CryptoKey, uuid: string = crypto.randomUUID()): Promise<EncryptedElementV2> {
    checkUuid(uuid)
    const itemKey = await generateAesKey(true)
    return {
        uuid,
        version_schema: 2,
        item_key_encrypted: await wrapKeyV2(itemKey, vaultKey, itemKeyAad(uuid)),
        payload_encrypted: await sealContent(content, itemKey, uuid),
    }
}

/** Modification d'un élément v2 : même clé, nouveau contenu (propriétaire ou destinataire en écriture). */
export async function encryptUpdatedContent(record: ElementRecord, content: ElementContent, itemKey: CryptoKey): Promise<{ payload_encrypted: string }> {
    return { payload_encrypted: await sealContent(content, itemKey, checkUuid(record.uuid)) }
}

/** Passage v1 → v2 : déchiffre avec la DK, rechiffre avec une clé propre. Nom et URL quittent le clair. */
export async function migrateElementToV2(record: ElementRecord, vaultKey: CryptoKey): Promise<EncryptedElementV2> {
    if (isV2(record)) throw new CryptoFormatError('Élément déjà en v2.')
    return encryptNewElement(await decryptV1Element(record, vaultKey), vaultKey)
}

/**
 * Nouvelle clé pour un élément (après révocation d'un partage) : contenu rechiffré,
 * clé enveloppée par la DK et rechiffrée pour chaque destinataire restant.
 */
export async function rotateItemKey(
    record: ElementRecord,
    vaultKey: CryptoKey,
    remainingRecipients: { id: number; public_key: string }[],
): Promise<{ item_key_encrypted: string; payload_encrypted: string; recipients: { id: number; item_key_encrypted: string }[] }> {
    const uuid = checkUuid(record.uuid)
    const content = await decryptElement(record, vaultKey)
    const itemKey = await generateAesKey(true)
    const recipients = []
    for (const recipient of remainingRecipients) {
        recipients.push({ id: recipient.id, item_key_encrypted: await wrapForRecipient(itemKey, recipient.public_key) })
    }
    return {
        item_key_encrypted: await wrapKeyV2(itemKey, vaultKey, itemKeyAad(uuid)),
        payload_encrypted: await sealContent(content, itemKey, uuid),
        recipients,
    }
}

/** Clé d'un élément chiffrée pour un destinataire de partage individuel. */
export async function shareItemKey(record: ElementRecord, vaultKey: CryptoKey, recipientPublicKeyPem: string): Promise<string> {
    return wrapForRecipient(await openItemKey(record, vaultKey, true), recipientPublicKeyPem)
}

/** DK d'un coffre chiffrée pour un membre de la Famille. */
export async function shareVaultKey(dataKeyEncrypted: EnvelopeV1 | string, kek: CryptoKey, recipientPublicKeyPem: string): Promise<string> {
    return wrapForRecipient(await openOwnVaultKey(dataKeyEncrypted, kek, true), recipientPublicKeyPem)
}
