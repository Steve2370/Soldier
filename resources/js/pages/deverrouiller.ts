/**
 * Déverrouillage du coffre dans le navigateur.
 *
 * Le master password sert à dériver (Argon2id, ici) la clé maîtresse et un jeton
 * d'autorisation ; seul le jeton part au serveur, qui renvoie alors le matériel
 * chiffré. Les clés ouvertes sont gardées non exportables dans ce navigateur.
 */
import { createAccount, deriveMasterSecrets, openAccount, WrongMasterPasswordError, type AccountKeyMaterial } from '../zk/account'
import { HttpError, post } from '../vault/http'
import { forgetKeys, saveKeys } from '../vault/session'
import { strength, weakMaster } from './strength'

interface KdfResponse {
    nouveau: boolean
    /** Compte antérieur à la bascule : un code reçu par courriel est exigé une fois. */
    confirmation_requise?: boolean
    kdf_salt?: string
    kdf_params?: unknown
    cles?: AccountKeyMaterial
}

function sameOrigin(url: string): boolean {
    try {
        return new URL(url, window.location.href).origin === window.location.origin
    } catch {
        return false
    }
}

export function deverrouiller(options: { nouveau: boolean; retour: string | null }) {
    return {
        nouveau: options.nouveau,
        codeRequis: false,
        code: '',
        info: '',
        password: '',
        confirmation: '',
        show: false,
        busy: false,
        etape: '',
        erreur: '',
        entropie: 0,
        forceSegments: 0,
        forceLabel: '',
        forceColor: 'var(--ligne)',
        conseil: '',

        init(): void {
            // Une nouvelle ouverture repart de zéro : aucune clé d'une session précédente.
            forgetKeys()
        },

        calculerEntropie(): void {
            if (this.nouveau) Object.assign(this, strength(this.password))
        },

        focusCode(el: HTMLElement): void {
            if (this.codeRequis && !this.busy) requestAnimationFrame(() => el.focus())
        },

        async soumettre(): Promise<void> {
            if (this.busy) return
            this.erreur = ''
            if (this.codeRequis) {
                await this.confirmerCode()
                return
            }
            if (this.nouveau) {
                const faiblesse = weakMaster(this.password)
                if (faiblesse) {
                    this.erreur = faiblesse
                    return
                }
                if (this.password !== this.confirmation) {
                    this.erreur = 'Les master passwords ne correspondent pas.'
                    return
                }
            } else if (!this.password) {
                return
            }

            this.busy = true
            try {
                const redirect = this.nouveau ? await this.creer() : await this.ouvrir()
                if (redirect === null) {
                    this.busy = false
                    this.etape = ''
                    return
                }
                this.password = ''
                this.confirmation = ''
                window.location.assign(redirect)
            } catch (error) {
                this.echec(error)
            }
        },

        echec(error: unknown): void {
            this.busy = false
            this.etape = ''
            if (error instanceof WrongMasterPasswordError || (error instanceof HttpError && error.data.error === 'master_password_incorrect')) {
                this.erreur = 'Master password incorrect.'
            } else if (error instanceof HttpError && error.status === 429) {
                this.erreur = 'Trop d’essais. Patientez avant de réessayer.'
            } else if (error instanceof HttpError && (error.status === 401 || error.status === 419)) {
                window.location.assign('/connexion')
            } else if (error instanceof HttpError) {
                this.erreur = error.firstMessage()
            } else {
                this.erreur = 'Impossible d’ouvrir le coffre dans ce navigateur. Vérifiez qu’il est à jour.'
            }
        },

        async envoyerCode(): Promise<void> {
            this.codeRequis = true
            this.erreur = ''
            this.info = ''
            this.code = ''
            this.busy = true
            this.etape = 'Envoi du code…'
            try {
                await post('/coffre/ancien/code')
                this.busy = false
                this.etape = ''
                this.info = 'Code envoyé. Vérifiez aussi vos courriels indésirables.'
            } catch (error) {
                this.echec(error)
            }
        },

        async confirmerCode(): Promise<void> {
            const code = this.code.replace(/\s/g, '')
            if (!/^\d{6}$/.test(code)) {
                this.erreur = 'Entrez les 6 chiffres reçus par courriel.'
                return
            }
            this.busy = true
            this.etape = 'Vérification…'
            try {
                await post('/coffre/ancien/confirmer', { code })
            } catch (error) {
                this.echec(error)
                return
            }
            this.busy = false
            this.etape = ''
            this.info = ''
            this.codeRequis = false
            // Le master password saisi avant le code est toujours là : on continue sans le redemander.
            await this.soumettre()
        },

        /** Adresse suivante, ou null si un code envoyé par courriel est d’abord nécessaire. */
        async ouvrir(): Promise<string | null> {
            this.etape = 'Préparation…'
            const kdf = await post<KdfResponse>('/coffre/kdf')
            if (kdf.nouveau) {
                this.nouveau = true
                throw new HttpError(409, { message: 'Choisissez d’abord votre master password.' })
            }
            if (kdf.confirmation_requise) {
                await this.envoyerCode()
                return null
            }
            this.etape = 'Dérivation de la clé (Argon2id)…'
            const secrets = await deriveMasterSecrets(String(kdf.kdf_salt), kdf.kdf_params, this.password)
            // Compte antérieur à la bascule : le master password est vérifié ici avant
            // d'enregistrer le premier jeton sur le serveur.
            if (kdf.cles) await openAccount(kdf.cles, secrets)

            this.etape = 'Vérification…'
            const res = await post<{ user_id: number; cles: AccountKeyMaterial; redirect: string }>('/coffre/deverrouiller', {
                auth_token: secrets.authToken,
                retour: options.retour,
            })
            this.etape = 'Ouverture du coffre…'
            const account = await openAccount(res.cles, secrets)
            if (sameOrigin(res.redirect)) await saveKeys(res.user_id, { kek: account.kek, privateKey: account.privateKey })
            return res.redirect
        },

        async creer(): Promise<string> {
            this.etape = 'Génération de vos clés dans ce navigateur…'
            const account = await createAccount(this.password)
            this.etape = 'Enregistrement…'
            const res = await post<{ user_id: number; redirect: string }>('/coffre/initialiser', {
                cles: account.keys,
                coffre: { data_key_encrypted: account.firstVaultKey },
                auth_token: account.authToken,
                retour: options.retour,
            })
            if (sameOrigin(res.redirect)) await saveKeys(res.user_id, { kek: account.session.kek, privateKey: account.session.privateKey })
            return res.redirect
        },
    }
}
