import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import vue from '@vitejs/plugin-vue';

export default defineConfig({
  plugins: [
    laravel({
      input: ['starter/resources/css/app.css', 'starter/resources/js/app.js'],
      refresh: ['starter/resources/**'],
    }),
    vue(),
  ],
});
