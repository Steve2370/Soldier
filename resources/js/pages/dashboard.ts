import { showToast } from '../toast'
import { copySecret } from '../security/clipboard'
import { Vault, type VaultItem } from '../vault/store'
import { faviconFor, hostOf } from '../vault/favicon'
import { HttpError } from '../vault/http'
import { confirmDanger } from './dialog'

interface Stats {
    total: number
    types: number
    faibles: number
    reutilises: number
    score: number
}

function motDePasse(item: VaultItem): string {
    const value = item.content?.donnees?.mot_de_passe
    return typeof value === 'string' ? value : ''
}

function faible(p: string): boolean {
    const classes = [/[a-z]/, /[A-Z]/, /[0-9]/, /[^a-zA-Z0-9]/].filter(r => r.test(p)).length
    return [...p].length < 12 || classes < 3
}

/** Statistiques calculées dans le navigateur : le serveur ne voit aucun mot de passe. */
export function computeStats(items: VaultItem[]): Stats {
    const mdp = items.filter(i => i.type === 'login').map(motDePasse).filter(Boolean)
    const counts = new Map<string, number>()
    mdp.forEach(p => counts.set(p, (counts.get(p) ?? 0) + 1))
    const reutilises = mdp.filter(p => (counts.get(p) ?? 0) > 1).length
    const sains = mdp.filter(p => !faible(p) && (counts.get(p) ?? 0) === 1).length
    return {
        total: items.length,
        types: new Set(items.map(i => i.type)).size,
        faibles: mdp.filter(faible).length,
        reutilises,
        score: mdp.length > 0 ? Math.round(100 * sains / mdp.length) : 100,
    }
}

export function dashboard() {
    let vault: Vault | null = null

    return {
        recherche: '' as string,
        filtreActif: 'Tous' as string,
        chargement: true,
        alerte: false,
        items: [] as VaultItem[],
        stats: computeStats([]),
        iconesEnEchec: {} as Record<number, boolean>,

        async init(): Promise<void> {
            try {
                vault = await Vault.open()
                this.items = vault.active()
                this.stats = computeStats(this.items)
                this.alerte = vault.corrupted > 0
            } catch (error) {
                showToast('error', 'Coffre indisponible', error instanceof HttpError ? error.firstMessage() : 'Impossible de déchiffrer le coffre.')
            } finally {
                this.chargement = false
            }
        },

        get visibles(): VaultItem[] {
            const q = this.recherche.trim().toLowerCase()
            let list = this.items.filter(item => {
                if (this.filtreActif === 'Favoris' && !item.favori) return false
                if (!q) return true
                return this.nom(item).toLowerCase().includes(q) || (item.content?.url ?? '').toLowerCase().includes(q)
            })
            if (this.filtreActif === 'Récents') {
                list = [...list].sort((a, b) => (b.updatedAt ?? '').localeCompare(a.updatedAt ?? ''))
            }
            return list
        },

        nom(item: VaultItem): string {
            return item.content ? item.content.label : '⚠ Élément illisible'
        },

        hote(item: VaultItem): string {
            return hostOf(item.content?.url)
        },

        icone(item: VaultItem): string {
            return this.iconesEnEchec[item.id] ? '' : faviconFor(item.content?.url)
        },

        /** Icône introuvable (réponse vide du proxy) : on revient à l'initiale. */
        echecIcone(item: VaultItem): void {
            this.iconesEnEchec = { ...this.iconesEnEchec, [item.id]: true }
        },

        initiale(item: VaultItem): string {
            return (item.content?.label ?? '?').charAt(0).toUpperCase()
        },

        identifiant(item: VaultItem): string {
            const id = item.content?.donnees?.identifiant
            return typeof id === 'string' && id ? id : '—'
        },

        async copierMdp(item: VaultItem): Promise<void> {
            const mdp = motDePasse(item)
            if (!mdp) {
                showToast('warning', 'Aucun mot de passe', "Ce service n'a pas de mot de passe enregistré.")
                return
            }
            try {
                await copySecret(mdp)
                showToast('success', 'Copié !', 'Effacement tenté après 30 s si le navigateur le permet et si le contenu est inchangé.')
            } catch {
                showToast('error', 'Erreur', "Impossible d'accéder au presse-papier.")
            }
        },

        async toggleFavori(item: VaultItem): Promise<void> {
            try {
                const favori = await vault!.toggleFavorite(item)
                showToast('success', favori ? 'Ajouté aux favoris' : 'Retiré des favoris')
            } catch {
                showToast('error', 'Erreur', 'Impossible de mettre à jour le favori.')
            }
        },

        async supprimer(item: VaultItem): Promise<void> {
            if (!await confirmDanger('Supprimer le service ?', `« ${this.nom(item)} » sera restaurable depuis la corbeille pendant 30 jours.`)) return
            try {
                await vault!.remove(item)
                this.items = this.items.filter(i => i.id !== item.id)
                this.stats = computeStats(this.items)
                showToast('warning', 'Service supprimé', `« ${this.nom(item)} » est dans la corbeille.`)
            } catch {
                showToast('error', 'Erreur', 'Suppression impossible.')
            }
        },
    }
}
