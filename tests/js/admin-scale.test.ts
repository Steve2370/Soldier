import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { dateLabel, ticks, valueLabel } from '../../resources/js/admin/scale'

const plain = (text: string) => text.replace(/[\u00a0\u202f]/g, ' ')

describe('Courbes de l’administration', () => {
    it('gradue en nombres ronds, entiers, jusqu’au-dessus du maximum', () => {
        assert.deepEqual(ticks(0), [0, 1])
        assert.deepEqual(ticks(3), [0, 1, 2, 3])
        assert.deepEqual(ticks(82), [0, 50, 100])
        for (const max of [1, 7, 10, 19, 99, 101, 12345]) {
            const marks = ticks(max)
            assert.ok(marks[marks.length - 1] >= max && marks.length <= 6 && marks.every(Number.isInteger), `${max}: ${marks}`)
        }
    })

    it('gradue l’argent en dollars', () => {
        assert.deepEqual(ticks(798, 100), [0, 200, 400, 600, 800])
        assert.equal(plain(valueLabel(1234567, 'CAD')), '12 345,67 $')
    })

    it('n’avance ni ne recule d’un jour selon le fuseau du navigateur', () => {
        assert.match(dateLabel('2026-12-01', true), /mardi 1 décembre/)
        assert.equal(plain(dateLabel('2026-12-22T09:00')), '9 h')
        assert.match(dateLabel('2026-12', true), /décembre 2026/)
    })
})
