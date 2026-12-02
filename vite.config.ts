import { fileURLToPath } from 'node:url'
import { defineConfig } from 'vite'
import react from '@vitejs/plugin-react'
import tailwindcss from '@tailwindcss/vite'

// The application backend is the PHP API on 127.0.0.1:4237 (start-cms sets this explicitly too).
// Overridable so a second Vite instance (E2E tests, or the Node reference via start.bat on 4000)
// proxies to its own backend instead.
const apiProxyTarget = process.env.VITE_API_PROXY_TARGET ?? 'http://127.0.0.1:4237'

const fromRoot = (path: string) => fileURLToPath(new URL(path, import.meta.url))

export default defineConfig({
  plugins: [react(), tailwindcss()],
  server: {
    // The dev server must only ever serve the frontend. Without this it hands out any file under
    // the project root (private uploads in backend-php/storage-*, logs, SQL dumps, backups,
    // source) to anything that can reach it, including through the XAMPP reverse proxy.
    fs: {
      strict: true,
      allow: [fromRoot('./src'), fromRoot('./public'), fromRoot('./node_modules'), fromRoot('./index.html')],
      deny: [
        '.env', '.env.*', '*.{crt,pem,key}', '**/.git/**',
        '**/backend-php/**', '**/server/**', '**/logs/**', '**/backups/**', '**/.local-run/**',
        '**/reference-export/**', '**/database/**', '**/*.sql', '**/*.zip', '**/*.log',
      ],
    },
    proxy: {
      '/api': {
        target: apiProxyTarget,
        changeOrigin: true,
      },
      '/files': {
        target: apiProxyTarget,
        changeOrigin: true,
      },
    },
  },
})
