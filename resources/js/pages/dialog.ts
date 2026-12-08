/** Fenêtre de confirmation de suppression (texte inséré sans HTML). */
export function confirmDanger(titre: string, detail: string, action = 'Supprimer'): Promise<boolean> {
    return new Promise(resolve => {
        document.getElementById('modal-confirmation')?.remove()
        const modal = document.createElement('div')
        modal.id = 'modal-confirmation'
        modal.setAttribute('role', 'dialog')
        modal.setAttribute('aria-modal', 'true')
        modal.style.cssText = 'position:fixed;inset:0;background:rgba(2,5,10,0.82);backdrop-filter:blur(6px);z-index:999999;display:flex;align-items:center;justify-content:center;font-family:Audiowide,sans-serif;opacity:0;transition:opacity .2s ease'
        modal.innerHTML = `
            <div style="background:rgba(6,14,22,0.97);border:1px solid rgba(255,90,100,0.45);border-radius:16px;box-shadow:0 0 50px rgba(255,90,100,0.18),0 24px 60px rgba(0,0,0,0.6);padding:28px;max-width:400px;width:calc(100% - 40px);">
                <div class="m-titre" style="color:#eef3f8;font-size:1rem;margin-bottom:10px;"></div>
                <p class="m-detail" style="font-size:0.875rem;color:#c3cedb;margin-bottom:24px;line-height:1.65;"></p>
                <div style="display:flex;gap:10px;justify-content:flex-end;">
                    <button class="m-annuler" style="background:rgba(79,195,247,0.06);color:#c3cedb;border:1px solid #2a4258;border-radius:9px;padding:10px 20px;font-size:0.85rem;cursor:pointer;font-family:Audiowide,sans-serif;">Annuler</button>
                    <button class="m-ok" style="background:rgba(255,90,100,0.12);color:#ff5a64;border:1px solid rgba(255,90,100,0.35);border-radius:9px;padding:10px 20px;font-size:0.85rem;cursor:pointer;font-family:Audiowide,sans-serif;"></button>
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
