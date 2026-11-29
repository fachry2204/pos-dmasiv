const DATABASE_NAME = 'pos-dmasiv-offline';
const DATABASE_VERSION = 2;
const STORE_NAME = 'pending-transactions';
const SNAPSHOT_STORE = 'pos-snapshots';

function openDatabase() {
  if (typeof indexedDB === 'undefined') {
    return Promise.reject(new Error('Browser ini tidak mendukung penyimpanan buffer offline.'));
  }

  return new Promise((resolve, reject) => {
    const request = indexedDB.open(DATABASE_NAME, DATABASE_VERSION);
    request.onupgradeneeded = () => {
      const database = request.result;
      if (!database.objectStoreNames.contains(STORE_NAME)) {
        const store = database.createObjectStore(STORE_NAME, { keyPath: 'idempotencyKey' });
        store.createIndex('createdAt', 'createdAt', { unique: false });
      }
      if (!database.objectStoreNames.contains(SNAPSHOT_STORE)) {
        database.createObjectStore(SNAPSHOT_STORE, { keyPath: 'key' });
      }
    };
    request.onsuccess = () => resolve(request.result);
    request.onerror = () => reject(request.error || new Error('Database buffer tidak dapat dibuka.'));
    request.onblocked = () => reject(new Error('Database buffer sedang digunakan tab lain. Tutup tab POS lain lalu coba lagi.'));
  });
}

export async function savePendingTransaction(payload, userId, locationId) {
  const database = await openDatabase();
  const entry = {
    idempotencyKey: payload.idempotency_key,
    payload,
    userId: userId == null ? null : Number(userId),
    locationId: Number(locationId),
    status: 'pending',
    attempts: 0,
    lastError: null,
    createdAt: new Date().toISOString(),
  };

  return new Promise((resolve, reject) => {
    const transaction = database.transaction(STORE_NAME, 'readwrite');
    transaction.objectStore(STORE_NAME).put(entry);
    transaction.oncomplete = () => resolve(entry);
    transaction.onerror = () => reject(transaction.error || new Error('Transaksi buffer gagal disimpan.'));
    transaction.onabort = () => reject(transaction.error || new Error('Penyimpanan buffer dibatalkan.'));
  });
}

export async function listPendingTransactions() {
  const database = await openDatabase();
  return new Promise((resolve, reject) => {
    const transaction = database.transaction(STORE_NAME, 'readonly');
    const request = transaction.objectStore(STORE_NAME).getAll();
    request.onsuccess = () => {
      const entries = Array.isArray(request.result) ? request.result : [];
      entries.sort((a, b) => String(a.createdAt).localeCompare(String(b.createdAt)));
      resolve(entries);
    };
    request.onerror = () => reject(request.error || new Error('Buffer transaksi tidak dapat dibaca.'));
  });
}

export async function updatePendingTransaction(idempotencyKey, updates) {
  const database = await openDatabase();
  return new Promise((resolve, reject) => {
    const transaction = database.transaction(STORE_NAME, 'readwrite');
    const store = transaction.objectStore(STORE_NAME);
    const request = store.get(idempotencyKey);
    request.onsuccess = () => {
      if (!request.result) return;
      store.put({ ...request.result, ...updates });
    };
    request.onerror = () => reject(request.error || new Error('Data buffer tidak dapat diperbarui.'));
    transaction.oncomplete = () => resolve();
    transaction.onerror = () => reject(transaction.error || new Error('Pembaruan buffer gagal.'));
  });
}

export async function deletePendingTransaction(idempotencyKey) {
  const database = await openDatabase();
  return new Promise((resolve, reject) => {
    const transaction = database.transaction(STORE_NAME, 'readwrite');
    transaction.objectStore(STORE_NAME).delete(idempotencyKey);
    transaction.oncomplete = () => resolve();
    transaction.onerror = () => reject(transaction.error || new Error('Transaksi buffer tidak dapat dihapus.'));
  });
}

export async function savePosSnapshot(key, value) {
  const database = await openDatabase();
  return new Promise((resolve, reject) => {
    const transaction = database.transaction(SNAPSHOT_STORE, 'readwrite');
    transaction.objectStore(SNAPSHOT_STORE).put({
      key,
      value,
      updatedAt: new Date().toISOString(),
    });
    transaction.oncomplete = () => resolve();
    transaction.onerror = () => reject(transaction.error || new Error('Cache data POS gagal disimpan.'));
  });
}

export async function getPosSnapshot(key) {
  const database = await openDatabase();
  return new Promise((resolve, reject) => {
    const transaction = database.transaction(SNAPSHOT_STORE, 'readonly');
    const request = transaction.objectStore(SNAPSHOT_STORE).get(key);
    request.onsuccess = () => resolve(request.result?.value ?? null);
    request.onerror = () => reject(request.error || new Error('Cache data POS tidak dapat dibaca.'));
  });
}
