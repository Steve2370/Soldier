/**
 * Partage par élément : la clé de chaque élément choisi est chiffrée ici avec la
 * clé publique de chaque destinataire. Le serveur ne reçoit que ces enveloppes.
 */
import { showToast } from '../toast'
import { Vault, type VaultItem } from '../vault/store'
import { del, HttpError, post } from '../vault/http'
import { shareItemKey } from '../zk/vault'
import { toHex, utf8 } from '../zk/encoding'
import { confirmDanger } from './dialog'

interface Recipient {
    id: number
    name: string
    email: string
    public_key: string
    empreinte?: string
}

interface PageData {
    coffres: { id: number; nom: string }[]
    envoyes: { id: number; element_id: number; destinataire: string; permission: string }[]
    recus: { element_id: number; proprietaire: string; permission: string }[]
}

/** Empreinte courte de la clé publique, pour la vérifier avec le destinataire hors du site. */
export async function fingerprint(publicKeyPem: string): Promise<string> {
    const digest = new Uint8Array(await crypto.subtle.digest('SHA-256', utf8(publicKeyPem.trim())))
    return (toHex(digest.slice(0, 10)).match(/.{4}/g) ?? []).join(' ').toUpperCase()
}

export function partage(data: PageData) {
    let vault: Vault | null = null

    return {
        coffres: data.coffres,
        envoyes: data.envoyes,
        recus: data.recus,
        showFormulaire: false,
        chargement: true,
        busy: false,
        erreur: '' as string,
        coffreId: data.coffres.length === 1 ? String(data.coffres[0].id) : '',
        selection: [] as number[],
        modePartage: '0',
        email: '',
        permission: 'lecture',
        destinataires: [] as Recipient[],
        items: [] as VaultItem[],

        async init(): Promise<void> {
            try {
                vault = await Vault.open()
                this.items = vault.items
            } finally {
                this.chargement = false
            }
        },

        libelle(item: VaultItem): string {
            return item.content?.label ?? '⚠ illisible'
        },

        elementsDu(coffreId: number | string): VaultItem[] {
            return this.items.filter(i => i.coffreId === Number(coffreId) && i.source === 'proprietaire' && !i.supprimeLe && i.content)
        },

        nomElement(id: number): string {
            const item = this.items.find(i => i.id === id)
            return this.chargement ? '…' : item?.content?.label ?? 'Élément #' + id
        },

        async envoyer(): Promise<void> {
            if (this.busy || !vault) return
            this.erreur = ''
            const coffreId = Number(this.coffreId)
            const elements = this.selection.map(id => vault!.find(id)).filter((i): i is VaultItem => !!i && i.coffreId === coffreId)
            if (!coffreId || elements.length === 0) {
                this.erreur = 'Sélectionnez au moins un élément à partager.'
                return
            }
            const family = this.modePartage === '1'
            this.busy = true
            try {
                // Les anciens éléments doivent d'abord avoir une clé propre.
                if (elements.some(e => e.version !== 2)) await vault.migrateLegacy()

                const res = await post<{ destinataires: Recipient[] }>('/partage/destinataires', {
                    partage_groupe: family, email: family ? undefined : this.email, coffre_id: coffreId,
                })
                this.destinataires = await Promise.all(res.destinataires.map(async d => ({ ...d, empreinte: await fingerprint(d.public_key) })))

                const vaultKey = vault.vaultKey(coffreId)
                const destinataires = []
                for (const recipient of res.destinataires) {
                    const cles: Record<string, string> = {}
                    for (const element of elements) {
                        cles[String(element.id)] = await shareItemKey(element.record, vaultKey, recipient.public_key)
                    }
                    destinataires.push({ id: recipient.id, cles })
                }
                const sent = await post<{ redirect: string }>('/partage', {
                    coffre_id: coffreId,
                    partage_groupe: family,
                    email: family ? undefined : this.email,
                    permission: this.permission,
                    element_ids: elements.map(e => e.id),
                    destinataires,
                })
                window.location.assign(sent.redirect)
            } catch (error) {
                this.busy = false
                this.erreur = error instanceof HttpError ? error.firstMessage('Partage impossible. Réessayez.') : 'Chiffrement impossible dans ce navigateur.'
            }
        },

        async revoquer(p: { id: number; element_id: number; destinataire: string }): Promise<void> {
            if (!await confirmDanger('Révoquer l’accès', `${p.destinataire} n’aura plus accès à « ${this.nomElement(p.element_id)} ».`, 'Révoquer')) return
            try {
                await del(`/partage/elements/${p.id}`)
                this.envoyes = this.envoyes.filter(e => e.id !== p.id)
                showToast('warning', 'Accès révoqué', `${p.destinataire} n'a plus accès à cet élément.`)
            } catch {
                showToast('error', 'Erreur', 'Révocation impossible.')
            }
        },
    }
}

