/* import react from '@vitejs/plugin-react'
import { defineConfig } from 'vite'

// https://vite.dev/config/
export default defineConfig({
  plugins: [react()],
})
 */

import react from '@vitejs/plugin-react';
import { defineConfig } from 'vite';
import process from 'node:process';

function pagesHtmlFallback() {
  return {
    name: 'pages-html-fallback',

    configureServer(server) {
      server.middlewares.use((req, res, next) => {
        const url = req.url?.split('?')[0];

        const applicationRoutes = [
          '/dashboard',
          '/browse-halls',
          '/bookings',
          '/notifications'
        ];

        if (applicationRoutes.includes(url)) {
          req.url = '/public/pages.html';
        }

        next();
      });
    }
  };
}

// Client API: /api/* is forwarded to the Apache site "client.backend"
// (backend/setup/setup.sh). Going through the dev server keeps the session
// cookie first-party, so the browser sends it with every API call.
const clientApiTarget = process.env.CLIENT_API_TARGET ?? 'http://127.0.0.1';

export default defineConfig({
  plugins: [react(), pagesHtmlFallback()],
  server: {
    proxy: {
      '/api': {
        target: clientApiTarget,
        headers: { host: 'client.backend' },
        rewrite: (path) => path.replace(/^\/api/, ''),
      },
    },
  },
});