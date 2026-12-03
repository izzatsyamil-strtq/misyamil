import { svelte } from '@sveltejs/vite-plugin-svelte'
import { defineConfig, loadEnv } from 'vite'

// https://vite.dev/config/
export default defineConfig(({ mode }) => {
  // The '' prefix also loads non-VITE_ keys such as BACKEND_URL. They are read here only
  // (Node side) and are never shipped to the browser.
  const env = loadEnv(mode, process.cwd(), '')
  const backendUrl = env.BACKEND_URL || 'http://localhost:8083'

  return {
    devtools: {
      // Remove this `apply` property to enable devtools for build as well
      apply: 'serve',
    },
    plugins: [svelte()],
    server: {
      proxy: {
        // Same origin for the browser: no CORS preflight. Do NOT rewrite the path,
        // the PHP gateway routes on /api/...
        '/api': { target: backendUrl, changeOrigin: true },
      },
    },
  }
})
