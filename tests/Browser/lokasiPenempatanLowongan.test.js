import { after, before, test } from 'node:test';
import assert from 'node:assert/strict';
import { existsSync } from 'node:fs';
import { createServer } from 'vite';
import react from '@vitejs/plugin-react';
import tailwindcss from '@tailwindcss/vite';
import { chromium, expect } from '@playwright/test';

let server;
let browser;
let baseURL;

before(async () => {
    const entry = '/lokasi-penempatan-test-entry.jsx';
    const harness = {
        name: 'lokasi-penempatan-test-harness',
        resolveId(id) { if (id === entry) return entry; },
        load(id) {
            if (id !== entry) return;
            return `
                import React from 'react';
                import '/resources/css/app.css';
                import { createRoot } from 'react-dom/client';
                import { MemoryRouter, Routes, Route } from 'react-router-dom';
                import { PenyediaInteraksi } from '/resources/js/src/komponen/umum/PenyediaInteraksi.jsx';
                import TambahLowongan from '/resources/js/src/admin-perusahaan/halaman/lowongan/TambahLowongan.jsx';
                import LowonganPublik from '/resources/js/src/halaman/lowongan/index.jsx';
                import DetailLowongan from '/resources/js/src/halaman/lowongan/komponen/DetailLowongan.jsx';

                const mode = new URLSearchParams(location.search).get('mode') || 'admin';
                const app = mode === 'admin'
                    ? React.createElement(MemoryRouter, { initialEntries: ['/admin/lowongan/tambah'] },
                        React.createElement(Routes, null,
                            React.createElement(Route, { path: '/admin/lowongan/tambah', element: React.createElement(TambahLowongan) }),
                            React.createElement(Route, { path: '/admin/lowongan', element: React.createElement('div', null, 'Daftar Lowongan Admin') })
                        )
                    )
                    : React.createElement(MemoryRouter, { initialEntries: ['/lowongan'] },
                        React.createElement(Routes, null,
                            React.createElement(Route, { path: '/lowongan', element: React.createElement(LowonganPublik) }),
                            React.createElement(Route, { path: '/lowongan/:id', element: React.createElement(DetailLowongan) })
                        )
                    );

                createRoot(document.getElementById('root')).render(
                    React.createElement(PenyediaInteraksi, null, app)
                );
            `;
        },
    };
    server = await createServer({
        configFile: false,
        plugins: [react(), tailwindcss(), harness],
        optimizeDeps: { include: ['react', 'react-dom/client', 'react-router-dom', 'framer-motion', 'axios'] },
        appType: 'custom',
        server: { host: '127.0.0.1', port: 0 },
    });
    server.middlewares.use(async (req, res, next) => {
        if (!req.url.startsWith('/lokasi-penempatan-test')) return next();
        const html = await server.transformIndexHtml(req.url, `<!doctype html><html lang="id"><head><meta name="viewport" content="width=device-width,initial-scale=1"></head><body><div id="root"></div><script type="module" src="${entry}"></script></body></html>`);
        res.setHeader('Content-Type', 'text/html');
        res.end(html);
    });
    await server.listen();
    baseURL = `http://127.0.0.1:${server.httpServer.address().port}`;
    browser = await chromium.launch({
        headless: true,
        channel: existsSync('C:/Program Files/Google/Chrome/Application/chrome.exe') ? 'chrome' : undefined,
    });
});

after(async () => {
    await browser?.close();
    await server?.close();
});

