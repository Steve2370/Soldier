/** Tableau de bord d'administration : onglets et graphiques en barres. */
interface Barre {
    label: string
    value: number
}

interface AlpineMagics {
    $nextTick(callback: () => void): void
    $watch(property: string, callback: (value: string) => void): void
}

function dessinerBarres(canvas: HTMLElement | null, donnees: Barre[], couleur: string): void {
    if (!(canvas instanceof HTMLCanvasElement) || !donnees.length || !canvas.clientWidth) return
    const ctx = canvas.getContext('2d')
    if (!ctx) return
    canvas.width = canvas.clientWidth * devicePixelRatio
    canvas.height = canvas.clientHeight * devicePixelRatio
    ctx.scale(devicePixelRatio, devicePixelRatio)
    const max = Math.max(...donnees.map(item => item.value), 1)
    const zoneLargeur = canvas.clientWidth / donnees.length
    const zoneHauteur = canvas.clientHeight - 30
    const reduit = window.matchMedia('(prefers-reduced-motion: reduce)').matches
    const debut = performance.now()

    const peindre = (maintenant: number): void => {
        const t = reduit ? 1 : Math.min(1, (maintenant - debut) / 900)
        const progression = 1 - Math.pow(1 - t, 3)
        ctx.clearRect(0, 0, canvas.clientWidth, canvas.clientHeight)
        ctx.strokeStyle = 'rgba(79,195,247,0.08)'
        for (let i = 0; i <= 4; i++) {
            const ligne = 5 + (zoneHauteur / 4) * i
            ctx.beginPath()
            ctx.moveTo(0, ligne)
            ctx.lineTo(canvas.clientWidth, ligne)
            ctx.stroke()
        }
        donnees.forEach((item, index) => {
            const barreHauteur = (item.value / max) * zoneHauteur * progression
            const x = index * zoneLargeur + zoneLargeur * 0.2
            const y = zoneHauteur - barreHauteur + 5
            const degrade = ctx.createLinearGradient(0, y, 0, zoneHauteur + 5)
            degrade.addColorStop(0, couleur)
            degrade.addColorStop(1, 'rgba(79,195,247,0.08)')
            ctx.shadowColor = couleur
            ctx.shadowBlur = 10
            ctx.fillStyle = degrade
            ctx.fillRect(x, y, zoneLargeur * 0.6, barreHauteur)
            ctx.shadowBlur = 0
            const pas = Math.max(1, Math.ceil(42 / zoneLargeur))
            if (index % pas === 0) {
                ctx.fillStyle = '#8fa2b8'
                ctx.font = '10px "DM Mono", monospace'
                ctx.textAlign = 'center'
                ctx.fillText(item.label, x + zoneLargeur * 0.3, canvas.clientHeight - 8)
            }
        })
        if (t < 1) requestAnimationFrame(peindre)
    }
    requestAnimationFrame(peindre)
}

export function adminDashboard(donnees: { tab: string; inscriptions: Barre[]; actions: Barre[] }) {
    return {
        tab: donnees.tab,

        init(): void {
            const magics = this as unknown as AlpineMagics
            magics.$nextTick(() => this.initCharts())
            magics.$watch('tab', valeur => { if (valeur === 'overview') magics.$nextTick(() => this.initCharts()) })
        },

        initCharts(): void {
            dessinerBarres(document.getElementById('inscriptionsChart'), donnees.inscriptions, '#4fc3f7')
            dessinerBarres(document.getElementById('actionsChart'), donnees.actions, '#3df5c0')
        },
    }
}
