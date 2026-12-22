import QRCode from 'qrcode'
import { showToast } from '../toast'
import { changeMasterPassword, deriveMasterSecrets, WrongMasterPasswordError, type AccountKeyMaterial, type OwnedVaultKey } from '../zk/account'
import { HttpError, get, post } from '../vault/http'
import { currentUserId, saveKeys } from '../vault/session'
import { faviconsEnabled, setFaviconsEnabled } from '../vault/favicon'
import { askMasterPassword } from './dialog'
import { weakMaster } from './strength'

interface SettingsData {
    onglet: string
    showDesactiverEmail: boolean
    showDesactiverTotp: boolean
    showTotpSetup: boolean
    totpSecret: string
    configurerTotp(url: string): Promise<void>
    copierTotp(): Promise<void>
}

/**
 * Propriétés magiques injectées par Alpine sur le composant à l'exécution
 * (non déclarées par @types/alpinejs, qui ne type que l'objet global Alpine).
 */
interface AlpineComponentThis extends SettingsData {
    $nextTick(): Promise<void>
    $refs: Record<string, HTMLElement>
}

export function settings(initialOnglet: string, hasErrors: boolean): SettingsData {
    return {
        onglet: initialOnglet,
        showDesactiverEmail: hasErrors,
        showDesactiverTotp: false,
        showTotpSetup: false,
        totpSecret: '',

        async configurerTotp(this: AlpineComponentThis, url: string): Promise<void> {
            const masterPassword = await askMasterPassword('Ajouter l’Authenticator', 'Confirmez votre master password pour afficher le QR code.')
            if (!masterPassword) return
            this.showTotpSetup = true
            try {
                const data = await post<{ secret: string; otpauth_url: string }>(url, { auth_token: await authTokenFor(masterPassword) })
                this.totpSecret = data.secret

                // Le QR code est généré entièrement côté client à partir de l'otpauth_url :
                // aucune donnée du secret TOTP ne transite plus vers un service tiers.
                await this.$nextTick()
                const canvas = this.$refs.totpQrCanvas as HTMLCanvasElement | undefined
                if (canvas && data.otpauth_url) {
                    await QRCode.toCanvas(canvas, data.otpauth_url, { width: 150, margin: 1 })
                }
            } catch (error) {
                this.showTotpSetup = false
                showToast('error', 'Erreur', error instanceof HttpError ? error.firstMessage('Impossible de générer le QR code.') : 'Impossible de générer le QR code.')
            }
        },

        async copierTotp(): Promise<void> {
            if (!this.totpSecret) return
            try {
                await navigator.clipboard.writeText(this.totpSecret)
                showToast('success', 'Secret copié !')
            } catch {
                showToast('error', 'Erreur', "Impossible d'accéder au presse-papier.")
            }
        },
    }
}

export function avatarUpload() {
    return {
        previewUrl: '' as string,
        uploading: false as boolean,

        previewFile(event: Event): void {
            const input = event.target as HTMLInputElement
            const file = input.files?.[0]
            if (!file) return

            const reader = new FileReader()
            reader.onload = (e) => {
                this.previewUrl = e.target?.result as string
            }
            reader.readAsDataURL(file)
            this.uploading = true
        },

        envoyer(event: Event): void {
            this.previewFile(event)
            ;(event.target as HTMLInputElement).form?.submit()
        },
    }
}

// ── Zero-knowledge : preuves et changement de master password dans le navigateur ──


/** Jeton prouvant le master password (dérivé ici ; le master password n'est jamais envoyé). */
export async function authTokenFor(masterPassword: string): Promise<string> {
    const kdf = await post<{ kdf_salt: string; kdf_params: unknown }>('/coffre/kdf')
    return (await deriveMasterSecrets(kdf.kdf_salt, kdf.kdf_params, masterPassword)).authToken
}

/** Formulaires sensibles (désactiver le MFA, supprimer le compte) : le champ master password devient un jeton. */
export function initProofForms(): void {
    document.querySelectorAll<HTMLFormElement>('form[data-zk-proof]').forEach(form => {
        form.addEventListener('submit', async event => {
            if (form.dataset.zkReady) return
            event.preventDefault()
            const field = form.querySelector<HTMLInputElement>('[data-zk-master]')
            const password = field?.value ?? ''
            if (!password) return
            const button = form.querySelector<HTMLButtonElement>('button[type="submit"]')
            if (button) button.disabled = true
            try {
                const hidden = document.createElement('input')
                hidden.type = 'hidden'
                hidden.name = 'auth_token'
                hidden.value = await authTokenFor(password)
                form.appendChild(hidden)
                if (field) field.value = ''
                form.dataset.zkReady = '1'
                form.submit()
            } catch {
                if (button) button.disabled = false
                showToast('error', 'Erreur', 'Vérification impossible. Réessayez.')
            }
        })
    })

    document.querySelectorAll<HTMLFormElement>('form[data-zk-change-master]').forEach(form => {
        form.addEventListener('submit', async event => {
            event.preventDefault()
            const value = (sel: string) => form.querySelector<HTMLInputElement>(sel)?.value ?? ''
            const errorBox = form.querySelector<HTMLElement>('[data-zk-error]')
            const fail = (message: string) => {
                if (errorBox) {
                    errorBox.textContent = message
                    errorBox.hidden = false
                }
            }
            const ancien = value('[data-zk-old]')
            const nouveau = value('[data-zk-new]')
            const faiblesse = weakMaster(nouveau)
            if (faiblesse) return fail(faiblesse)
            if (nouveau !== value('[data-zk-confirm]')) return fail('Les nouveaux master passwords ne correspondent pas.')
            if (nouveau === ancien) return fail('Le nouveau master password doit être différent de l’ancien.')
            if (errorBox) errorBox.hidden = true
            const button = form.querySelector<HTMLButtonElement>('button[type="submit"]')
            if (button) button.disabled = true
            try {
                const current = await get<{ cles: AccountKeyMaterial; coffres: OwnedVaultKey[] }>('/coffre/cles')
                const result = await changeMasterPassword(current.cles, ancien, nouveau, current.coffres)
                const res = await post<{ redirect: string }>(form.action, {
                    auth_token: result.currentAuthToken,
                    nouveau_auth_token: result.newAuthToken,
                    cles: result.keys,
                    coffres: result.vaults,
                })
                const userId = currentUserId()
                if (userId !== null) await saveKeys(userId, { kek: result.session.kek, privateKey: result.session.privateKey })
                form.reset()
                window.location.assign(res.redirect)
            } catch (error) {
                if (button) button.disabled = false
                if (error instanceof WrongMasterPasswordError) fail('L’ancien master password est incorrect.')
                else if (error instanceof HttpError) fail(error.firstMessage('Changement impossible. Réessayez.'))
                else fail('Chiffrement impossible dans ce navigateur.')
            }
        })
    })
}

export function iconesSites() {
    return {
        actif: faviconsEnabled(),
        basculer(): void {
            setFaviconsEnabled(this.actif)
            showToast('info', this.actif ? 'Icônes activées' : 'Icônes désactivées', 'Réglage enregistré pour ce navigateur.')
        },
    }
}
