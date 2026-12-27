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
          '/pass-it-on',
          '/notifications'
        ];

        if (applicationRoutes.includes(url)) {
          req.url = '/public/pages.html';
        } else if (url === '/admin' || url === '/admin/') {
          // Admin portal (its pages use #hash routes, e.g. /admin#users)
          req.url = '/src/AdminPortal/index.html';
        }

        next();
      });
    }
  };
}

// APIs: /api/* goes to the Apache site "client.backend" (rep app) and
// /admin-api/* to "admin.backend" (admin portal); see backend/setup/setup.sh.
// Going through the dev server keeps the session cookies first-party, so the
// browser sends them with every API call.
const clientApiTarget = process.env.CLIENT_API_TARGET ?? 'http://127.0.0.1';
const adminApiTarget = process.env.ADMIN_API_TARGET ?? 'http://127.0.0.1';

export default defineConfig({
  plugins: [react(), pagesHtmlFallback()],
  server: {
    proxy: {
      '/api': {
        target: clientApiTarget,
        headers: { host: 'client.backend' },
        rewrite: (path) => path.replace(/^\/api/, ''),
      },
      '/admin-api': {
        target: adminApiTarget,
        headers: { host: 'admin.backend' },
        rewrite: (path) => path.replace(/^\/admin-api/, '') || '/',
      },
    },
  },
});