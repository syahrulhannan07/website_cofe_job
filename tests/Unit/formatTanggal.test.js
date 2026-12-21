import test from 'node:test';
import assert from 'node:assert/strict';
import {
    formatTanggalWIB,
    formatWaktuWIB,
    parseTimestampApi,
} from '../../resources/js/src/layanan/formatTanggal.js';

test('mengonversi timestamp UTC (Z) ke WIB tepat +7 jam', () => {
    assert.equal(formatWaktuWIB('2026-12-21T06:45:00Z'), '21 Desember 2026 - 13.45');
});

test('mengonversi timestamp UTC (+00:00) ke WIB tepat +7 jam', () => {
    assert.equal(formatWaktuWIB('2026-12-21T06:45:00+00:00'), '21 Desember 2026 - 13.45');
});

test('tidak mengonversi dua kali untuk timestamp yang sudah +07:00', () => {
    assert.equal(formatWaktuWIB('2026-12-21T13:45:00+07:00'), '21 Desember 2026 - 13.45');
});

test('menangani pergantian hari dan tengah malam dengan benar', () => {
    assert.equal(formatWaktuWIB('2026-12-20T17:00:00Z'), '21 Desember 2026 - 00.00');
    assert.equal(formatTanggalWIB('2026-12-20T17:00:00Z'), '21 Desember 2026');
});

test('menangani nilai kosong atau tidak valid secara aman', () => {
    assert.equal(formatWaktuWIB(null), 'Waktu tidak tersedia');
    assert.equal(formatWaktuWIB('bukan-tanggal'), 'Waktu tidak tersedia');
    assert.equal(formatTanggalWIB(undefined), 'Tanggal tidak tersedia');
    assert.equal(parseTimestampApi(''), null);
});
