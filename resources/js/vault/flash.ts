import { showToast, type ToastType } from '../toast'

/**
 * Message à afficher sur la page suivante. Le serveur ne connaît pas le nom des
 * éléments (chiffré) : le navigateur garde lui-même le texte le temps d'une navigation.
 */
const KEY = 'soldier.flash'

export function flashToast(type: ToastType, titre: string, message = ''): void {
    try {
        sessionStorage.setItem(KEY, JSON.stringify({ type, titre, message }))
    } catch {
        // Stockage indisponible (navigation privée stricte) : le message est perdu, rien de plus.
    }
}

/** Message préparé par le serveur : lu dans un attribut, car la CSP interdit les scripts dans la page. */
export function showServerToast(): void {
    const raw = document.querySelector<HTMLElement>('[data-toast]')?.dataset.toast
    if (!raw) return
    try {
        const { type, titre, message, duration } = JSON.parse(raw)
        if (typeof titre === 'string') setTimeout(() => showToast(type ?? 'info', titre, message ?? '', duration ?? 5000), 300)
    } catch {
        // Ignoré : contenu illisible.
    }
}

export function showFlashedToast(): void {
    let raw: string | null = null
    try {
        raw = sessionStorage.getItem(KEY)
        sessionStorage.removeItem(KEY)
    } catch {
        return
    }
    if (!raw) return
    try {
        const { type, titre, message } = JSON.parse(raw)
        if (typeof titre === 'string') setTimeout(() => showToast(type ?? 'info', titre, message ?? ''), 300)
    } catch {
        // Ignoré : contenu illisible.
    }
}
