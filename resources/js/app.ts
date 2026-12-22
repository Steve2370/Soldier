// Version d'Alpine sans évaluation de code (eval) : la CSP n'autorise que nos fichiers.
import Alpine from '@alpinejs/csp'
import { showToast } from './toast'
import { adminDashboard } from './pages/admin'
import { dashboard } from './pages/dashboard'
import { afficherService } from './pages/afficher'
import { modifierService } from './pages/modifier'
import { generateur } from './pages/generateur'
import { settings, avatarUpload, initProofForms, iconesSites } from './pages/settings'
import { partage } from './pages/partage'
import { creerService } from './pages/creer'
import { corbeille } from './pages/corbeille'
import { famille } from './pages/famille'
import { inscriptionForm } from './pages/inscription'
import { deverrouiller } from './pages/deverrouiller'
import { initControls } from './ui/controls'
import { initEffects } from './ui/effects'
import { initAutoLock } from './vault/lock'
import { showFlashedToast, showServerToast } from './vault/flash'

declare global {
    interface Window {
        Alpine: typeof Alpine
    }
}

window.Alpine = Alpine

/** Composant dont les données viennent du serveur, en JSON dans l'attribut data-props. */
function withProps<T>(component: (props: T) => object) {
    return function (this: { $el: HTMLElement }) {
        return component(JSON.parse(this.$el.dataset.props ?? '{}') as T)
    }
}

// Composants du coffre : tout est déchiffré et chiffré dans ce navigateur.
Alpine.data('dashboard', dashboard)
Alpine.data('afficherService', afficherService)
Alpine.data('modifierService', modifierService)
Alpine.data('creerService', withProps(creerService))
Alpine.data('corbeille', corbeille)
Alpine.data('partage', withProps(partage))
Alpine.data('famille', withProps(famille))
Alpine.data('inscriptionForm', inscriptionForm)
Alpine.data('deverrouiller', withProps(deverrouiller))
Alpine.data('iconesSites', iconesSites)
Alpine.data('generateur', generateur)
Alpine.data('settings', settings)
Alpine.data('avatarUpload', avatarUpload)
Alpine.data('adminDashboard', withProps(adminDashboard))

window.addEventListener('toast', (e: Event) => {
    const detail = (e as CustomEvent).detail
    if (detail?.titre) {
        showToast(detail.type || 'info', detail.titre, detail.message || '', detail.duration || 5000)
    }
})

Alpine.start()

initControls()
initEffects()
initAutoLock()
initProofForms()
showServerToast()
showFlashedToast()
