/**
 * Icônes des sites, DÉSACTIVÉES par défaut.
 *
 * Afficher l'icône d'un service oblige à demander son domaine à quelqu'un : au
 * proxy du site (/favicon), qui ne le stocke pas, mais l'apprendrait au moment
 * de la requête. Les URL étant chiffrées, c'est une fuite de métadonnées : chacun
 * choisit dans ses paramètres (réglage propre à ce navigateur).
 */
const KEY = 'soldier.favicons'

export function faviconsEnabled(): boolean {
    try {
        return localStorage.getItem(KEY) === '1'
    } catch {
        return false
    }
}

export function setFaviconsEnabled(enabled: boolean): void {
    try {
        if (enabled) localStorage.setItem(KEY, '1')
        else localStorage.removeItem(KEY)
    } catch {
        // Stockage indisponible : le réglage reste désactivé.
    }
}

/** URL de l'icône par le proxy, à partir de l'URL du service uniquement (jamais du nom). */
export function faviconFor(url: string | null | undefined): string {
    if (!url || !faviconsEnabled()) return ''
    try {
        const domain = new URL(url).hostname
        return domain ? `/favicon?domain=${encodeURIComponent(domain)}` : ''
    } catch {
        return ''
    }
}

export function hostOf(url: string | null | undefined): string {
    if (!url) return ''
    try {
        return new URL(url).hostname
    } catch {
        return url
    }
}
