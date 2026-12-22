/** Calculs des courbes, séparés du dessin pour être testés sans navigateur. */

const number = new Intl.NumberFormat('fr-CA', { maximumFractionDigits: 2 })

/** Graduations rondes de 0 jusqu'au-dessus du maximum (au moins 1). */
export function ticks(max: number, unit = 1): number[] {
    const top = Math.max(max / unit, 1)
    const rough = top / 4
    const power = 10 ** Math.floor(Math.log10(rough))
    const step = Math.max(([1, 2, 5, 10].find(n => n * power >= rough) ?? 10) * power, unit === 1 ? 1 : 0)
    const out: number[] = []
    for (let i = 0; i <= Math.ceil(top / step - 1e-9); i++) out.push(i * step * unit)
    return out
}

/** Date d'un point : « 2026-12 », « 2026-12-22 » ou « 2026-12-22T14:00 », déjà à l'heure de l'administration. */
export function dateLabel(key: string, long = false): string {
    const [day, hour] = key.split('T')
    const [y, m, d] = day.split('-').map(Number)
    const date = new Date(Date.UTC(y, m - 1, d || 1))
    const format = (options: Intl.DateTimeFormatOptions) => new Intl.DateTimeFormat('fr-CA', { timeZone: 'UTC', ...options }).format(date)
    if (!d) return format(long ? { month: 'long', year: 'numeric' } : { month: 'short' })
    if (hour) return long ? `${format({ weekday: 'long', day: 'numeric' })}, ${Number(hour.slice(0, 2))} h` : `${Number(hour.slice(0, 2))} h`
    return format(long ? { weekday: 'long', day: 'numeric', month: 'long' } : { day: 'numeric', month: 'short' })
}

/** Les montants arrivent en cents. */
export function valueLabel(value: number, money: string | null): string {
    if (!money) return number.format(value)
    return new Intl.NumberFormat('fr-CA', { style: 'currency', currency: money }).format(value / 100)
}
