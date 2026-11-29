const DB_NAME = 'pos-dmasiv-offline';
const DB_VERSION = 1;
const SETTINGS = 'settings';
const TRANSACTIONS = 'transactions';

let databasePromise;

function openDatabase() {
  if (databasePromise) return databasePromise;

  databasePromise = new Promise((resolve, reject) => {
    if (!('indexedDB' in window)) {
      reject(new Error('Browser ini tidak mendukung penyimpanan offline.'));
      return;
    }

    const request = indexedDB.open(DB_NAME, DB_VERSION);
    request.onupgradeneeded = () => {
      const database = request.result;
      if (!database.objectStoreNames.contains(SETTINGS)) {
        database.createObjectStore(SETTINGS, { keyPath: 'key' });
      }
      if (!database.objectStoreNames.contains(TRANSACTIONS)) {
        const store = database.createObjectStore(TRANSACTIONS, { keyPath: 'local_transaction_id' });
        store.createIndex('status', 'status', { unique: false });
        store.createIndex('created_at', 'created_at', { unique: false });
      }
    };
    request.onsuccess = () => resolve(request.result);
    request.onerror = () => reject(request.error || new Error('Gagal membuka database offline.'));
  });

  return databasePromise;
}

export async function getSetting(key) {
  const database = await openDatabase();
  return new Promise((resolve, reject) => {
    const request = database.transaction(SETTINGS, 'readonly').objectStore(SETTINGS).get(key);
    request.onsuccess = () => resolve(request.result?.value ?? null);
    request.onerror = () => reject(request.error);
  });
}

export async function setSetting(key, value) {
  const database = await openDatabase();
  return new Promise((resolve, reject) => {
    const transaction = database.transaction(SETTINGS, 'readwrite');
    transaction.objectStore(SETTINGS).put({ key, value });
    transaction.oncomplete = () => resolve(value);
    transaction.onerror = () => reject(transaction.error);
    transaction.onabort = () => reject(transaction.error || new Error('Penyimpanan offline dibatalkan.'));
  });
}

export async function saveOfflineCredentials(credentials) {
  await setSetting('credentials', credentials);
  if (credentials?.grant_token) await setSetting('offline_session_disabled', false);
  return credentials;
}

export async function disableOfflineSession() {
  return setSetting('offline_session_disabled', true);
}

export async function getOfflineCredentials() {
  return getSetting('credentials');
}

export async function saveOfflineBootstrap(bootstrap) {
  return setSetting('bootstrap', bootstrap);
}

export async function getOfflineBootstrap() {
  return getSetting('bootstrap');
}

export async function getOfflineSession() {
  const [credentials, bootstrap, disabled] = await Promise.all([
    getOfflineCredentials(),
    getOfflineBootstrap(),
    getSetting('offline_session_disabled'),
  ]);
  if (disabled === true) return null;

  if (!credentials?.device_uuid || !credentials?.device_token || !credentials?.grant_token || !bootstrap?.grant) {
    return null;
  }

  const expiresAt = new Date(bootstrap.grant.expires_at).getTime();
  if (!Number.isFinite(expiresAt) || expiresAt <= Date.now()) return null;

  return { credentials, bootstrap };
}

