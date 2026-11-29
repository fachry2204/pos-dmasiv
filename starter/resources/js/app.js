import { createApp } from 'vue';
import App from './App.vue';
import router from './router';
import '../css/app.css';

createApp(App).use(router).mount('#app');

if (import.meta.env.PROD && 'serviceWorker' in navigator) {
  window.addEventListener('load', () => {
    navigator.serviceWorker.register('/sw.js').catch(() => {
      // Offline transaction buffering remains available while this page is open.
    });
  });
}
