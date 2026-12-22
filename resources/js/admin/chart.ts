import { dateLabel, ticks, valueLabel } from './scale'

interface Series {
    label: string
    points: { key: string; value: number }[]
    tone?: 'a' | 'b'
    group?: string
}

interface ChartData {
    series: Series[]
    money: string | null
}

const SVG = 'http://www.w3.org/2000/svg'
const TOP = 10
const BOTTOM = 26

function el(name: string, attributes: Record<string, string | number>, text?: string): SVGElement {
    const node = document.createElementNS(SVG, name)
    for (const [key, value] of Object.entries(attributes)) node.setAttribute(key, String(value))
    if (text !== undefined) node.textContent = text
    return node
}

function line(tag: string, text: string): HTMLElement {
    const node = document.createElement(tag)
    node.textContent = text
    return node
}

/** Courbe en SVG : survol à la souris ou aux flèches du clavier, valeurs dans un tableau dessous. */
function mount(root: HTMLElement): void {
    const { series, money } = JSON.parse(root.dataset.chart ?? '{}') as ChartData
    const plot = root.querySelector<HTMLElement>('[data-chart-plot]')
    const table = root.querySelector<HTMLElement>('[data-chart-table]')
    const select = root.querySelector<HTMLSelectElement>('[data-chart-select]')
    if (!plot || !table || !series.length) return

    let shown = series
    let index: number | null = null

    const draw = (): void => {
        const width = plot.clientWidth
        const height = plot.clientHeight
        if (!width) return
        const count = shown[0].points.length
        const marks = ticks(Math.max(...shown.flatMap(s => s.points.map(p => p.value))), money ? 100 : 1)
        const max = marks[marks.length - 1]
        const labels = marks.map(m => valueLabel(m, money))
        const left = Math.max(...labels.map(l => l.length)) * 6.7 + 12
        const right = 8
        const x = (i: number) => left + (count < 2 ? 0 : (i * (width - left - right)) / (count - 1))
        const y = (v: number) => TOP + (1 - v / max) * (height - TOP - BOTTOM)
        const svg = el('svg', { viewBox: `0 0 ${width} ${height}`, 'aria-hidden': 'true' })

        marks.forEach((m, i) => {
            svg.append(el('line', { class: 'grid', x1: left, x2: width - right, y1: y(m), y2: y(m) }))
            svg.append(el('text', { x: left - 8, y: y(m) + 4, 'text-anchor': 'end' }, labels[i]))
        })
        const every = Math.max(1, Math.ceil(count / Math.max(2, Math.floor((width - left) / 80))))
        for (let i = 0; i < count; i += every) {
            const anchor = i === 0 ? 'start' : x(i) > width - 30 ? 'end' : 'middle'
            svg.append(el('text', { x: x(i), y: height - 6, 'text-anchor': anchor }, dateLabel(shown[0].points[i].key)))
        }
        for (const s of shown) {
            const tone = `tone-${s.tone ?? 'a'}`
            const path = s.points.map((p, i) => `${i ? 'L' : 'M'}${x(i).toFixed(1)} ${y(p.value).toFixed(1)}`).join('')
            if (shown.length === 1) svg.append(el('path', { class: `area ${tone}`, d: `${path}L${x(count - 1)} ${y(0)}L${x(0)} ${y(0)}Z` }))
            svg.append(el('path', { class: `line ${tone}`, d: path }))
        }

        const nodes: Node[] = [svg]
        if (index !== null && index < count) {
            const i = index
            svg.append(el('line', { class: 'cross', x1: x(i), x2: x(i), y1: TOP, y2: height - BOTTOM }))
            const tip = document.createElement('div')
            tip.className = 'adm-tip'
            tip.append(line('p', dateLabel(shown[0].points[i].key, true)))
            for (const s of shown) {
                svg.append(el('circle', { class: `dot tone-${s.tone ?? 'a'}`, cx: x(i), cy: y(s.points[i].value), r: 5 }))
                tip.append(line('p', `${s.label} : ${valueLabel(s.points[i].value, money)}`))
            }
            tip.style.setProperty(x(i) > width / 2 ? 'right' : 'left', `${x(i) > width / 2 ? width - x(i) + 12 : x(i) + 12}px`)
            nodes.push(tip)
        }
        plot.replaceChildren(...nodes)
        plot.dataset.left = String(left)
    }

    const fillTable = (): void => {
        const node = document.createElement('table')
        node.className = 'adm-table'
        const head = document.createElement('tr')
        head.append(line('th', 'Date'), ...shown.map(s => line('th', s.label)))
        node.append(head)
        shown[0].points.forEach((p, i) => {
            const row = document.createElement('tr')
            row.append(line('td', dateLabel(p.key, true)), ...shown.map(s => line('td', valueLabel(s.points[i].value, money))))
            node.append(row)
        })
        table.replaceChildren(node)
    }

    const choose = (): void => {
        shown = select ? series.filter(s => s.group === select.value) : series
        index = null
        fillTable()
        draw()
    }

    const point = (i: number | null): void => {
        if (i === index) return
        index = i
        draw()
    }

    plot.addEventListener('pointermove', event => {
        const box = plot.getBoundingClientRect()
        const left = Number(plot.dataset.left ?? 0)
        const last = shown[0].points.length - 1
        const at = Math.round(((event.clientX - box.left - left) / (box.width - left - 8)) * last)
        point(Math.min(last, Math.max(0, at)))
    })
    plot.addEventListener('pointerleave', () => point(null))
    plot.addEventListener('blur', () => point(null))
    plot.addEventListener('keydown', event => {
        const step = { ArrowLeft: -1, ArrowRight: 1 }[event.key]
        if (!step) return
        event.preventDefault()
        const last = shown[0].points.length - 1
        point(Math.min(last, Math.max(0, (index ?? (step > 0 ? -1 : last + 1)) + step)))
    })
    select?.addEventListener('change', choose)
    new ResizeObserver(draw).observe(plot)
    choose()
}

export function initCharts(): void {
    document.querySelectorAll<HTMLElement>('[data-chart]').forEach(mount)
}
