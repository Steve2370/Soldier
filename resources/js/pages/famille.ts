/**
 * Groupe Famille : la clé du coffre familial naît dans le navigateur du
 * propriétaire et n'est chiffrée que pour les membres (RSA-OAEP).
 */
import { showToast } from '../toast'
import { Vault, type VaultItem } from '../vault/store'
import { HttpError, post } from '../vault/http'
import { createVaultKey, shareVaultKey } from '../zk/vault'
import { requireKeys } from '../vault/session'
import type { EnvelopeV1 } from '../zk/aes'
import { confirmDanger } from './dialog'

export function famille(options: { coffreId: number | null; proprietaire: boolean }) {
    let vault: Vault | null = null

    return {
        onglet: 'groupe',
        proprietaire: options.proprietaire,
        chargement: options.coffreId !== null,
        busy: false,
        erreur: '' as string,
        email: '',
        elements: [] as VaultItem[],

        async init(): Promise<void> {
            if (options.coffreId === null) return
            try {
                vault = await Vault.open({ migrate: false })
                this.elements = vault.active().filter(i => i.coffreId === options.coffreId)
            } finally {
                this.chargement = false
            }
        },

        async creerGroupe(): Promise<void> {
            if (this.busy) return
            this.busy = true
            this.erreur = ''
            try {
                const keys = await requireKeys()
                const { data_key_encrypted } = await createVaultKey(keys.kek)
                const res = await post<{ redirect: string }>('/famille/creer', { data_key_encrypted })
                window.location.assign(res.redirect)
            } catch (error) {
                this.busy = false
                this.erreur = error instanceof HttpError ? error.firstMessage() : 'Création impossible dans ce navigateur.'
            }
        },

        async inviter(): Promise<void> {
            if (this.busy || !this.email) return
            this.busy = true
            this.erreur = ''
            try {
                const keys = await requireKeys()
                const info = await post<{ destinataire: { public_key: string }; coffre: { data_key_encrypted: EnvelopeV1 } }>(
                    '/famille/destinataire', { email: this.email })
                const data_key_encrypted = await shareVaultKey(info.coffre.data_key_encrypted, keys.kek, info.destinataire.public_key)
                const res = await post<{ redirect: string }>('/famille/inviter', { email: this.email, data_key_encrypted })
                window.location.assign(res.redirect)
            } catch (error) {
                this.busy = false
                this.erreur = error instanceof HttpError ? error.firstMessage() : 'Chiffrement impossible dans ce navigateur.'
            }
        },

        libelle(item: VaultItem): string {
            return item.content?.label ?? '⚠ illisible'
        },

        initiale(item: VaultItem): string {
            return (item.content?.label ?? '?').charAt(0).toUpperCase()
        },

        sousTitre(item: VaultItem): string {
            return item.content?.url ? `${item.type} · ${item.content.url}` : item.type
        },

        async supprimer(item: VaultItem): Promise<void> {
            if (!vault || !await confirmDanger('Supprimer ce service ?', `« ${item.content?.label ?? ''} » ira dans la corbeille pendant 30 jours.`)) return
            try {
                await vault.remove(item)
                this.elements = this.elements.filter(e => e.id !== item.id)
                showToast('warning', 'Service supprimé', 'Le service est dans la corbeille.')
            } catch {
                showToast('error', 'Erreur', 'Suppression impossible.')
            }
        },
    }
}
