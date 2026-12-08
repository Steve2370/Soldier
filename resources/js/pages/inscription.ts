/**
 * Inscription zero-knowledge : le master password reste dans ce navigateur.
 * Toutes les clés sont générées ici ; le serveur ne reçoit que leurs versions
 * chiffrées, la clé publique et un jeton d'autorisation.
 */
import { createAccount } from '../zk/account'
import { HttpError, post } from '../vault/http'
import { saveKeys } from '../vault/session'
import { MIN_MASTER_LENGTH, strength } from './strength'

export function inscriptionForm() {
    return {
        masterPassword: '',
        masterConfirmation: '',
        showPass: false,
        showPassConfirm: false,
        showMaster: false,
        busy: false,
        etape: '',
        erreurs: {} as Record<string, string>,
        entropie: 0,
        forceSegments: 0,
        forceLabel: '',
        forceColor: '#16283a',
        conseil: '',

        calculerEntropie(): void {
            Object.assign(this, strength(this.masterPassword))
        },

        async soumettre(event: Event): Promise<void> {
            const form = event.target as HTMLFormElement
            const data = new FormData(form)
            const champ = (name: string) => String(data.get(name) ?? '')
            this.erreurs = {}

            if (this.masterPassword.length < MIN_MASTER_LENGTH) {
                this.erreurs.master_password = `Le master password doit contenir au moins ${MIN_MASTER_LENGTH} caractères.`
            } else if (this.masterPassword !== this.masterConfirmation) {
                this.erreurs.master_password_confirmation = 'Les master passwords ne correspondent pas.'
            } else if (this.masterPassword === champ('password')) {
                this.erreurs.master_password = 'Choisissez un master password différent du mot de passe du compte.'
            }
            if (Object.keys(this.erreurs).length > 0 || this.busy) return

            this.busy = true
            try {
                this.etape = 'Génération de vos clés dans ce navigateur…'
                const account = await createAccount(this.masterPassword)
                this.etape = 'Création du compte…'
                const res = await post<{ user_id: number; redirect: string }>(form.action, {
                    name: champ('name'),
                    email: champ('email'),
                    password: champ('password'),
                    password_confirmation: champ('password_confirmation'),
                    cles: account.keys,
                    coffre: { data_key_encrypted: account.firstVaultKey },
                    auth_token: account.authToken,
                })
                await saveKeys(res.user_id, { kek: account.session.kek, privateKey: account.session.privateKey })
                this.masterPassword = ''
                this.masterConfirmation = ''
                window.location.assign(res.redirect)
            } catch (error) {
                this.busy = false
                this.etape = ''
                if (error instanceof HttpError && error.status === 422) {
                    const errors = (error.data.errors ?? {}) as Record<string, string[]>
                    for (const [field, messages] of Object.entries(errors)) {
                        const key = field.startsWith('cles') || field.startsWith('coffre') || field === 'auth_token' ? 'master_password' : field
                        this.erreurs[key] ??= messages[0]
                    }
                } else if (error instanceof HttpError && error.status === 429) {
                    this.erreurs.email = 'Trop de tentatives. Réessayez plus tard.'
                } else if (error instanceof HttpError) {
                    this.erreurs.email = error.firstMessage('La création du compte est momentanément indisponible. Réessayez plus tard.')
                } else {
                    this.erreurs.master_password = 'Ce navigateur ne permet pas de générer les clés (WebCrypto indisponible).'
                }
            }
        },
    }
}