test('admin form auto-fills Lokasi Penempatan from registration address and allows branch override', async () => {
    const context = await browser.newContext({ viewport: { width: 1280, height: 900 } });
    const page = await context.newPage();
    try {
        let submittedPayload = null;
        await page.route('**/api/v1/**', async (route) => {
            const url = new URL(route.request().url());
            if (url.pathname.endsWith('/admin/profil-perusahaan')) {
                return route.fulfill({
                    json: {
                        status: 'success',
                        data: {
                            nama_perusahaan: 'Kopi Pusat Indramayu',
                            alamat_perusahaan: 'Jl. Gatot Subroto No. 15, Indramayu',
                            logo_perusahaan: 'logo/kafe.png',
                            status_verifikasi: 'Diterima',
                        },
                    },
                });
            }
            if (url.pathname.endsWith('/jenis-dokumen')) {
                return route.fulfill({ json: { status: 'success', data: [] } });
            }
            if (url.pathname.endsWith('/admin/lowongan') && route.request().method() === 'POST') {
                submittedPayload = route.request().postDataJSON();
                return route.fulfill({ status: 201, json: { status: 'success', data: { id: 99, ...submittedPayload } } });
            }
            return route.fulfill({ status: 404, json: {} });
        });

        await page.goto(`${baseURL}/lokasi-penempatan-test?mode=admin`);
        const inputLokasi = page.getByLabel('Lokasi Penempatan');
        await expect(inputLokasi).toHaveValue('Jl. Gatot Subroto No. 15, Indramayu');

        // Admin overrides placement location for a branch
        await inputLokasi.fill('Jl. Raya Jatibarang No. 99 (Cabang Jatibarang)');
        await expect(page.getByRole('button', { name: 'Gunakan alamat utama kafe' })).toBeVisible();

        await page.locator('input[name="posisi"]').fill('Barista Cabang');
        await page.locator('textarea[name="deskripsi"]').fill('Melayani pelanggan di cabang.');
        await page.locator('textarea[name="persyaratan"]').fill('Pengalaman minimal 1 tahun.');
        await page.locator('input[name="batas_awal"]').fill('2026-12-01');
        await page.locator('input[name="batas_akhir"]').fill('2026-12-30');

        await page.getByRole('button', { name: 'Publikasikan' }).click();
        await expect(page.getByText('Daftar Lowongan Admin')).toBeVisible();
        assert.equal(submittedPayload.lokasi, 'Jl. Raya Jatibarang No. 99 (Cabang Jatibarang)');
    } finally {
        await context.close();
    }
});

test('applicant sees Lokasi Penempatan on JobCard and DetailLowongan', async () => {
    const context = await browser.newContext({ viewport: { width: 1280, height: 900 } });
    const page = await context.newPage();
    const job = {
        id: 12,
        posisi: 'Barista Cabang Jatibarang',
        nama_kafe: 'Kopi Pusat Indramayu',
        alamat_kafe: 'Jl. Gatot Subroto No. 15, Indramayu',
        lokasi: 'Jl. Raya Jatibarang No. 99, Jatibarang',
        kecamatan: 'Indramayu',
        gaji: 'Rp 3.500.000',
        deskripsi: 'Bertugas meracik kopi di cabang Jatibarang.',
        persyaratan: 'Disiplin dan komunikatif.',
        batas_akhir: '2026-12-30',
        perusahaan: {
            id_perusahaan: 3,
            nama_perusahaan: 'Kopi Pusat Indramayu',
            alamat_perusahaan: 'Jl. Gatot Subroto No. 15, Indramayu',
            kecamatan: 'Indramayu',
            status_verifikasi: 'Diterima',
            jumlah_lowongan: 1,
        },
    };
    try {
        await page.route('**/api/v1/**', async (route) => {
            const url = new URL(route.request().url());
            if (url.pathname.endsWith('/lowongan')) {
                return route.fulfill({ json: { data: [job] } });
            }
            if (url.pathname.endsWith('/lowongan/12')) {
                return route.fulfill({ json: { status: 'success', data: job } });
            }
            return route.fulfill({ status: 404, json: {} });
        });

        await page.goto(`${baseURL}/lokasi-penempatan-test?mode=pelamar`);
        await expect(page.getByText('Jl. Raya Jatibarang No. 99, Jatibarang')).toBeVisible();

        await page.getByRole('button', { name: 'Lihat Detail Lowongan' }).click();
        await expect(page.getByRole('heading', { name: 'Lokasi Penempatan' })).toBeVisible();
        await expect(page.getByText('Jl. Raya Jatibarang No. 99, Jatibarang').first()).toBeVisible();
    } finally {
        await context.close();
    }
});
