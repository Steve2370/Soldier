import Alpine from 'alpinejs'
import { showToast } from './toast'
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
import { inscrirePasskey, connecterAvecPasskey } from './pages/passkey'
import { initEffects, scramble, crackTime } from './ui/effects'
import { initAutoLock } from './vault/lock'
import { showFlashedToast } from './vault/flash'

declare global {
    interface Window {
        Alpine: typeof Alpine
        showToast: typeof showToast
        settings: typeof settings
        avatarUpload: typeof avatarUpload
        inscrirePasskey: typeof inscrirePasskey
        connecterAvecPasskey: typeof connecterAvecPasskey
        soldierScramble: typeof scramble
        soldierCrackTime: typeof crackTime
    }
}

window.Alpine = Alpine
window.showToast = showToast
window.settings = settings
window.avatarUpload = avatarUpload
window.inscrirePasskey = inscrirePasskey
window.connecterAvecPasskey = connecterAvecPasskey
window.soldierScramble = scramble
window.soldierCrackTime = crackTime

// Composants du coffre : tout est déchiffré et chiffré dans ce navigateur.
Alpine.data('dashboard', dashboard)
Alpine.data('afficherService', afficherService)
Alpine.data('modifierService', modifierService)
Alpine.data('creerService', creerService)
Alpine.data('corbeille', corbeille)
Alpine.data('partage', partage)
Alpine.data('famille', famille)
Alpine.data('inscriptionForm', inscriptionForm)
Alpine.data('deverrouiller', deverrouiller)
Alpine.data('iconesSites', iconesSites)
Alpine.data('generateur', generateur)

window.addEventListener('toast', (e: Event) => {
    const detail = (e as CustomEvent).detail
    if (detail?.titre) {
        showToast(detail.type || 'info', detail.titre, detail.message || '', detail.duration || 5000)
    }
})

Alpine.start()

initEffects()
initAutoLock()
initProofForms()
showFlashedToast()
