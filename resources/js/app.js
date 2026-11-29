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

async function syncWhenOnline() {
  try {
    await cleanupSyncedOfflineTransactions();
    await syncPendingOfflineTransactions(api);
  } catch {
    // Keep local pending transactions intact; POS screens show their sync state.
  }
}

window.addEventListener('online', syncWhenOnline);
window.addEventListener('load', syncWhenOnline);
