import { showToast } from '../toast'
import { randomPassword } from '../security/random'
import { copySecret } from '../security/clipboard'
import { Vault, type VaultItem } from '../vault/store'
import { faviconFor } from '../vault/favicon'
import { flashToast } from '../vault/flash'
import { HttpError } from '../vault/http'
import { buildContent, fieldValue, formInput, PayloadError } from '../vault/payload'

export function modifierService(id: number, type: string) {
    let vault: Vault | null = null
    let item: VaultItem | undefined

    return {
        chargement: true,
        busy: false,
        erreur: '' as string,
        label: '',
        url: '',
        motDePasse: '',
        showMdp: false,
        faviconUrl: '',
        entropie: 0,
        forceSegments: 0,
        forceLabel: '',
        forceColor: 'rgb(var(--c-accent) / 0.4)',

        async init(): Promise<void> {
            vault = await Vault.open({ migrate: false })
            item = vault.find(id)
            const content = item?.content
            if (!content) {
                this.erreur = 'Cet élément n’a pas pu être déchiffré.'
                this.chargement = false
                return
            }
            this.label = content.label
            this.url = content.url ?? ''
            this.mettreAJourFavicon()
            this.chargement = false
            // Les champs sans x-model sont remplis directement (jamais rendus par le serveur).
            const form = (this as unknown as { $refs: Record<string, HTMLFormElement> }).$refs.formulaire
            form?.querySelectorAll<HTMLInputElement | HTMLTextAreaElement>('input[name], textarea[name]').forEach(field => {
                if (['label', 'url', 'type', 'mot_de_passe'].includes(field.name)) return
                field.value = fieldValue(type, content, field.name)
            })
        },

        async enregistrer(event: Event): Promise<void> {
            if (this.busy || !vault || !item?.content) return
            const form = event.target as HTMLFormElement
            this.erreur = ''
            try {
                const content = buildContent(type, formInput(form), item.content)
                this.busy = true
                await vault.update(item, content)
                flashToast('success', 'Service mis à jour', `« ${content.label} » a été rechiffré.`)
                window.location.assign(`/services/${id}`)
            } catch (error) {
                this.busy = false
                this.erreur = error instanceof PayloadError ? error.message
                    : error instanceof HttpError ? error.firstMessage('Enregistrement impossible. Réessayez.')
                    : 'Chiffrement impossible dans ce navigateur.'
            }
        },

        get labelInitiale(): string {
            return this.label ? this.label.charAt(0).toUpperCase() : '?'
        },

        get urlAffichee(): string {
            if (!this.url) return ''
            try { return new URL(this.url).hostname } catch { return this.url }
        },

        mettreAJourFavicon(): void {
            this.faviconUrl = faviconFor(this.url)
        },

        genererMdp(): void {
            const chars = 'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789!@#$%^&*()-_=+'
            this.motDePasse = randomPassword(chars, 20)
            this.showMdp = true
            this.calculerForce()
            const input = document.getElementById('mot_de_passe') as HTMLInputElement
            if (input) {
                input.type = 'text'
                input.value = this.motDePasse
            }
        },

        saisirMdp(valeur: string): void {
            this.motDePasse = valeur
            this.calculerForce()
        },

        calculerForce(): void {
            const mdp = this.motDePasse
            let alphabet = 0
            if (/[a-z]/.test(mdp)) alphabet += 26
            if (/[A-Z]/.test(mdp)) alphabet += 26
            if (/[0-9]/.test(mdp)) alphabet += 10
            if (/[^a-zA-Z0-9]/.test(mdp)) alphabet += 32
            this.entropie = alphabet > 0 ? Math.round(mdp.length * Math.log2(alphabet)) : 0

            if (this.entropie === 0) { this.forceSegments = 0; this.forceLabel = ''; this.forceColor = 'var(--ligne)' }
            else if (this.entropie < 40) { this.forceSegments = 1; this.forceLabel = 'Très faible'; this.forceColor = 'var(--danger)' }
            else if (this.entropie < 60) { this.forceSegments = 2; this.forceLabel = 'Faible'; this.forceColor = 'var(--orange)' }
            else if (this.entropie < 80) { this.forceSegments = 3; this.forceLabel = 'Moyen'; this.forceColor = 'var(--warning)' }
            else if (this.entropie < 100) { this.forceSegments = 4; this.forceLabel = 'Fort'; this.forceColor = 'var(--accent-bright)' }
            else { this.forceSegments = 5; this.forceLabel = 'Très fort ✓';  this.forceColor = 'var(--neon)' }
        },

        async copier(texte: string): Promise<void> {
            if (!texte) return
            try {
                await copySecret(texte)
                showToast('success', 'Copié !', 'Effacement tenté après 30 s si le navigateur le permet et si le contenu est inchangé.')
            } catch {
                showToast('error', 'Erreur', "Impossible d'accéder au presse-papier.")
            }
        },
    }
}
