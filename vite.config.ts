import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import react from '@vitejs/plugin-react';
import { VitePWA } from 'vite-plugin-pwa';
import { fileURLToPath, URL } from 'node:url';

export default defineConfig({
    build: {
        rollupOptions: {
            output: {
                manualChunks(id) {
                    const normalizedId = id.replaceAll('\\', '/');
                    if (
                        normalizedId.includes('/node_modules/react/') ||
                        normalizedId.includes('/node_modules/react-dom/') ||
                        normalizedId.includes('/node_modules/scheduler/') ||
                        normalizedId.includes('/node_modules/@inertiajs/')
                    ) {
                        return 'react-vendor';
                    }
                    if (id.includes('node_modules/recharts') || id.includes('node_modules/d3-')) {
                        return 'charts';
                    }
                    if (id.includes('node_modules/leaflet') || id.includes('node_modules/react-leaflet')) {
                        return 'maps';
                    }
                    if (id.includes('node_modules/@radix-ui') || id.includes('node_modules/lucide-react')) {
                        return 'ui-vendor';
                    }
                },
            },
        },
    },
    optimizeDeps: {
        exclude: [
            '@/Lib/jsx-dev-runtime',
            '@/Lib/jsx-runtime',
        ],
    },
    plugins: [
        laravel({
            input: 'resources/js/app.tsx',
            refresh: true,
        }),
        react({ jsxImportSource: '@/Lib' }),
        VitePWA({
            registerType: 'autoUpdate',
            injectRegister: null, 
            buildBase: '/build/',
            
            devOptions: {
                enabled: true,
                type: 'module',
            },
            
            includeAssets: ['icons/pwa/*.png'],
            manifest: {
                name: 'Mission-Lokal',
                short_name: 'Mission-Lokal',
                description: 'Barangay concern and response management',
                theme_color: '#0f766e',
                background_color: '#ffffff',
                display: 'standalone',
                start_url: '/feed',
                scope: '/', 
                icons: [
                    { src: '/icons/pwa/icon-192.png', sizes: '192x192', type: 'image/png' },
                    { src: '/icons/pwa/icon-512.png', sizes: '512x512', type: 'image/png' },
                ],
            },
            workbox: {
                inlineWorkboxRuntime: true, 
                navigateFallback: null, 
                // PHASE 9 FIX: Explicitly map the assets folder to the Laravel build output
                modifyURLPrefix: {
                    'assets/': '/build/assets/',
                },
                globPatterns: ['**/*.{js,css,html,ico,png,svg,woff2}'],
            },
        }),
    ],
    resolve: {
        alias: {
            '@': fileURLToPath(new URL('./resources/js', import.meta.url)),
        },
    },
});