/**
 * Vite configuration file
 * Configures the build tool and development server
 */

import { defineConfig } from 'vite';
import vue from '@vitejs/plugin-vue';
import path from 'path';

export default defineConfig({
  // Enable Vue 3 single-file component support
  plugins: [
    vue({
      template: {
        compilerOptions: {
          // <altcha-widget> is a native custom element (from the "altcha" package), not a Vue component
          isCustomElement: (tag) => tag === 'altcha-widget',
        },
      },
    }),
  ],
  resolve: {
    alias: {
      // Allow '@' as shorthand for './src' in imports
      '@': path.resolve(__dirname, './src'),
    },
  },
});
