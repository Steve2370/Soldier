/** Estimation simple de la robustesse d'un mot de passe (entropie de l'alphabet × longueur). */
export interface Strength {
    entropie: number
    forceSegments: number
    forceLabel: string
    forceColor: string
    conseil: string
}

export function strength(mdp: string): Strength {
    let alphabet = 0
    if (/[a-z]/.test(mdp)) alphabet += 26
    if (/[A-Z]/.test(mdp)) alphabet += 26
    if (/[0-9]/.test(mdp)) alphabet += 10
    if (/[^a-zA-Z0-9]/.test(mdp)) alphabet += 32
    const entropie = alphabet > 0 ? Math.round(mdp.length * Math.log2(alphabet)) : 0
    if (entropie === 0) return { entropie, forceSegments: 0, forceLabel: '', forceColor: 'var(--ligne)', conseil: '' }
    if (entropie < 40) return { entropie, forceSegments: 1, forceLabel: 'Très faible', forceColor: 'var(--danger)', conseil: 'Ajoutez des majuscules, chiffres et symboles.' }
    if (entropie < 60) return { entropie, forceSegments: 2, forceLabel: 'Faible', forceColor: 'var(--orange)', conseil: 'Allongez votre master password.' }
    if (entropie < 80) return { entropie, forceSegments: 3, forceLabel: 'Moyen', forceColor: 'var(--warning)', conseil: 'Bon début, visez plus de 80 bits.' }
    if (entropie < 100) return { entropie, forceSegments: 4, forceLabel: 'Fort', forceColor: 'var(--accent-bright)', conseil: 'Quelques caractères de plus pour "Très fort".' }
    return { entropie, forceSegments: 5, forceLabel: 'Très fort ✓', forceColor: 'var(--neon)', conseil: 'Excellent ! Cryptographiquement solide.' }
}

export const MIN_MASTER_LENGTH = 12

/** Raison du refus d'un nouveau master password, ou null. Seul ce navigateur peut le vérifier. */
export function weakMaster(password: string): string | null {
    if (password.length < MIN_MASTER_LENGTH) return `Le master password doit contenir au moins ${MIN_MASTER_LENGTH} caractères.`
    if (new Set(password.toLowerCase()).size < 5 || /^(?:0123456789|1234567890|abcdefghij|azertyuiop|qwertyuiop)/i.test(password)) {
        return 'Ce master password est trop facile à deviner. Essayez une phrase de plusieurs mots.'
    }
    return null
}
