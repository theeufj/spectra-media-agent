// Only the archival HTTP tests use this build. Nothing is written under public/.
import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

export default defineConfig({
    publicDir: false,
    plugins: [react()],
    resolve: { alias: { '@': process.cwd() + '/resources/js' } },
    build: {
        outDir: 'docs/legacy-site/build',
        manifest: 'manifest.json',
        rollupOptions: {
            input: ['resources/js/visibleHomepage.js', 'resources/js/landingPageV2.jsx', 'resources/js/app.jsx'],
        },
    },
});
