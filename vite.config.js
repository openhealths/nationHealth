import { existsSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';
import tailwindcss from '@tailwindcss/vite'
import laravel, { refreshPaths } from 'laravel-vite-plugin';

// CI has no access to the internal ui-library repository, so React pages are built only when the submodule is present
const hasUiLibrary = existsSync(
    fileURLToPath(new URL('./modules/ui-library/package.json', import.meta.url))
);

if (!hasUiLibrary) {
    console.warn('React pages are skipped: run "git submodule update --init" to load modules/ui-library.');
}

export default defineConfig({
    resolve: {
        alias: {
            '@ui': fileURLToPath(new URL('./modules/ui-library/src', import.meta.url)),
        },
    },
    plugins: [
        react(),
        tailwindcss(),
        laravel({
            input: [
                'resources/css/app.css',
                'resources/css/style.css',
                'resources/css/home.css',

                'resources/js/app.js',
                'resources/js/echo.js',
                'resources/js/responsive.js',
                'resources/js/base.js',
                'resources/js/home.js',
                ...(hasUiLibrary ? ['resources/js/react.jsx'] : []),
            ],
            refresh: [
                ...refreshPaths,
                'app/Livewire/**',
                'resources/images/**'
            ],
        }),
    ],
});