export async function createOfflineTransaction({ items, payments, channel, eventId = null }) {
  const database = await openDatabase();
  const localTransactionId = crypto.randomUUID();
  const createdAt = new Date().toISOString();

  return new Promise((resolve, reject) => {
    const transaction = database.transaction([SETTINGS, TRANSACTIONS], 'readwrite');
    const settings = transaction.objectStore(SETTINGS);
    const transactions = transaction.objectStore(TRANSACTIONS);
    const snapshotRequest = settings.get('bootstrap');

    let record = null;
    let validationError = null;

    snapshotRequest.onsuccess = () => {
      const bootstrap = snapshotRequest.result?.value;
      if (!bootstrap?.grant || new Date(bootstrap.grant.expires_at).getTime() <= Date.now()) {
        validationError = new Error('Offline grant sudah kedaluwarsa. Hubungkan perangkat ke server untuk memperbarui izin.');
        transaction.abort();
        return;
      }

      if (channel === 'event' && Number(bootstrap.grant.event?.id || 0) !== Number(eventId || 0)) {
        validationError = new Error('Event transaksi tidak sesuai dengan offline grant perangkat.');
        transaction.abort();
        return;
      }

      if (!Array.isArray(items) || items.length < 1 || !Array.isArray(payments) || payments.length < 1) {
        validationError = new Error('Keranjang dan pembayaran offline wajib diisi.');
        transaction.abort();
        return;
      }
      if (payments.some(payment => payment.method !== 'cash' || !Number.isFinite(Number(payment.amount)) || Number(payment.amount) < 0)) {
        validationError = new Error('Mode offline hanya menerima pembayaran tunai dengan nominal yang valid.');
        transaction.abort();
        return;
      }

      const nextBootstrap = structuredClone(bootstrap);
      const catalog = new Map(nextBootstrap.catalog.map(product => [Number(product.id), product]));
      const quantities = new Map();
      for (const line of items) {
        const productId = Number(line.product_id);
        const quantity = Number(line.quantity);
        if (!Number.isInteger(productId) || !Number.isInteger(quantity) || quantity < 1) {
          validationError = new Error('Jumlah produk pada transaksi offline tidak valid.');
          transaction.abort();
          return;
        }
        quantities.set(productId, (quantities.get(productId) || 0) + quantity);
      }

      for (const [productId, quantity] of quantities) {
        const product = catalog.get(productId);
        if (!product || Number(product.offline_quantity) < quantity) {
          validationError = new Error('Kuota offline produk tidak mencukupi: '+(product?.name || productId));
          transaction.abort();
          return;
        }
        product.offline_quantity = Number(product.offline_quantity) - quantity;
      }

      const lines = items.map(line => {
        const product = catalog.get(Number(line.product_id));
        const unitPrice = channel === 'event' && product.event_price !== null
          ? Number(product.event_price)
          : Number(product.selling_price);
        return {
          product_id: Number(line.product_id),
          name: product.name,
          sku: product.sku,
          unit: product.unit,
          quantity: Number(line.quantity),
          unit_price: unitPrice,
          line_total: unitPrice * Number(line.quantity),
        };
      });
      const subtotal = lines.reduce((sum, line) => sum + line.line_total, 0);
      const paid = payments.reduce((sum, payment) => sum + Number(payment.amount), 0);
      if (!Number.isFinite(paid) || paid < subtotal) {
        validationError = new Error('Jumlah pembayaran tunai masih kurang dari total transaksi.');
        transaction.abort();
        return;
      }

      record = {
        local_transaction_id: localTransactionId,
        idempotency_key: 'OFFLINE-'+localTransactionId,
        status: 'PENDING',
        created_at: createdAt,
        local_created_at: createdAt,
        channel,
        event_id: eventId,
        items: items.map(line => {
          const product = catalog.get(Number(line.product_id));
          const unitPrice = channel === 'event' && product.event_price !== null ? Number(product.event_price) : Number(product.selling_price);
          return { product_id: Number(line.product_id), quantity: Number(line.quantity), unit_price: unitPrice };
        }),
        lines,
        payments: payments.map(payment => ({ method: 'cash', amount: Number(payment.amount) })),
        subtotal,
        grand_total: subtotal,
        paid_amount: paid,
        change_amount: Math.max(0, paid - subtotal),
        receipt_code: 'OFF-'+localTransactionId.slice(0, 8).toUpperCase(),
        synced_at: null,
        server_sale_id: null,
        sync_error: null,
      };

      transactions.add(record);
      settings.put({ key: 'bootstrap', value: nextBootstrap });
    };

    transaction.oncomplete = () => resolve(record);
    transaction.onerror = () => reject(validationError || transaction.error || new Error('Gagal menyimpan transaksi offline.'));
    transaction.onabort = () => reject(validationError || transaction.error || new Error('Transaksi offline tidak tersimpan.'));
  });
}

export async function listOfflineTransactions() {
  const database = await openDatabase();
  return new Promise((resolve, reject) => {
    const request = database.transaction(TRANSACTIONS, 'readonly').objectStore(TRANSACTIONS).getAll();
    request.onsuccess = () => resolve((request.result || []).sort((a, b) => a.created_at.localeCompare(b.created_at)));
    request.onerror = () => reject(request.error);
  });
}

export async function countPendingOfflineTransactions() {
  const rows = await listOfflineTransactions();
  return rows.filter(row => ['PENDING', 'SYNCING', 'NEEDS_REVIEW'].includes(row.status)).length;
}

export async function updateOfflineTransaction(localTransactionId, changes) {
  const database = await openDatabase();
  return new Promise((resolve, reject) => {
    const store = database.transaction(TRANSACTIONS, 'readwrite').objectStore(TRANSACTIONS);
    const request = store.get(localTransactionId);
    request.onsuccess = () => {
      if (!request.result) {
        resolve(null);
        return;
      }
      store.put({ ...request.result, ...changes });
    };
    const transaction = store.transaction;
    transaction.oncomplete = () => resolve(true);
    transaction.onerror = () => reject(transaction.error);
    transaction.onabort = () => reject(transaction.error);
  });
}

