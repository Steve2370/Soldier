import { connecterAvecPasskey, inscrirePasskey } from '../pages/passkey'

/**
 * Petits comportements des pages, déclarés par des attributs « data- » :
 * la CSP interdit les gestionnaires écrits dans le HTML (onclick, oninput…).
 */
export function initControls(): void {
    document.addEventListener('click', event => {
        const target = event.target as HTMLElement
        if (target.closest('[data-passkey-login]')) void connecterAvecPasskey()
        if (target.closest('[data-passkey-register]')) void inscrirePasskey()
        if (target.closest('[data-close-details]')) target.closest('details')?.removeAttribute('open')

        const toggle = target.closest<HTMLElement>('[data-toggle-password]')
        if (toggle) {
            const id = toggle.dataset.togglePassword
            const input = (id ? document.getElementById(id) : toggle.previousElementSibling) as HTMLInputElement | null
            if (input) input.type = input.type === 'password' ? 'text' : 'password'
        }
    })

    document.querySelectorAll<HTMLInputElement>('[data-format-code]').forEach(input => {
        input.addEventListener('input', () => {
            input.value = input.value.toUpperCase().replace(/[^A-Z0-9-]/g, '').slice(0, 14)
        })
    })

    document.querySelectorAll<HTMLVideoElement>('.feature-video-wrap video').forEach(video => {
        video.addEventListener('error', () => {
            const fallback = video.parentElement?.querySelector<HTMLElement>('.video-fallback')
            if (fallback) {
                video.style.display = 'none'
                fallback.style.display = 'flex'
            }
        }, true)
    })
}
