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
    if (entropie === 0) return { entropie, forceSegments: 0, forceLabel: '', forceColor: '#16283a', conseil: '' }
    if (entropie < 40) return { entropie, forceSegments: 1, forceLabel: 'Très faible', forceColor: '#ff5a64', conseil: 'Ajoutez des majuscules, chiffres et symboles.' }
    if (entropie < 60) return { entropie, forceSegments: 2, forceLabel: 'Faible', forceColor: '#ff8a50', conseil: 'Allongez votre master password.' }
    if (entropie < 80) return { entropie, forceSegments: 3, forceLabel: 'Moyen', forceColor: '#f2b544', conseil: 'Bon début, visez plus de 80 bits.' }
    if (entropie < 100) return { entropie, forceSegments: 4, forceLabel: 'Fort', forceColor: '#4fc3f7', conseil: 'Quelques caractères de plus pour "Très fort".' }
    return { entropie, forceSegments: 5, forceLabel: 'Très fort ✓', forceColor: '#3df5c0', conseil: 'Excellent ! Cryptographiquement solide.' }
}

export const MIN_MASTER_LENGTH = 10
