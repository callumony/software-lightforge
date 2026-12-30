import { defineConfig } from 'vite';
export default defineConfig({ root: import.meta.dirname, base: '/', build: { outDir: '../../dist/ui', emptyOutDir: true, target: 'es2023', sourcemap: false }, oxc: { jsx: { runtime: 'automatic', importSource: 'preact' } } });