export async function cleanupSyncedOfflineTransactions() {
  const database = await openDatabase();
  const cutoff = Date.now() - 30 * 24 * 60 * 60 * 1000;

  return new Promise((resolve, reject) => {
    const transaction = database.transaction(TRANSACTIONS, 'readwrite');
    const store = transaction.objectStore(TRANSACTIONS);
    const request = store.openCursor();
    let deleted = 0;

    request.onsuccess = () => {
      const cursor = request.result;
      if (!cursor) return;
      const row = cursor.value;
      if (row.status === 'SYNCED' && row.synced_at && new Date(row.synced_at).getTime() <= cutoff) {
        cursor.delete();
        deleted += 1;
      }
      cursor.continue();
    };

    transaction.oncomplete = () => resolve(deleted);
    transaction.onerror = () => reject(transaction.error);
  });
}

export async function syncPendingOfflineTransactions(api) {
  const credentials = await getOfflineCredentials();
  if (!credentials?.device_token || !credentials?.grant_token) return { synced: 0, pending: await countPendingOfflineTransactions(), needsReview: 0 };
  const allRows = await listOfflineTransactions();
  const interruptedCutoff = Date.now() - 2 * 60 * 1000;
  for (const row of allRows) {
    if (row.status === 'SYNCING' && row.sync_started_at && new Date(row.sync_started_at).getTime() <= interruptedCutoff) {
      await updateOfflineTransaction(row.local_transaction_id, {
        status: 'PENDING',
        sync_started_at: null,
        sync_error: 'Proses sinkronisasi sebelumnya terputus. Transaksi akan dicoba kembali.',
        next_retry_at: null,
      });
    }
  }
  const retryNow = Date.now();
  const rows = (await listOfflineTransactions()).filter(row =>
    row.status === 'PENDING' && (!row.next_retry_at || new Date(row.next_retry_at).getTime() <= retryNow)
  );
  let synced = 0;
  let needsReview = 0;

  for (const row of rows) {
    await updateOfflineTransaction(row.local_transaction_id, { status: 'SYNCING', sync_started_at: new Date().toISOString(), sync_error: null, next_retry_at: null });
    try {
      const { data } = await api.post('/offline/sync', {
        device_uuid: credentials.device_uuid,
        local_transaction_id: row.local_transaction_id,
        local_created_at: row.local_created_at,
        items: row.items,
        payments: row.payments,
      }, {
        headers: {
          'X-POS-Device-Token': credentials.device_token,
          'X-POS-Offline-Grant': credentials.grant_token,
        },
      });

      await updateOfflineTransaction(row.local_transaction_id, {
        status: 'SYNCED',
        sync_started_at: null,
        synced_at: new Date().toISOString(),
        server_sale_id: data.sale?.id || null,
        server_sale_number: data.sale?.sale_number || null,
        sync_error: null,
        next_retry_at: null,
        retry_count: 0,
      });
      synced += 1;
    } catch (error) {
      const status = error?.response?.status;
      if ([400, 401, 403, 404, 409, 410, 422].includes(status)) {
        await updateOfflineTransaction(row.local_transaction_id, {
          status: 'NEEDS_REVIEW',
          sync_started_at: null,
          sync_error: error?.response?.data?.message || 'Transaksi perlu ditinjau Admin.',
        });
        needsReview += 1;
        continue;
      }

      const retryCount = Number(row.retry_count || 0) + 1;
      const baseDelayMs = Math.min(5 * 60 * 1000, 1000 * (2 ** Math.min(retryCount - 1, 8)));
      const jitterMs = Math.floor(Math.random() * Math.min(5000, Math.max(250, baseDelayMs * 0.25)));
      await updateOfflineTransaction(row.local_transaction_id, {
        status: 'PENDING',
        sync_started_at: null,
        retry_count: retryCount,
        next_retry_at: new Date(Date.now() + baseDelayMs + jitterMs).toISOString(),
        sync_error: error?.response?.data?.message || 'Belum dapat tersinkronisasi. Akan dicoba kembali otomatis dengan jeda bertahap.',
      });
      break;
    }
  }

  await cleanupSyncedOfflineTransactions();
  const pending = await countPendingOfflineTransactions();
  if (credentials.device_id) {
    try {
      await api.post('/offline/devices/'+credentials.device_id+'/heartbeat', {
        pending_transactions_count: pending,
        last_sync_at: new Date().toISOString(),
      }, { headers: { 'X-POS-Device-Token': credentials.device_token } });
    } catch {
      // A failed heartbeat must never delete or discard local queue entries.
    }
  }
  const summary = { synced, pending, needsReview };
  window.dispatchEvent(new CustomEvent('pos:offline-sync', { detail: summary }));
  return summary;
}
