/**
 * Icônes des sites : activées par défaut (choix du 8 déc. 2026), désactivables
 * par navigateur, et toujours limitées au domaine (jamais le chemin ni le nom).
 */
import assert from 'node:assert/strict'
import { beforeEach, describe, it } from 'node:test'
import { faviconFor, faviconsEnabled, setFaviconsEnabled } from '../../resources/js/vault/favicon'

const store = new Map<string, string>()
;(globalThis as { localStorage?: unknown }).localStorage = {
    getItem: (k: string) => store.get(k) ?? null,
    setItem: (k: string, v: string) => void store.set(k, String(v)),
    removeItem: (k: string) => void store.delete(k),
}

describe('Icônes des sites', () => {
    beforeEach(() => store.clear())

    it('sont activées par défaut', () => {
        assert.equal(faviconsEnabled(), true)
        assert.equal(faviconFor('https://www.laughtube.ca/compte?x=1'), '/favicon?domain=www.laughtube.ca')
    })

    it('restent activées pour qui les avait déjà activées', () => {
        store.set('soldier.favicons', '1')
        assert.equal(faviconsEnabled(), true)
    })

    it('se coupent et se réactivent dans ce navigateur', () => {
        setFaviconsEnabled(false)
        assert.equal(faviconsEnabled(), false)
        assert.equal(faviconFor('https://github.com'), '')
        setFaviconsEnabled(true)
        assert.equal(faviconsEnabled(), true)
    })

    it("n'envoient rien pour une URL absente ou invalide", () => {
        assert.equal(faviconFor(null), '')
        assert.equal(faviconFor('pas une url'), '')
    })
})
