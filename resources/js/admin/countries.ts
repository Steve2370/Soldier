/** Codes pays (« CA ») remplacés par leur nom français, donné par le navigateur. */
export function nameCountries(root: ParentNode): void {
    const names = new Intl.DisplayNames(['fr'], { type: 'region' })
    root.querySelectorAll<HTMLElement>('[data-country]').forEach(node => {
        const code = node.dataset.country ?? ''
        if (/^[A-Z]{2}$/.test(code)) node.textContent = names.of(code) ?? code
    })
}
