/**
 * Contenu d'un élément, construit dans le navigateur avant chiffrement.
 * Portage de App\Services\Coffre\ElementPayload et des règles de StoreElementRequest :
 * le serveur ne voit plus ces champs, c'est donc ici qu'ils sont vérifiés.
 */
import schemas from './payload-schemas.json'
import type { ElementContent } from '../zk/vault'

interface Schema {
    fields: Record<string, unknown>
    aliases?: Record<string, string>
    preserve_blank?: string[]
}

export const SCHEMAS = schemas as Record<string, Schema>
export const TYPES = Object.keys(SCHEMAS)

export type FormInput = Record<string, unknown>

/** Longueurs maximales (caractères), identiques aux anciennes règles serveur. */
const MAX: Record<string, number> = {
    label: 200, url: 500, identifiant: 255, mot_de_passe: 1000, passphrase_ssh: 1000, totp_secret: 255,
    numero: 30, titulaire: 255, expiration: 10, cvv: 10, code_pin: 20, prenom: 255, nom: 255, email: 255,
    telephone: 30, adresse: 500, passeport: 100, serveur: 255, username: 255, cle_privee: 10000,
    notes: 5000, contenu: 50000,
}

export class PayloadError extends Error {
    constructor(public readonly errors: Record<string, string>) {
        super(Object.values(errors)[0] ?? 'Données invalides.')
        this.name = 'PayloadError'
    }
}

function blank(value: unknown): boolean {
    return value === null || value === undefined || value === ''
}

/** Même logique que ElementPayload::build() : champs connus, alias, valeurs conservées si vides. */
export function buildDonnees(type: string, input: FormInput, previous: Record<string, unknown> = {}): Record<string, unknown> {
    const schema = SCHEMAS[type]
    if (!schema) throw new PayloadError({ type: 'Type invalide.' })
    const payload: Record<string, unknown> = {}
    for (const [stored, fallback] of Object.entries(schema.fields)) {
        const field = schema.aliases?.[stored] ?? stored
        if (!(field in input)) {
            payload[stored] = previous[stored] ?? fallback
            continue
        }
        const value = input[field]
        const keep = (schema.preserve_blank ?? []).includes(stored) && blank(value)
        payload[stored] = keep ? (previous[stored] ?? fallback) : (value ?? fallback)
    }
    return Object.fromEntries(Object.entries(payload).filter(([, v]) => v !== null && v !== undefined))
}

function validUrl(value: string): boolean {
    try {
        const url = new URL(value)
        return url.protocol === 'http:' || url.protocol === 'https:'
    } catch {
        return false
    }
}

/** Valide la saisie et renvoie le contenu à chiffrer (nom, URL, données). */
export function buildContent(type: string, input: FormInput, previous: ElementContent | null = null): ElementContent {
    const errors: Record<string, string> = {}
    if (!SCHEMAS[type]) errors.type = 'Type invalide.'

    const label = typeof input.label === 'string' ? input.label.trim() : ''
    if (!label) errors.label = 'Le nom est obligatoire.'

    const rawUrl = typeof input.url === 'string' ? input.url.trim() : ''
    const url = rawUrl === '' ? null : rawUrl
    if (url !== null && !validUrl(url)) errors.url = 'L\'URL n\'est pas valide. Exemple : https://github.com'

    for (const [field, max] of Object.entries(MAX)) {
        const value = field === 'label' ? label : field === 'url' ? rawUrl : input[field]
        if (typeof value === 'string' && [...value].length > max) {
            errors[field] = field === 'label' ? 'Le nom ne doit pas dépasser 200 caractères.' : `Ce champ ne doit pas dépasser ${max} caractères.`
        }
    }
    if (typeof input.email === 'string' && input.email !== '' && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(input.email)) {
        errors.email = 'L\'adresse email n\'est pas valide.'
    }
    if (!blank(input.port)) {
        const port = Number(input.port)
        if (!Number.isInteger(port) || port < 1 || port > 65535) errors.port = 'Port invalide (1 à 65535).'
        else input = { ...input, port }
    }
    if (Array.isArray(input.champs_personnels)) {
        const champs = input.champs_personnels as { nom?: unknown; valeur?: unknown }[]
        if (champs.length > 50 || champs.some(c => typeof c?.nom !== 'string' || c.nom === '' || c.nom.length > 100
            || (c.valeur !== null && typeof c.valeur !== 'string') || (typeof c.valeur === 'string' && c.valeur.length > 5000))) {
            errors.champs_personnels = 'Champs personnalisés invalides.'
        }
    }
    if (Object.keys(errors).length > 0) throw new PayloadError(errors)

    const sansVides = Object.fromEntries(Object.entries(input).map(([k, v]) => [k, v === '' ? null : v]))
    return {
        label,
        url,
        donnees: buildDonnees(type, sansVides, previous?.donnees ?? {}),
    }
}

/** Valeurs d'un formulaire HTML, sans les champs techniques. */
export function formInput(form: HTMLFormElement): FormInput {
    const input: FormInput = {}
    for (const [name, value] of new FormData(form).entries()) {
        if (name.startsWith('_') || typeof value !== 'string') continue
        input[name] = value
    }
    return input
}

/** Valeur d'un champ du formulaire pour un contenu déchiffré (alias inclus). */
export function fieldValue(type: string, content: ElementContent, field: string): string {
    if (field === 'label') return content.label
    if (field === 'url') return content.url ?? ''
    const schema = SCHEMAS[type]
    const stored = Object.entries(schema?.aliases ?? {}).find(([, alias]) => alias === field)?.[0] ?? field
    const value = content.donnees[stored]
    return value === null || value === undefined ? '' : String(value)
}
