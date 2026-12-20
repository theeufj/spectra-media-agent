import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import react from '@vitejs/plugin-react';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/js/app.jsx', 'resources/js/visibleHomepage.js', 'resources/js/landingPageV2.jsx'],
            refresh: true,
        }),
        react(),
    ],
});
