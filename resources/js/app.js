import { createApp } from 'vue';
import App from './App.vue';
import router from './router';
import api from './lib/api';
import { cleanupSyncedOfflineTransactions, syncPendingOfflineTransactions } from './lib/offlineStore';
import '../css/app.css';

createApp(App).use(router).mount('#app');

if ('serviceWorker' in navigator) {
  window.addEventListener('load', () => {
    navigator.serviceWorker.register('/sw.js').catch(() => {
      // Offline transaction storage remains available if service worker registration is blocked.
    });
  });
}

let syncInFlight = null;

async function syncWhenOnline() {
  if (!navigator.onLine) return;
  if (syncInFlight) return syncInFlight;

  syncInFlight = (async () => {
    try {
      await cleanupSyncedOfflineTransactions();
      await syncPendingOfflineTransactions(api);
    } catch {
      // Keep local pending transactions intact; POS screens show their sync state.
    } finally {
      syncInFlight = null;
    }
  })();

  return syncInFlight;
}

window.addEventListener('online', syncWhenOnline);
window.addEventListener('load', syncWhenOnline);
window.addEventListener('focus', syncWhenOnline);
document.addEventListener('visibilitychange', () => {
  if (document.visibilityState === 'visible') syncWhenOnline();
});

// Retry pending transactions while the app remains open. The sync service respects
// each transaction's next_retry_at backoff and serializes requests within this tab.
window.setInterval(syncWhenOnline, 30_000);
