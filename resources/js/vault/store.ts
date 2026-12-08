/**
 * Coffre déchiffré dans le navigateur.
 *
 * Le serveur renvoie tout chiffré (/coffre/donnees) ; ce module ouvre les clés de
 * coffre (KEK ou clé privée RSA), puis chaque élément (v1 : clé du coffre ; v2 :
 * clé propre enveloppée par la clé du coffre ; partage par élément : clé propre
 * chiffrée pour nous). Toute écriture est chiffrée ici avant l'envoi.
 */
import type { EnvelopeV1 } from '../zk/aes'
import type { UnlockedKeys } from '../zk/keystore'
import {
    decryptElement, decryptElementWithItemKey, encryptNewElement, encryptUpdatedContent, migrateElementToV2,
    openItemKey, openOwnVaultKey, openSharedItemKey, openSharedVaultKey,
    type ElementContent, type ElementRecord, type EncryptedElementV2,
} from '../zk/vault'
import { del, get, patch, post, put } from './http'
import { requireKeys } from './session'

export interface SnapshotVault {
    id: number
    nom: string
    proprietaire: boolean
    proprietaire_nom?: string | null
    famille: boolean
    permission: 'lecture' | 'ecriture'
    rotation_requise?: boolean
    data_key_type: 'kek' | 'rsa'
    data_key_encrypted: EnvelopeV1 | string
    element_ids?: number[] | null
}

export interface SnapshotElement extends ElementRecord {
    id: number
    coffre_id: number
    type: string
    favori: boolean
    supprime_le: string | null
    created_at: string | null
    updated_at: string | null
}

export interface SnapshotItemShare {
    id: number
    element: SnapshotElement
    item_key_encrypted: string
    permission: 'lecture' | 'ecriture'
    proprietaire_nom: string | null
}

export interface Snapshot {
    user_id: number
    coffres: SnapshotVault[]
    elements: SnapshotElement[]
    partages_elements: SnapshotItemShare[]
}

export type ItemSource = 'proprietaire' | 'coffre-partage' | 'element-partage'

export interface VaultItem {
    id: number
    coffreId: number
    coffreNom: string
    type: string
    favori: boolean
    version: 1 | 2
    /** null si le déchiffrement a échoué (donnée altérée) */
    content: ElementContent | null
    source: ItemSource
    permission: 'lecture' | 'ecriture'
    famille: boolean
    proprietaireNom: string | null
    supprimeLe: string | null
    updatedAt: string | null
    partageId: number | null
    record: SnapshotElement
    /** clé d'élément reçue par partage individuel */
    sharedItemKey?: string
}

export class Vault {
    readonly items: VaultItem[] = []
    readonly vaults = new Map<number, SnapshotVault>()
    private readonly vaultKeys = new Map<number, CryptoKey>()
    corrupted = 0

    private constructor(readonly keys: UnlockedKeys, readonly userId: number) {}

    /** Charge et déchiffre tout ce que l'utilisateur peut lire. */
    static async open(options: { migrate?: boolean } = {}): Promise<Vault> {
        const keys = await requireKeys()
        const snapshot = await get<Snapshot>('/coffre/donnees')
        const vault = new Vault(keys, snapshot.user_id)
        await vault.load(snapshot)
        if (options.migrate !== false) {
            // Mise à niveau silencieuse : nom et URL des anciens éléments quittent le clair.
            vault.migrateLegacy().catch(() => undefined)
        }
        return vault
    }

    private async load(snapshot: Snapshot): Promise<void> {
        for (const v of snapshot.coffres) {
            this.vaults.set(v.id, v)
            try {
                const key = v.data_key_type === 'kek'
                    ? await openOwnVaultKey(v.data_key_encrypted, this.keys.kek)
                    : this.keys.privateKey ? await openSharedVaultKey(String(v.data_key_encrypted), this.keys.privateKey) : null
                if (key) this.vaultKeys.set(v.id, key)
            } catch {
                this.corrupted++
            }
        }

        const seen = new Set<number>()
        const tasks: Promise<VaultItem>[] = []
        for (const record of snapshot.elements) {
            const meta = this.vaults.get(record.coffre_id)
            if (!meta || seen.has(record.id)) continue
            seen.add(record.id)
            tasks.push(this.decryptVaultItem(record, meta))
        }
        for (const share of snapshot.partages_elements) {
            if (seen.has(share.element.id)) continue
            seen.add(share.element.id)
            tasks.push(this.decryptSharedItem(share))
        }
        this.items.push(...await Promise.all(tasks))
        this.corrupted += this.items.filter(i => i.content === null).length
    }

    private base(record: SnapshotElement): Omit<VaultItem, 'content' | 'source' | 'permission' | 'famille' | 'proprietaireNom' | 'coffreNom' | 'partageId'> {
        return {
            id: record.id,
            coffreId: record.coffre_id,
            type: record.type,
            favori: !!record.favori,
            version: Number(record.version_schema) === 2 ? 2 : 1,
            supprimeLe: record.supprime_le ?? null,
            updatedAt: record.updated_at ?? null,
            record,
        }
    }

