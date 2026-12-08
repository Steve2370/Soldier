/**
 * Requêtes JSON vers le site (même origine, jeton CSRF de la page).
 * Les erreurs gardent le statut et le corps pour l'affichage des messages.
 */
export class HttpError extends Error {
    constructor(public readonly status: number, public readonly data: Record<string, unknown> = {}) {
        super(typeof data.message === 'string' ? data.message : `HTTP ${status}`)
        this.name = 'HttpError'
    }

    /** Premier message de validation Laravel (422) pour un champ, ou le message global. */
    field(name: string): string | null {
        const errors = this.data.errors as Record<string, string[]> | undefined
        return errors?.[name]?.[0] ?? null
    }

    firstMessage(fallback = 'Une erreur est survenue. Réessayez.'): string {
        const errors = this.data.errors as Record<string, string[]> | undefined
        const first = errors ? Object.values(errors)[0]?.[0] : null
        return first ?? (typeof this.data.message === 'string' && this.status !== 500 ? this.data.message : fallback)
    }
}

function csrf(): string {
    return (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement | null)?.content ?? ''
}

export async function api<T = Record<string, unknown>>(method: string, url: string, body?: unknown): Promise<T> {
    const res = await fetch(url, {
        method,
        credentials: 'same-origin',
        cache: 'no-store',
        headers: {
            'Accept': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-TOKEN': csrf(),
            ...(body === undefined ? {} : { 'Content-Type': 'application/json' }),
        },
        body: body === undefined ? undefined : JSON.stringify(body),
    })
    let data: Record<string, unknown> = {}
    try {
        data = await res.json()
    } catch {
        // Corps vide ou non JSON : seul le statut compte.
    }
    if (!res.ok) throw new HttpError(res.status, data)
    return data as T
}

export const get = <T>(url: string) => api<T>('GET', url)
export const post = <T>(url: string, body: unknown = {}) => api<T>('POST', url, body)
export const put = <T>(url: string, body: unknown) => api<T>('PUT', url, body)
export const patch = <T>(url: string, body: unknown = {}) => api<T>('PATCH', url, body)
export const del = <T>(url: string) => api<T>('DELETE', url)
