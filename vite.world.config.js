import { defineConfig } from 'vite';

// Builds the People area's world map engine as a plain script, served like the other files in public/assets/js/vendor.
export default defineConfig({
    publicDir: false,
    // A library build leaves this for the consumer to set; the script runs in the browser as it is.
    define: { 'process.env.NODE_ENV': JSON.stringify('production') },
    build: {
        outDir: 'public/assets/js/vendor',
        emptyOutDir: false,
        sourcemap: false,
        lib: { entry: 'resources/js/motion/world-lib.js', name: 'HrWorldGlobeBundle', formats: ['iife'], fileName: () => 'world-globe.min.js' },
    },
});
