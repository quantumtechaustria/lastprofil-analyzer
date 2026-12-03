import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

// https://vitejs.dev/config/
export default defineConfig({
  plugins: [react()],
  server: {
    // Lokale API: PHP-Entwicklungsserver (siehe ENTWICKLUNG.md)
    proxy: {
      '/api': 'http://127.0.0.1:8081',
    },
  },
  worker: {
    format: 'es'
  },
  optimizeDeps: {
    exclude: ['lucide-react'],
  },
});