    private async decryptVaultItem(record: SnapshotElement, meta: SnapshotVault): Promise<VaultItem> {
        const key = this.vaultKeys.get(meta.id)
        let content: ElementContent | null = null
        try {
            if (key) content = await decryptElement(record, key)
        } catch {
            content = null
        }
        return {
            ...this.base(record),
            content,
            source: meta.proprietaire ? 'proprietaire' : 'coffre-partage',
            permission: meta.proprietaire ? 'ecriture' : meta.permission,
            famille: meta.famille,
            proprietaireNom: meta.proprietaire ? null : meta.proprietaire_nom ?? null,
            coffreNom: meta.nom,
            partageId: null,
        }
    }

    private async decryptSharedItem(share: SnapshotItemShare): Promise<VaultItem> {
        let content: ElementContent | null = null
        try {
            if (this.keys.privateKey) {
                content = await decryptElementWithItemKey(share.element, await openSharedItemKey(share.item_key_encrypted, this.keys.privateKey))
            }
        } catch {
            content = null
        }
        return {
            ...this.base(share.element),
            content,
            source: 'element-partage',
            permission: share.permission,
            famille: false,
            proprietaireNom: share.proprietaire_nom,
            coffreNom: 'Partagé avec moi',
            partageId: share.id,
            sharedItemKey: share.item_key_encrypted,
        }
    }

    // ── Lecture ─────────────────────────────────────────────────────────

    find(id: number): VaultItem | undefined {
        return this.items.find(i => i.id === id)
    }

    active(): VaultItem[] {
        return this.items.filter(i => !i.supprimeLe)
    }

    trashed(): VaultItem[] {
        return this.items.filter(i => i.supprimeLe && i.source === 'proprietaire')
    }

    vaultKey(coffreId: number): CryptoKey {
        const key = this.vaultKeys.get(coffreId)
        if (!key) throw new Error('Clé du coffre indisponible.')
        return key
    }

    /** Clé propre d'un élément v2 (extractible seulement pour la chiffrer vers un destinataire). */
    async itemKey(item: VaultItem, extractable = false): Promise<CryptoKey> {
        if (item.source === 'element-partage') {
            if (!item.sharedItemKey || !this.keys.privateKey) throw new Error('Clé de partage indisponible.')
            if (extractable) throw new Error('Un élément reçu ne peut pas être repartagé.')
            return openSharedItemKey(item.sharedItemKey, this.keys.privateKey)
        }
        return openItemKey(item.record, this.vaultKey(item.coffreId), extractable)
    }

    // ── Écriture ────────────────────────────────────────────────────────

    async create(coffreId: number, type: string, content: ElementContent, favori = false): Promise<{ id: number; famille: boolean }> {
        const encrypted = await encryptNewElement(content, this.vaultKey(coffreId))
        const res = await post<{ element: SnapshotElement; famille: boolean }>('/coffre/elements', {
            coffre_id: coffreId, type, favori, ...encrypted,
        })
        return { id: res.element.id, famille: res.famille }
    }

    async update(item: VaultItem, content: ElementContent): Promise<void> {
        if (item.version === 2) {
            const body = await encryptUpdatedContent(item.record, content, await this.itemKey(item))
            await put(`/coffre/elements/${item.id}`, body)
        } else {
            // Ancien élément : réécrit directement en v2 avec le nouveau contenu.
            await put(`/coffre/elements/${item.id}`, await encryptNewElement(content, this.vaultKey(item.coffreId)))
        }
    }

    async remove(item: VaultItem): Promise<void> {
        await del(`/services/${item.id}`)
    }

    async toggleFavorite(item: VaultItem): Promise<boolean> {
        const res = await patch<{ favori: boolean }>(`/services/${item.id}/favori`)
        item.favori = res.favori
        return res.favori
    }

    async restore(item: VaultItem): Promise<void> {
        await patch(`/corbeille/${item.id}/restaurer`)
        item.supprimeLe = null
    }

    /** v1 → v2 pour les coffres possédés : clé propre par élément, nom et URL chiffrés. */
    async migrateLegacy(): Promise<number> {
        const pending = this.items.filter(i => i.version === 1 && i.content !== null && i.source === 'proprietaire')
        let done = 0
        for (let start = 0; start < pending.length; start += 100) {
            const batch = pending.slice(start, start + 100)
            const encrypted: (EncryptedElementV2 & { id: number })[] = []
            for (const item of batch) {
                encrypted.push({ id: item.id, ...await migrateElementToV2(item.record, this.vaultKey(item.coffreId)) })
            }
            await post('/coffre/migration', { elements: encrypted })
            for (const e of encrypted) {
                const item = this.find(e.id)
                if (!item) continue
                Object.assign(item.record, {
                    uuid: e.uuid, version_schema: 2, item_key_encrypted: e.item_key_encrypted,
                    payload_encrypted: e.payload_encrypted, label: null, url: null, iv: null, auth_tag: null,
                })
                item.version = 2
            }
            done += batch.length
        }
        return done
    }
}
