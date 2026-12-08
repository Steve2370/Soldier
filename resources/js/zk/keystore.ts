/**
 * Garde les clés déverrouillées entre deux pages, sans jamais les rendre lisibles.
 *
 * Seules des CryptoKey NON exportables sont acceptées : un script peut s'en servir
 * tant que la page est ouverte, mais aucun code ne peut en extraire les octets.
 * Chaque enregistrement expire après une période d'inactivité.
 */

export const AUTO_LOCK_MS = 15 * 60 * 1000

const DB_NAME = 'soldier-zk'
const DB_VERSION = 1
const STORE = 'session'
const RECORD_ID = 'current'

interface StoredSession {
    id: typeof RECORD_ID
    userId: number
    kek: CryptoKey
    privateKey: CryptoKey | null
    expiresAt: number
}

export interface UnlockedKeys {
    kek: CryptoKey
    privateKey: CryptoKey | null
}

function request<T>(req: IDBRequest<T>): Promise<T> {
    return new Promise((resolve, reject) => {
        req.onsuccess = () => resolve(req.result)
        req.onerror = () => reject(req.error)
    })
}

export class KeyStore {
    private db: Promise<IDBDatabase> | null = null

    constructor(
        private readonly factory: IDBFactory = globalThis.indexedDB,
        private readonly now: () => number = () => Date.now(),
    ) {}

    private open(): Promise<IDBDatabase> {
        this.db ??= new Promise((resolve, reject) => {
            const req = this.factory.open(DB_NAME, DB_VERSION)
            req.onupgradeneeded = () => {
                if (!req.result.objectStoreNames.contains(STORE)) req.result.createObjectStore(STORE, { keyPath: 'id' })
            }
            req.onsuccess = () => resolve(req.result)
            req.onerror = () => reject(req.error)
        })
        return this.db
    }

    private async store(mode: IDBTransactionMode): Promise<IDBObjectStore> {
        return (await this.open()).transaction(STORE, mode).objectStore(STORE)
    }

    async save(userId: number, keys: UnlockedKeys, ttlMs = AUTO_LOCK_MS): Promise<void> {
        for (const key of [keys.kek, keys.privateKey]) {
            if (key && key.extractable) throw new Error('Refus de conserver une clé exportable.')
        }
        const record: StoredSession = { id: RECORD_ID, userId, kek: keys.kek, privateKey: keys.privateKey, expiresAt: this.now() + ttlMs }
        await request((await this.store('readwrite')).put(record))
    }

    /** Clés de cet utilisateur si elles n'ont pas expiré ; sinon efface tout et renvoie null. */
    async load(userId: number): Promise<UnlockedKeys | null> {
        const record = await request((await this.store('readonly')).get(RECORD_ID)) as StoredSession | undefined
        if (!record) return null
        if (record.userId !== userId || record.expiresAt <= this.now()) {
            await this.clear()
            return null
        }
        return { kek: record.kek, privateKey: record.privateKey }
    }

    /** Prolonge l'échéance après une activité ; sans effet si le coffre est déjà verrouillé. */
    async touch(userId: number, ttlMs = AUTO_LOCK_MS): Promise<boolean> {
        // Lecture et écriture dans la MÊME transaction : un verrouillage concurrent
        // (clear) ne peut pas être annulé par une prolongation lue juste avant.
        const store = await this.store('readwrite')
        const record = await request(store.get(RECORD_ID)) as StoredSession | undefined
        if (!record || record.userId !== userId || record.expiresAt <= this.now()) return false
        await request(store.put({ ...record, expiresAt: this.now() + ttlMs }))
        return true
    }

    async expiresAt(): Promise<number | null> {
        const record = await request((await this.store('readonly')).get(RECORD_ID)) as StoredSession | undefined
        return record?.expiresAt ?? null
    }

    async clear(): Promise<void> {
        await request((await this.store('readwrite')).delete(RECORD_ID))
    }
}
