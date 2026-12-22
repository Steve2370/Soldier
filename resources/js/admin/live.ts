import { nameCountries } from './countries'

const EVERY = 15_000
/** Sans geste pendant ce temps, on n'interroge plus le serveur : la page ne doit pas garder la session ouverte. */
const IDLE = 10 * 60_000

/** Page « En direct » : recharge sa partie vivante, sans recharger toute la page. */
export function initLive(): void {
    const zone = document.querySelector<HTMLElement>('[data-live]')
    if (!zone) return
    let lastGesture = Date.now()
    for (const gesture of ['pointermove', 'keydown', 'scroll']) {
        document.addEventListener(gesture, () => { lastGesture = Date.now() }, { passive: true })
    }

    const timer = setInterval(async () => {
        if (document.hidden || Date.now() - lastGesture > IDLE || zone.contains(document.activeElement)) return
        try {
            const response = await fetch(location.href, { headers: { Accept: 'text/html' }, redirect: 'error' })
            const page = response.ok ? new DOMParser().parseFromString(await response.text(), 'text/html') : null
            const fresh = page?.querySelector('[data-live]')
            if (!fresh) return clearInterval(timer)
            zone.replaceChildren(...fresh.childNodes)
            nameCountries(zone)
        } catch {
            // Réseau coupé ou session à reprouver (redirection) : on arrête, la page reste lisible.
            clearInterval(timer)
        }
    }, EVERY)
}
