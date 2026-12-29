import { fileURLToPath } from 'node:url'
import react from '@vitejs/plugin-react'
import { defineConfig } from 'vite'

// https://vite.dev/config/
export default defineConfig({
  devtools: {
    // Remove this `apply` property to enable devtools for build as well
    apply: 'serve',
  },
  plugins: [react()],
  resolve: {
    alias: { '@': fileURLToPath(new URL('./src', import.meta.url)) },
  },
  server: {
    proxy: {
      // `nginx` is the Docker service. The browser only talks to Vite, so API calls are same-origin.
      '/api': { target: 'http://nginx:80', changeOrigin: true },
      '/sanctum': { target: 'http://nginx:80', changeOrigin: true },
    },
    // Files edited on Windows send no change events into the container, so Vite has to look for changes itself.
    watch: { usePolling: true, interval: 1000 },
  },
  test: {
    environment: 'jsdom',
    globals: true,
  },
})
