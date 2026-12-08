/**
 * Clés déverrouillées de la session de navigation : KEK et clé privée NON
 * exportables, gardées dans IndexedDB (KeyStore) et effacées après 15 minutes
 * d'inactivité, à la déconnexion ou sur « Verrouiller ».
 */
import { AUTO_LOCK_MS, KeyStore, type UnlockedKeys } from '../zk/keystore'
import { post } from './http'

export const keyStore = new KeyStore()

export function currentUserId(): number | null {
    const content = (document.querySelector('meta[name="soldier-user"]') as HTMLMetaElement | null)?.content
    const id = Number(content)
    return Number.isInteger(id) && id > 0 ? id : null
}

export function unlockUrl(): string {
    const retour = window.location.pathname + window.location.search
    return '/deverrouiller?' + new URLSearchParams({ retour }).toString()
}

/** Clés de l'utilisateur courant, ou redirection vers la page de déverrouillage. */
export async function requireKeys(): Promise<UnlockedKeys> {
    const userId = currentUserId()
    const keys = userId === null ? null : await keyStore.load(userId).catch(() => null)
    if (!keys) {
        window.location.assign(unlockUrl())
        // La page change : on ne rend jamais la main au code appelant.
        return new Promise<never>(() => {})
    }
    return keys
}

export async function saveKeys(userId: number, keys: UnlockedKeys): Promise<void> {
    await keyStore.save(userId, keys, AUTO_LOCK_MS)
}

/** Verrouillage volontaire ou automatique : clés effacées, preuve serveur oubliée. */
export async function lockVault(redirect = true): Promise<void> {
    await keyStore.clear().catch(() => undefined)
    await post('/coffre/verrouiller').catch(() => undefined)
    if (redirect) window.location.assign(unlockUrl())
}

export async function forgetKeys(): Promise<void> {
    await keyStore.clear().catch(() => undefined)
}
