<style nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
    .type-btn {
        display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 8px;
        min-height: 92px; padding: 12px 8px; border-radius: 12px;
        border: 1px solid var(--border);
        background: rgb(var(--c-champ) / 0.75);
        color: var(--text-secondary);
        cursor: pointer; transition: all 0.25s;
        font-family: var(--font-display);
        font-size: 0.72rem; letter-spacing: .03em;
    }
    .type-btn:hover {
        border-color: var(--accent);
        color: var(--text-fort);
        transform: translateY(-2px);
    }
    .type-btn-active {
        border-color: var(--accent-bright) !important;
        background: rgb(var(--c-accent) / 0.16) !important;
        color: var(--text-fort) !important;
        box-shadow: 0 0 24px rgb(var(--c-bleu) / .3), inset 0 0 0 1px rgb(var(--c-bleu) / .4);
    }
    .type-btn svg { transition: color 0.2s, filter 0.2s; }
    .type-btn-active svg { color: var(--accent-ultra); stroke: var(--accent-ultra); filter: drop-shadow(0 0 8px rgb(var(--c-bleu) / 1)); }
    .s-gen-btn {
        display: inline-flex; align-items: center; gap: 6px; min-height: 30px; padding: 0 12px;
        font-size: 0.7rem; color: var(--accent-ultra); background: rgb(var(--c-bleu) / 0.1);
        border: 1px solid rgb(var(--c-bleu) / 0.35); border-radius: 999px; cursor: pointer;
        font-family: var(--font-display); transition: all .2s;
    }
    .s-gen-btn:hover { background: rgb(var(--c-bleu) / 0.2); color: var(--text-fort); box-shadow: 0 0 16px rgb(var(--c-bleu) / .4); }
    @media (max-width: 560px) {
        form [style*="grid-template-columns: repeat(3, 1fr)"] { grid-template-columns: repeat(2, 1fr) !important; }
        form [style*="grid-template-columns: 1fr 1fr"], form [style*="grid-template-columns: 2fr 1fr"] { grid-template-columns: 1fr !important; }
    }
</style>
