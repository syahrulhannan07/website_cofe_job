import React from 'react';
import { motion } from 'framer-motion';
import { AlertCircle, Inbox, RefreshCw } from 'lucide-react';

export const KeadaanKosong = ({ judul = 'Belum ada data', pesan, teksAksi, padaAksi }) => (
  <motion.div
    initial={{ opacity: 0, y: 12 }}
    animate={{ opacity: 1, y: 0 }}
    className="flex flex-col items-center justify-center rounded-2xl border border-dashed border-[#4b2e2b]/20 bg-white/60 px-6 py-12 text-center"
  >
    <div className="mb-4 flex h-12 w-12 items-center justify-center rounded-full bg-[#f3ede6] text-[#4b2e2b]/60">
      <Inbox className="h-6 w-6" aria-hidden="true" />
    </div>
    <h3 className="font-poppins text-base font-semibold text-[#4b2e2b]">{judul}</h3>
    {pesan && <p className="mt-1 max-w-sm font-poppins text-sm leading-relaxed text-[#4b2e2b]/65">{pesan}</p>}
    {teksAksi && padaAksi && (
      <button
        type="button"
        onClick={padaAksi}
        className="mt-5 min-h-11 rounded-full bg-[#4b2e2b] px-5 font-poppins text-sm font-semibold text-[#f3ede6] transition-colors hover:bg-[#3d2523] active:scale-95"
      >
        {teksAksi}
      </button>
    )}
  </motion.div>
);

export const KeadaanGalat = ({ pesan = 'Terjadi kesalahan saat memuat data.', padaCobaLagi }) => (
  <motion.div
    initial={{ opacity: 0, y: 12 }}
    animate={{ opacity: 1, y: 0 }}
    role="alert"
    className="flex flex-col items-center justify-center rounded-2xl border border-red-200 bg-red-50/70 px-6 py-12 text-center"
  >
    <div className="mb-4 flex h-12 w-12 items-center justify-center rounded-full bg-red-100 text-red-600">
      <AlertCircle className="h-6 w-6" aria-hidden="true" />
    </div>
    <h3 className="font-poppins text-base font-semibold text-red-900">Gagal memuat data</h3>
    <p className="mt-1 max-w-sm font-poppins text-sm leading-relaxed text-red-800/80">{pesan}</p>
    {padaCobaLagi && (
      <button
        type="button"
        onClick={padaCobaLagi}
        className="mt-5 inline-flex min-h-11 items-center gap-2 rounded-full bg-red-700 px-5 font-poppins text-sm font-semibold text-white transition-colors hover:bg-red-800 active:scale-95"
      >
        <RefreshCw className="h-4 w-4" aria-hidden="true" />
        Coba Lagi
      </button>
    )}
  </motion.div>
);
