/**
 * Thème clair ou sombre. Le choix est gardé un an dans un cookie lu par le serveur
 * (App\Helpers\Theme) : la page arrive déjà dans la bonne couleur.
 */
export function initTheme(): void {
    const button = document.querySelector<HTMLButtonElement>('[data-theme-toggle]')
    button?.addEventListener('click', () => {
        const theme = document.documentElement.dataset.theme === 'clair' ? 'sombre' : 'clair'
        document.documentElement.dataset.theme = theme
        button.setAttribute('aria-pressed', String(theme === 'clair'))
        document.querySelector('meta[name="theme-color"]')?.setAttribute('content', getComputedStyle(document.body).backgroundColor)
        const secure = location.protocol === 'https:' ? '; Secure' : ''
        document.cookie = `soldier-theme=${theme}; Path=/; Max-Age=31536000; SameSite=Lax${secure}`
    })
}
