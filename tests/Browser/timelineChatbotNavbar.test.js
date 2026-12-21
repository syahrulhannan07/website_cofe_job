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

const mockTimeline = [
    { status: 'Diterima', waktu: '2026-12-22T09:00:00+07:00', keterangan: 'Selamat!' },
    { status: 'Wawancara', waktu: '2026-12-21T10:30:00Z', keterangan: 'Jadwal wawancara telah dibuat.' },
    { status: 'Diproses', waktu: '2026-12-21T06:45:00Z', keterangan: 'Lamaran berhasil dikirim.' },
];

before(async () => {
    const entry = '/ui-audit-entry.jsx';
    const harness = {
        name: 'ui-audit-harness',
        resolveId(id) {
            if (id === entry) return entry;
        },
        load(id) {
            if (id !== entry) return;
            return `
                import React from 'react';
                import '/resources/css/app.css';
                import { createRoot } from 'react-dom/client';
                import { createMemoryRouter, RouterProvider } from 'react-router-dom';
                import TataLetakUtama from '/resources/js/src/tata-letak/TataLetakUtama.jsx';
                import Lowongan from '/resources/js/src/halaman/lowongan/index.jsx';
                import DetailStatusLamaran from '/resources/js/src/halaman/status_lamaran/DetailStatusLamaran.jsx';
                import { PenyediaInteraksi } from '/resources/js/src/komponen/umum/PenyediaInteraksi.jsx';

                localStorage.setItem('token', 'dummy-token');
                localStorage.setItem('peran', 'Pelamar');
                localStorage.setItem('id_pengguna', '1');

                const filler = (label) => () => React.createElement(
                    'div',
                    { className: 'w-full max-w-5xl mx-auto px-4 py-8 space-y-6' },
                    React.createElement('h1', { className: 'text-2xl font-bold text-[#4B2E2B]' }, label),
                    ...Array.from({ length: 18 }, (_, i) =>
                        React.createElement('div', {
                            key: i,
                            className: 'h-24 rounded-2xl bg-white border border-[#E6DACB] p-4',
                        }, 'Konten gulir ' + (i + 1))
                    )
                );

                const initial = new URLSearchParams(location.search).get('path') || '/';
                const router = createMemoryRouter([
                    {
                        path: '/',
                        element: React.createElement(TataLetakUtama),
                        children: [
                            { index: true, element: React.createElement(filler('Beranda')) },
                            { path: 'lowongan', element: React.createElement(Lowongan) },
                            { path: 'perusahaan', element: React.createElement(filler('Perusahaan')) },
                            { path: 'profil', element: React.createElement(filler('Profil')) },
                            { path: 'status-lamaran', element: React.createElement(filler('Status Lamaran')) },
                            { path: 'status-lamaran/:id', element: React.createElement(DetailStatusLamaran) },
                        ],
                    },
                ], { initialEntries: [initial] });

                createRoot(document.getElementById('root')).render(
                    React.createElement(PenyediaInteraksi, null, React.createElement(RouterProvider, { router }))
                );
            `;
        },
    };

    server = await createServer({
        configFile: false,
        plugins: [react(), tailwindcss(), harness],
        optimizeDeps: { include: ['react', 'react-dom/client', 'react-router-dom', 'axios', 'framer-motion', 'lucide-react'] },
        appType: 'custom',
        server: { host: '127.0.0.1', port: 0 },
    });

    server.middlewares.use(async (req, res, next) => {
        if (!req.url.startsWith('/ui-audit')) return next();
        const html = await server.transformIndexHtml(
            req.url,
            `<!doctype html><html lang="id"><head><meta name="viewport" content="width=device-width,initial-scale=1"></head><body><div id="root"></div><script type="module" src="${entry}"></script></body></html>`
        );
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

async function setupMockApi(page) {
    await page.route('https://**/*', (route) => route.abort());
    await page.route('**/api/v1/**', async (route) => {
        const path = new URL(route.request().url()).pathname;
        if (path.endsWith('/notifikasi')) {
            return route.fulfill({ json: { status: 'success', data: [], meta: { unread_count: 0 } } });
        }
        if (path.endsWith('/pelamar/profil')) {
            return route.fulfill({ json: { status: 'success', data: { nama_lengkap: 'Pelamar Uji' } } });
        }
        if (path.endsWith('/lowongan')) {
            const data = Array.from({ length: 12 }, (_, idx) => ({
                id: idx + 1,
                posisi: `Barista ${idx + 1}`,
                nama_kafe: `Kafe Uji ${idx + 1}`,
                lokasi: idx % 2 === 0 ? 'Cabang Indramayu Kota' : 'Jalan Karanganyar Indramayu',
                kecamatan: idx % 2 === 0 ? 'Indramayu' : 'Sindang',
                gaji_min: 1800000,
                gaji_max: 2500000,
                tipe_pekerjaan: 'Full Time',
                logo: null,
            }));
            return route.fulfill({ json: { status: 'success', data } });
        }
        if (path.endsWith('/chatbot/ask')) {
            const body = route.request().postDataJSON();
            const last = body.messages[body.messages.length - 1]?.content || '';
            return route.fulfill({
                json: {
                    status: 'success',
                    data: {
                        role: 'assistant',
                        content: `**Balasan untuk:** ${last}\nURLpanjang: https://example.com/${'a'.repeat(120)}`,
                    },
                },
            });
        }
        if (path.endsWith('/pelamar/lamaran/12')) {
            return route.fulfill({
                json: {
                    status: 'success',
                    data: {
                        id_lamaran: 12,
                        posisi: 'Barista',
                        nama_kafe: 'Kopi Senja',
                        logo_kafe: null,
                        nama_pelamar: 'Pelamar Uji',
                        status_saat_ini: 'Diterima',
                        timeline: mockTimeline,
                        wawancara: {
                            id_wawancara: 5,
                            tanggal: '2026-12-21T10:30:00Z',
                            lokasi: 'Kopi Senja Indramayu',
                            status_jadwal: 'Terjadwal',
                            presensi: null,
                            can_presensi: false,
                        },
                    },
                },
            });
        }
        return route.fulfill({ json: { status: 'success', data: [] } });
    });
}

for (const vp of [
    { name: 'Desktop 1366x600 (pendek)', width: 1366, height: 600, isMobile: false, isShort: true },
    { name: 'Desktop 1366x768', width: 1366, height: 768, isMobile: false },
    { name: 'Desktop 1920x1080', width: 1920, height: 1080, isMobile: false },
    { name: 'Tablet 768x1024', width: 768, height: 1024, isMobile: false },
    { name: 'Mobile 390x844', width: 390, height: 844, isMobile: true },
    { name: 'Mobile 360x800', width: 360, height: 800, isMobile: true },
]) {
    test(`navbar, chatbot, dan overflow pada ${vp.name}`, async () => {
        const context = await browser.newContext({ viewport: { width: vp.width, height: vp.height } });
        const page = await context.newPage();
        try {
            await setupMockApi(page);
            await page.goto(`${baseURL}/ui-audit?path=/`);
            await page.waitForSelector(vp.isMobile ? 'header[aria-label="Navigasi atas mobile"]' : 'nav.navigasi-utama');

            const navLocator = page.locator(vp.isMobile ? 'header[aria-label="Navigasi atas mobile"]' : 'nav.navigasi-utama');
            const topBefore = (await navLocator.boundingBox()).y;

            await page.evaluate(() => window.scrollTo(0, 600));
            await page.waitForTimeout(200);
            const navBox = await navLocator.boundingBox();
            const topAfter = navBox.y;
            assert.ok(Math.abs(topAfter - topBefore) < 2, `Navbar bergeser saat scroll: ${topBefore} -> ${topAfter}`);

            const navZ = await navLocator.evaluate((el) => Number(getComputedStyle(el).zIndex));
            await page.getByRole('button', { name: 'Buka bantuan AI - CafeBot' }).click();

            const dialog = page.getByRole('dialog', { name: 'Jendela Bantuan AI CafeBot' });
            await expect(dialog).toBeVisible();
            await page.waitForTimeout(300);
            const chatBox = await dialog.boundingBox();
            const chatZ = await dialog.evaluate((el) => Number(getComputedStyle(el).zIndex));
            const backdropZ = await page.locator('[aria-hidden="true"].fixed.inset-0').evaluate((el) => Number(getComputedStyle(el).zIndex));
            const cssNavHeight = await page.evaluate(() =>
                parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--navbar-height'))
            );
            assert.ok(navZ > chatZ, `Navbar z-index (${navZ}) harus > Chatbot z-index (${chatZ})`);
            assert.ok(chatZ > backdropZ, `Chatbot z-index (${chatZ}) harus > Backdrop z-index (${backdropZ})`);
            assert.ok(
                Math.abs(cssNavHeight - Math.ceil(navBox.y + navBox.height)) <= 1,
                `--navbar-height (${cssNavHeight}) tidak sesuai navBottom (${navBox.y + navBox.height})`
            );
            assert.ok(
                chatBox.y >= navBox.y + navBox.height + 14,
                `Chatbot tumpang tindih dengan navbar: chatTop=${chatBox.y}, navBottom=${navBox.y + navBox.height}`
            );

            if (!vp.isMobile) {
                const launcherBox = await page.getByRole('button', { name: 'Tutup bantuan AI' }).boundingBox();
                assert.ok(
                    chatBox.y + chatBox.height <= launcherBox.y + 1,
                    `Chatbot tumpang tindih dengan tombol launcher: chatBottom=${chatBox.y + chatBox.height}, launcherTop=${launcherBox.y}`
                );
                assert.ok(chatBox.width >= 360 && chatBox.width <= 420, `Lebar desktop di luar rentang: ${chatBox.width}`);
                if (vp.isShort) {
                    assert.ok(chatBox.height >= 360 && chatBox.height <= 460, `Tinggi desktop pendek di luar rentang: ${chatBox.height}`);
                } else {
                    assert.ok(chatBox.height >= 480 && chatBox.height <= 560, `Tinggi desktop di luar rentang: ${chatBox.height}`);
                }
            } else {
                assert.ok(Math.abs(chatBox.width - Math.min(400, vp.width - 32)) <= 2, `Lebar mobile tidak sesuai: ${chatBox.width}`);
            }
            assert.ok(chatBox.x >= 0 && chatBox.x + chatBox.width <= vp.width + 1, 'Chatbot keluar viewport horizontal');
            assert.ok(chatBox.y >= 0 && chatBox.y + chatBox.height <= vp.height + 1, 'Chatbot keluar viewport vertikal');

            // Kirim pesan XSS + teks panjang untuk memastikan aman dan tidak overflow.
            const payload = '<img src=x onerror="window.__xss=1"> halo ' + 'x'.repeat(80);
            const textarea = dialog.getByPlaceholder('Ketik pesan di sini...');
            await textarea.fill(payload);
            await dialog.getByRole('button', { name: 'Kirim pesan' }).click();
            await expect(dialog.getByText(/Balasan untuk:/)).toBeVisible();

            const xssTriggered = await page.evaluate(() => Boolean(window.__xss));
            assert.equal(xssTriggered, false, 'XSS tidak boleh dieksekusi');
            assert.equal(await dialog.locator('.chatbot-messages img').count(), 0, 'Tag img tidak boleh disuntikkan');

            // Tambah beberapa pesan agar container scroll aktif dan pastikan window scroll tidak ikut bergerak.
            const winScrollBefore = await page.evaluate(() => window.scrollY);
            for (let i = 0; i < 4; i++) {
                await textarea.fill(`Pesan uji nomor ${i + 1}`);
                await dialog.getByRole('button', { name: 'Kirim pesan' }).click();
                await expect(dialog.getByText(`Pesan uji nomor ${i + 1}`, { exact: true })).toBeVisible();
            }
            await page.waitForTimeout(300);
            const winScrollAfter = await page.evaluate(() => window.scrollY);
            assert.ok(Math.abs(winScrollAfter - winScrollBefore) < 5, `Window ikut tergulir: ${winScrollBefore} -> ${winScrollAfter}`);

            const metrics = await page.evaluate(() => {
                const msg = document.querySelector('.chatbot-messages');
                return {
                    pageOverflow: document.documentElement.scrollWidth > document.documentElement.clientWidth,
                    chatOverflowX: msg.scrollWidth > msg.clientWidth + 1,
                    chatScrollable: msg.scrollHeight > msg.clientHeight,
                };
            });
            assert.equal(metrics.pageOverflow, false, `Horizontal overflow halaman pada ${vp.name}`);
            assert.equal(metrics.chatOverflowX, false, `Horizontal overflow area chat pada ${vp.name}`);
            assert.equal(metrics.chatScrollable, true, `Area chat harus dapat digulir pada ${vp.name}`);

            // Input tetap terlihat di dalam popup.
            const inputBox = await textarea.boundingBox();
            assert.ok(inputBox.y + inputBox.height <= chatBox.y + chatBox.height + 1, 'Input terpotong di bawah popup');

            // Tutup chatbot.
            await dialog.getByRole('button', { name: 'Tutup chatbot' }).click();
            await expect(dialog).toBeHidden();
        } finally {
            await context.close();
        }
    });
}

test('detail status lamaran menampilkan format DD MMMM YYYY - HH.mm WIB dari sumber UTC & +07:00', async () => {
    const context = await browser.newContext({ viewport: { width: 1366, height: 768 }, timezoneId: 'America/New_York' });
    const page = await context.newPage();
    try {
        await setupMockApi(page);
        await page.goto(`${baseURL}/ui-audit?path=/status-lamaran/12`);
        await expect(page.getByText('21 Desember 2026 - 13.45')).toBeVisible();
        await expect(page.getByText('21 Desember 2026 - 17.30')).toBeVisible();
        await expect(page.getByText('22 Desember 2026 - 09.00')).toBeVisible();
    } finally {
        await context.close();
    }
});

test('navbar konsisten pada rute /, /lowongan, /perusahaan, /status-lamaran, /profil tanpa overlap & error console', async () => {
    const context = await browser.newContext({ viewport: { width: 1366, height: 600 } });
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', (err) => errors.push(`pageerror: ${err.message}`));
    page.on('console', (msg) => {
        if (msg.type() === 'error') {
            const text = msg.text();
            if (!text.includes('ERR_FAILED') && !text.includes('Failed to load resource')) {
                errors.push(`console.error: ${text}`);
            }
        }
    });
    try {
        await setupMockApi(page);
        for (const path of ['/', '/lowongan', '/perusahaan', '/status-lamaran', '/profil']) {
            await page.goto(`${baseURL}/ui-audit?path=${path}`);
            const nav = page.locator('nav.navigasi-utama');
            await expect(nav).toHaveCount(1);
            await expect(nav).toBeVisible();

            if (path === '/lowongan') {
                await expect(page.getByRole('heading', { name: 'Temukan Karir Impian Anda' })).toBeVisible();
            }

            const maxScroll = await page.evaluate(() => Math.max(0, document.documentElement.scrollHeight - window.innerHeight));
            const positions = [0, Math.floor(maxScroll / 2), maxScroll];

            for (const y of positions) {
                await page.evaluate((pos) => window.scrollTo(0, pos), y);
                await page.waitForTimeout(150);

                // Verifikasi saat CafeBot tertutup
                const navBox = await nav.boundingBox();
                const cssNavHeight = await page.evaluate(() =>
                    parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--navbar-height'))
                );
                assert.ok(
                    Math.abs(cssNavHeight - Math.ceil(navBox.y + navBox.height)) <= 1,
                    `--navbar-height (${cssNavHeight}) tidak sesuai navBottom (${navBox.y + navBox.height}) di ${path} scroll=${y}`
                );

                // Buka CafeBot dan verifikasi tidak tumpang tindih dengan navbar
                await page.getByRole('button', { name: 'Buka bantuan AI - CafeBot' }).click();
                const dialog = page.getByRole('dialog', { name: 'Jendela Bantuan AI CafeBot' });
                await expect(dialog).toBeVisible();
                await page.waitForTimeout(260);

                const chatBox = await dialog.boundingBox();
                assert.ok(
                    chatBox.y >= navBox.y + navBox.height + 14,
                    `Header CafeBot terlalu dekat/menabrak navbar di ${path} scroll=${y}: chatTop=${chatBox.y}, navBottom=${navBox.y + navBox.height}`
                );

                const titleEl = dialog.getByText('Bantuan AI - CafeBot');
                await expect(titleEl).toBeVisible();
                const titleBox = await titleEl.boundingBox();
                const hitTag = await page.evaluate(({ x, y: py }) => {
                    const el = document.elementFromPoint(x, py);
                    return el ? el.closest('[role="dialog"]')?.getAttribute('aria-label') || el.tagName : 'NONE';
                }, { x: titleBox.x + 10, y: titleBox.y + titleBox.height / 2 });
                assert.equal(hitTag, 'Jendela Bantuan AI CafeBot', `Judul CafeBot tertutup elemen lain (${hitTag}) di ${path} scroll=${y}`);

                const closeBtn = dialog.getByRole('button', { name: 'Tutup chatbot' });
                await expect(closeBtn).toBeVisible();
                await closeBtn.click();
                await expect(dialog).toBeHidden();
            }
        }
        assert.deepEqual(errors, [], `Ditemukan error console/page: ${errors.join('; ')}`);
    } finally {
        await context.close();
    }
});
