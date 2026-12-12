/* import react from '@vitejs/plugin-react'
import { defineConfig } from 'vite'

// https://vite.dev/config/
export default defineConfig({
  plugins: [react()],
})
 */

import react from '@vitejs/plugin-react';
import { defineConfig } from 'vite';

function pagesHtmlFallback() {
  return {
    name: 'pages-html-fallback',

    configureServer(server) {
      server.middlewares.use((req, res, next) => {
        const url = req.url?.split('?')[0];

        const applicationRoutes = [
          '/dashboard',
          '/browse-halls',
          '/bookings'
        ];

        if (applicationRoutes.includes(url)) {
          req.url = '/public/pages.html';
        }

        next();
      });
    }
  };
}

export default defineConfig({
  plugins: [react(), pagesHtmlFallback()]
});