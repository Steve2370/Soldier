/**
 * Verrouillage automatique : les clés de ce navigateur expirent après 15 minutes
 * sans activité. L'indicateur de la barre du haut affiche le temps restant ;
 * « Verrouiller » et la déconnexion effacent les clés immédiatement.
 */
import { AUTO_LOCK_MS } from '../zk/keystore'
import { currentUserId, forgetKeys, keyStore, lockVault } from './session'

const TOUCH_EVERY_MS = 20_000

export function initAutoLock(): void {
    // Toute déconnexion efface aussi les clés locales.
    document.querySelectorAll<HTMLFormElement>('form[action$="/deconnexion"]').forEach(form => {
        form.addEventListener('submit', event => {
            if (form.dataset.zkCleared) return
            event.preventDefault()
            forgetKeys().finally(() => {
                form.dataset.zkCleared = '1'
                form.submit()
            })
        })
    })

    const userId = currentUserId()
    if (userId === null) return


    const vaultPage = document.querySelector('meta[name="soldier-vault-page"]') !== null
    const label = document.getElementById('s-session-left')
    const bar = document.getElementById('s-session-bar')
    const status = document.querySelector<HTMLElement>('[data-zk-status]')
    const statusText = document.querySelector<HTMLElement>('[data-zk-status-text]')
    let lastTouch = 0
    let locked = false

    document.querySelectorAll<HTMLElement>('[data-zk-lock]').forEach(button => {
        button.addEventListener('click', () => {
            locked = true
            lockVault(true)
        })
    })

    const paint = async () => {
        const expires = await keyStore.expiresAt().catch(() => null)
        const left = expires === null ? 0 : Math.max(0, expires - Date.now())
        if (label) {
            const total = Math.floor(left / 1000)
            label.textContent = Math.floor(total / 60) + ':' + String(total % 60).padStart(2, '0')
        }
        if (bar) bar.style.transform = `scaleX(${(left / AUTO_LOCK_MS).toFixed(4)})`
        if (left === 0 && !locked) {
            locked = true
            status?.classList.remove('s-chip-ok')
            if (statusText) statusText.textContent = 'Coffre verrouillé'
            if (expires !== null || vaultPage) {
                // Délai écoulé : on efface et, sur une page du coffre, on redemande le master password.
                await keyStore.clear().catch(() => undefined)
                if (vaultPage) await lockVault(true)
            }
        }
    }

    const activity = () => {
        if (locked || Date.now() - lastTouch < TOUCH_EVERY_MS) return
        lastTouch = Date.now()
        keyStore.touch(userId).catch(() => undefined)
    }
    ;['mousedown', 'keydown', 'touchstart', 'scroll', 'click'].forEach(ev => document.addEventListener(ev, activity, { passive: true }))

    paint()
    setInterval(paint, 1000)
}
