/** Fenêtre de confirmation de suppression (texte inséré sans HTML). */
export function confirmDanger(titre: string, detail: string, action = 'Supprimer'): Promise<boolean> {
    return new Promise(resolve => {
        document.getElementById('modal-confirmation')?.remove()
        const modal = document.createElement('div')
        modal.id = 'modal-confirmation'
        modal.setAttribute('role', 'dialog')
        modal.setAttribute('aria-modal', 'true')
        modal.style.cssText = 'position:fixed;inset:0;background:rgb(var(--c-base) / 0.82);backdrop-filter:blur(6px);z-index:999999;display:flex;align-items:center;justify-content:center;font-family:Audiowide,sans-serif;opacity:0;transition:opacity .2s ease'
        modal.innerHTML = `
            <div style="background:rgb(var(--c-carte) / 0.97);border:1px solid rgb(var(--c-rouge) / 0.45);border-radius:16px;box-shadow:0 0 50px rgb(var(--c-rouge) / 0.18),0 24px 60px var(--ombre);padding:28px;max-width:400px;width:calc(100% - 40px);">
                <div class="m-titre" style="color:var(--text-primary);font-size:1rem;margin-bottom:10px;"></div>
                <p class="m-detail" style="font-size:0.875rem;color:var(--text-secondary);margin-bottom:24px;line-height:1.65;"></p>
                <div style="display:flex;gap:10px;justify-content:flex-end;">
                    <button class="m-annuler" style="background:rgb(var(--c-bleu) / 0.06);color:var(--text-secondary);border:1px solid var(--border-bright);border-radius:9px;padding:10px 20px;font-size:0.85rem;cursor:pointer;font-family:Audiowide,sans-serif;">Annuler</button>
                    <button class="m-ok" style="background:rgb(var(--c-rouge) / 0.12);color:var(--danger);border:1px solid rgb(var(--c-rouge) / 0.35);border-radius:9px;padding:10px 20px;font-size:0.85rem;cursor:pointer;font-family:Audiowide,sans-serif;"></button>
                </div>
            </div>`
        ;(modal.querySelector('.m-titre') as HTMLElement).textContent = titre
        ;(modal.querySelector('.m-detail') as HTMLElement).textContent = detail
        ;(modal.querySelector('.m-ok') as HTMLElement).textContent = action
        const close = (value: boolean) => {
            modal.remove()
            resolve(value)
        }
        modal.querySelector('.m-annuler')?.addEventListener('click', () => close(false))
        modal.querySelector('.m-ok')?.addEventListener('click', () => close(true))
        modal.addEventListener('click', e => { if (e.target === modal) close(false) })
        document.body.appendChild(modal)
        requestAnimationFrame(() => requestAnimationFrame(() => { modal.style.opacity = '1' }))
        ;(modal.querySelector('.m-annuler') as HTMLElement).focus()
    })
}

/** Demande le master password avant une opération sensible. Il ne quitte pas ce navigateur. */
export function askMasterPassword(titre: string, detail: string): Promise<string | null> {
    return new Promise(resolve => {
        document.getElementById('modal-master')?.remove()
        const modal = document.createElement('div')
        modal.id = 'modal-master'
        modal.setAttribute('role', 'dialog')
        modal.setAttribute('aria-modal', 'true')
        modal.setAttribute('aria-labelledby', 'modal-master-titre')
        modal.style.cssText = 'position:fixed;inset:0;background:rgb(var(--c-base) / 0.82);backdrop-filter:blur(6px);z-index:999998;display:flex;align-items:center;justify-content:center'
        modal.innerHTML = `
            <form class="card" style="padding:28px;max-width:420px;width:calc(100% - 40px);">
                <div id="modal-master-titre" style="color:var(--text-primary);font-size:1rem;margin-bottom:10px;"></div>
                <p class="m-detail" style="font-size:0.85rem;color:var(--text-secondary);margin-bottom:16px;line-height:1.6;"></p>
                <label for="modal-master-champ">Master password</label>
                <input id="modal-master-champ" type="password" class="input" autocomplete="off" required style="margin:6px 0 20px;">
                <div style="display:flex;gap:10px;justify-content:flex-end;">
                    <button type="button" class="btn-secondary m-annuler">Annuler</button>
                    <button type="submit" class="btn-primary">Confirmer</button>
                </div>
            </form>`
        const field = modal.querySelector('input') as HTMLInputElement
        ;(modal.querySelector('#modal-master-titre') as HTMLElement).textContent = titre
        ;(modal.querySelector('.m-detail') as HTMLElement).textContent = detail
        const close = (value: string | null) => {
            field.value = ''
            modal.remove()
            resolve(value)
        }
        modal.querySelector('.m-annuler')?.addEventListener('click', () => close(null))
        modal.querySelector('form')?.addEventListener('submit', event => {
            event.preventDefault()
            close(field.value || null)
        })
        modal.addEventListener('keydown', event => { if (event.key === 'Escape') close(null) })
        document.body.appendChild(modal)
        field.focus()
    })
}
