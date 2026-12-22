import { randomPassword } from '../security/random'
import { Vault } from '../vault/store'
import { faviconFor } from '../vault/favicon'
import { flashToast } from '../vault/flash'
import { HttpError } from '../vault/http'
import { buildContent, formInput, PayloadError } from '../vault/payload'

export function creerService(initial: { type?: string, label?: string, url?: string } = {}) {
    let vault: Vault | null = null

    return {
        busy: false,
        erreur: '' as string,

        async init(): Promise<void> {
            // Ouvre les clés dès l'affichage : un coffre verrouillé redemande le master password avant la saisie.
            vault = await Vault.open({ migrate: false })
        },

        async enregistrer(event: Event): Promise<void> {
            if (this.busy) return
            const form = event.target as HTMLFormElement
            const input = formInput(form)
            this.erreur = ''
            try {
                const content = buildContent(this.type, input)
                const coffreId = Number(input.coffre_id)
                this.busy = true
                vault ??= await Vault.open({ migrate: false })
                const created = await vault.create(coffreId, this.type, content)
                flashToast('success', 'Service ajouté', `« ${content.label} » a été chiffré et enregistré.`)
                window.location.assign(created.famille ? '/famille' : '/dashboard')
            } catch (error) {
                this.busy = false
                this.erreur = error instanceof PayloadError ? error.message
                    : error instanceof HttpError ? error.firstMessage('Enregistrement impossible. Réessayez.')
                    : 'Chiffrement impossible dans ce navigateur.'
            }
        },

        type: initial.type ?? 'login',
        label: initial.label ?? '',
        url: initial.url ?? '',
        motDePasse: '' as string,
        showMdp: false as boolean,
        faviconUrl: '' as string,
        entropie: 0 as number,
        forceSegments: 0 as number,
        forceLabel: '' as string,
        forceColor: 'rgb(var(--c-accent) / 0.4)' as string,

        options: {
            majuscules: true,
            minuscules: true,
            chiffres: true,
            symboles: true,
            similaires: true,
        },

        get nomPlaceholder(): string {
            const p: Record<string, string> = {
                login: 'Ex : GitHub, Netflix...',
                carte: 'Ex : Visa Desjardins',
                note: 'Ex : Codes de récupération',
                identite: 'Ex : Passeport Canada',
                cles: 'Ex : Serveur prod',
                autre: 'Ex : Token API',
            }
            return p[this.type] || 'Nom'
        },

        toggleMdp(): void {
            this.showMdp = !this.showMdp
            const input = document.getElementById('mdp_visuel') as HTMLInputElement
            if (input) {
                input.type = this.showMdp ? 'text' : 'password'
            }
        },

        mettreAJourFavicon(): void {
            this.faviconUrl = faviconFor(this.url)
        },

        genererMdp(): void {
            const chars = 'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789!@#$%^&*()-_=+'
            this.motDePasse = randomPassword(chars, 20)
            this.showMdp = true
            const input = document.getElementById('mdp_visuel') as HTMLInputElement
            if (input) input.type = 'text'
            this.calculerForce()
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
            else { this.forceSegments = 5; this.forceLabel = 'Très fort ✓'; this.forceColor = 'var(--neon)' }
        },
    }
}
