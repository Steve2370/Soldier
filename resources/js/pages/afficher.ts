import { showToast } from '../toast'
import { copySecret } from '../security/clipboard'
import { Vault, type VaultItem } from '../vault/store'
import { faviconFor, hostOf } from '../vault/favicon'
import { flashToast } from '../vault/flash'
import type { ElementContent } from '../zk/vault'
import { confirmDanger } from './dialog'
import { scramble } from '../ui/effects'

/** Propriétés ajoutées par Alpine à l'exécution. */
interface AfficherMagics {
    $nextTick(callback: () => void): void
    $refs: Record<string, HTMLElement>
}

/** Lien cliquable uniquement pour http(s) : jamais « javascript: » ni autre schéma. */
export function safeLink(url: string | null | undefined): string {
    if (!url) return ''
    try {
        const parsed = new URL(url)
        return parsed.protocol === 'http:' || parsed.protocol === 'https:' ? parsed.href : ''
    } catch {
        return ''
    }
}

export function afficherService(id: number) {
    let vault: Vault | null = null
    let item: VaultItem | undefined

    return {
        chargement: true,
        showMdp: false,
        contenu: null as ElementContent | null,
        version: 2 as 1 | 2,
        partagePar: '' as string,
        icone: '' as string,

        async init(): Promise<void> {
            try {
                vault = await Vault.open({ migrate: false })
                item = vault.find(id)
                this.contenu = item?.content ?? null
                this.version = item?.version ?? 2
                this.partagePar = item && item.source !== 'proprietaire' ? item.proprietaireNom ?? '' : ''
                this.icone = faviconFor(this.contenu?.url)
            } finally {
                this.chargement = false
            }
        },

        v(champ: string): string {
            const value = this.contenu?.donnees?.[champ]
            return value === null || value === undefined ? '' : String(value)
        },

        get champsPersonnels(): { nom: string; valeur: string }[] {
            const champs = this.contenu?.donnees?.champs_personnels
            return Array.isArray(champs)
                ? champs.filter(c => c && typeof c.nom === 'string').map(c => ({ nom: c.nom, valeur: String(c.valeur ?? '') }))
                : []
        },

        get titre(): string {
            return this.contenu?.label ?? ''
        },

        basculerMdp(this: AfficherMagics & { showMdp: boolean }): void {
            this.showMdp = !this.showMdp
            if (this.showMdp) this.$nextTick(() => { void scramble(this.$refs.mdp, this.$refs.mdp.textContent ?? '', 650) })
        },

        get hote(): string {
            return hostOf(this.contenu?.url)
        },

        get lienUrl(): string {
            return safeLink(this.contenu?.url)
        },

        async copier(texte: string, label: string): Promise<void> {
            if (!texte) return
            try {
                await copySecret(texte)
                showToast('success', `${label} copié`, 'Effacement tenté après 30 s si le navigateur le permet et si le contenu est inchangé.')
            } catch {
                showToast('error', 'Erreur', "Impossible d'accéder au presse-papier.")
            }
        },

        async supprimer(): Promise<void> {
            if (!vault || !item) return
            if (!await confirmDanger('Confirmer la suppression', 'Ce service sera placé dans la corbeille pendant 30 jours.')) return
            try {
                await vault.remove(item)
                flashToast('warning', 'Service supprimé', `« ${this.contenu?.label ?? ''} » est dans la corbeille.`)
                window.location.assign('/dashboard')
            } catch {
                showToast('error', 'Erreur', 'Suppression impossible.')
            }
        },
    }
}
