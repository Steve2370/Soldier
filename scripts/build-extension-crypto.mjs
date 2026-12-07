/**
 * Compile la bibliothèque zero-knowledge (resources/js/zk) en un module unique
 * pour l'extension Chrome, afin que le site et l'extension partagent exactement
 * le même code cryptographique.
 *
 * Usage : npm run build:extension-crypto -- ../../soldier-extension/lib/soldier-zk.js
 */
import { build } from 'esbuild'
import { createHash } from 'node:crypto'
import { readFile } from 'node:fs/promises'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const output = path.resolve(process.argv[2] ?? path.join(root, '..', '..', 'soldier-extension', 'lib', 'soldier-zk.js'))

await build({
    entryPoints: [path.join(root, 'resources/js/zk/index.ts')],
    outfile: output,
    bundle: true,
    format: 'esm',
    platform: 'browser',
    target: 'chrome116',
    // Lisible : le Chrome Web Store refuse le code obscurci et l'audit doit pouvoir le relire.
    minify: false,
    legalComments: 'inline',
    banner: { js: '// Généré depuis Soldier/resources/js/zk par scripts/build-extension-crypto.mjs — ne pas modifier à la main.' },
})

const digest = createHash('sha256').update(await readFile(output)).digest('hex')
console.log(`Bibliothèque zero-knowledge écrite dans ${output}\nSHA-256 : ${digest}`)
