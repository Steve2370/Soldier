/**
 * Règles du contenu des éléments, désormais appliquées dans le navigateur
 * (le serveur ne voit plus ni le nom, ni l'URL, ni les champs).
 */
import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { buildContent, buildDonnees, fieldValue, PayloadError, TYPES } from '../../resources/js/vault/payload'

describe('Contenu des éléments (portage de ElementPayload)', () => {
    it('connaît exactement les six types du serveur', () => {
        assert.deepEqual([...TYPES].sort(), ['autre', 'carte', 'cles', 'identite', 'login', 'note'])
    })

    it('ne garde que les champs du type, avec leurs alias', () => {
        const donnees = buildDonnees('cles', { serveur: 'srv', passphrase_ssh: 'pp', mot_de_passe: 'ignoré', inconnu: 'x' })
        assert.equal(donnees.serveur, 'srv')
        assert.equal(donnees.mot_de_passe, 'pp', 'passphrase_ssh est rangée dans mot_de_passe')
        assert.equal('inconnu' in donnees, false)
    })

    it('conserve le mot de passe laissé vide à la modification, mais vide les notes', () => {
        const previous = { label: 'A', url: 'https://a.example', donnees: { identifiant: 'id', mot_de_passe: 'ancien', notes: 'note' } }
        const content = buildContent('login', { label: 'B', url: '', identifiant: 'id', mot_de_passe: '', notes: '' }, previous)
        assert.equal(content.donnees.mot_de_passe, 'ancien')
        assert.equal(content.donnees.notes ?? null, null)
        assert.equal(content.url, null)
        assert.equal(content.label, 'B')
    })

    for (const [field, value] of [
        ['url', 'javascript:alert(1)'], ['url', 'file:///etc/passwd'], ['label', ''], ['label', 'x'.repeat(201)],
        ['port', '0'], ['port', '65536'], ['email', 'pas-un-email'],
    ] as const) {
        it(`refuse ${field} = ${value.slice(0, 20)}`, () => {
            assert.throws(() => buildContent('login', { label: 'Valide', [field]: value }), (e: unknown) => e instanceof PayloadError && field in e.errors)
        })
    }

    it('accepte les champs personnalisés valides et refuse les autres', () => {
        const ok = buildContent('login', { label: 'C', champs_personnels: [{ nom: 'Client', valeur: '12345' }] })
        assert.deepEqual(ok.donnees.champs_personnels, [{ nom: 'Client', valeur: '12345' }])
        assert.throws(() => buildContent('login', { label: 'C', champs_personnels: [{ nom: '', valeur: 'x' }] }), PayloadError)
    })

    it('préremplit les formulaires avec les alias', () => {
        const content = { label: 'SSH', url: null, donnees: { mot_de_passe: 'pp', port: 22 } }
        assert.equal(fieldValue('cles', content, 'passphrase_ssh'), 'pp')
        assert.equal(fieldValue('cles', content, 'port'), '22')
        assert.equal(fieldValue('cles', content, 'url'), '')
    })
})
