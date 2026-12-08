/**
 * Icônes des sites, ACTIVÉES par défaut (comme Bitwarden), désactivables.
 *
 * Afficher l'icône d'un service oblige à demander son domaine au proxy du site
 * (/favicon) : il ne le conserve pas, mais l'apprend au moment de la requête.
 * Les URL étant chiffrées, c'est une fuite de métadonnées assumée par défaut ;
 * chacun peut la couper dans ses paramètres (réglage propre à ce navigateur).
 */
const KEY = 'soldier.favicons'

export function faviconsEnabled(): boolean {
    try {
        return localStorage.getItem(KEY) !== '0'
    } catch {
        return true
    }
}

export function setFaviconsEnabled(enabled: boolean): void {
    try {
        if (enabled) localStorage.removeItem(KEY)
        else localStorage.setItem(KEY, '0')
    } catch {
        // Stockage indisponible : le réglage par défaut (activé) s'applique.
    }
}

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
