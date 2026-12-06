import { defineConfig } from "vite";
import laravel from "laravel-vite-plugin";
import tailwindcss from "@tailwindcss/vite";
import react from "@vitejs/plugin-react";

export default defineConfig({
    plugins: [
        laravel({
            input: ["resources/css/app.css", "resources/js/app.jsx"],
            refresh: true,
        }),
        tailwindcss(),
        react(),
    ],
    build: {
        rollupOptions: {
            output: {
                manualChunks: (id) => {
                    if (!id.includes("node_modules")) return undefined;

                    if (id.includes("react") || id.includes("react-dom")) {
                        return "vendor-react";
                    }
                    if (id.includes("react-router-dom")) {
                        return "vendor-router";
                    }
                    if (
                        id.includes("framer-motion") ||
                        id.includes("lucide-react") ||
                        id.includes("recharts")
                    ) {
                        return "vendor-ui";
                    }
                    if (
                        id.includes("firebase") ||
                        id.includes("jspdf") ||
                        id.includes("leaflet") ||
                        id.includes("pusher-js")
                    ) {
                        return "vendor-heavy";
                    }
                    return "vendor-base";
                },
            },
        },
    },
    server: {
        host: "0.0.0.0",
        port: 5173,
        strictPort: true,
        hmr: {
            host: "localhost", // Diubah ke localhost agar sesuai dengan akses browser di localhost:8000
        },
        watch: {
            usePolling: true,
            interval: 1000,
            ignored: ["**/storage/framework/views/**"],
        },
    },
});