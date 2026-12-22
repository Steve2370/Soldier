import { showToast } from '../toast'
import { Vault, type VaultItem } from '../vault/store'

const RETENTION_DAYS = 30
const DAY = 86_400_000

export function corbeille() {
    let vault: Vault | null = null

    return {
        chargement: true,
        elements: [] as VaultItem[],

        async init(): Promise<void> {
            try {
                vault = await Vault.open({ migrate: false })
                this.elements = vault.trashed().sort((a, b) => (b.supprimeLe ?? '').localeCompare(a.supprimeLe ?? ''))
            } finally {
                this.chargement = false
            }
        },

        nom(item: VaultItem): string {
            return item.content?.label ?? '⚠ Élément illisible'
        },

        initiale(item: VaultItem): string {
            return this.nom(item).charAt(0).toUpperCase()
        },

        jours(item: VaultItem): number {
            const deleted = Date.parse(item.supprimeLe ?? '')
            return Number.isNaN(deleted) ? RETENTION_DAYS : Math.max(0, RETENTION_DAYS - Math.floor((Date.now() - deleted) / DAY))
        },

        couleur(item: VaultItem): string {
            const j = this.jours(item)
            return j <= 3 ? 'var(--danger)' : j <= 10 ? 'var(--warning)' : 'var(--accent-bright)'
        },

        jauge(item: VaultItem): string {
            const couleur = this.couleur(item)
            return `width:${Math.round(this.jours(item) / RETENTION_DAYS * 100)}%; background:${couleur}; box-shadow: 0 0 8px ${couleur}`
        },

        depuis(item: VaultItem): string {
            const deleted = Date.parse(item.supprimeLe ?? '')
            if (Number.isNaN(deleted)) return ''
            const jours = Math.floor((Date.now() - deleted) / DAY)
            return jours < 1 ? "aujourd'hui" : jours === 1 ? 'hier' : `il y a ${jours} jours`
        },

        async restaurer(item: VaultItem): Promise<void> {
            try {
                await vault!.restore(item)
                this.elements = this.elements.filter(e => e.id !== item.id)
                showToast('success', 'Service restauré', `« ${this.nom(item)} » est de nouveau dans votre coffre.`)
            } catch {
                showToast('error', 'Erreur', 'Restauration impossible.')
            }
        },
    }
}
