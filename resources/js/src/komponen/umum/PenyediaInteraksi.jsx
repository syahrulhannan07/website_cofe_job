import React, { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState } from 'react';
import { AnimatePresence, MotionConfig, motion } from 'framer-motion';
import { AlertCircle, CheckCircle2, Info, X } from 'lucide-react';

const InteraksiContext = createContext({
  sukses: () => {},
  galat: () => {},
  info: () => {},
  konfirmasi: async () => false,
});

export const useInteraksi = () => useContext(InteraksiContext);

const ikonToast = {
  sukses: { Ikon: CheckCircle2, kelas: 'border-emerald-300 bg-emerald-50 text-emerald-900' },
  galat: { Ikon: AlertCircle, kelas: 'border-red-300 bg-red-50 text-red-900' },
  info: { Ikon: Info, kelas: 'border-[#c69c6d] bg-[#f8f2ea] text-[#4b2e2b]' },
};

export const PenyediaInteraksi = ({ children }) => {
  const [toasts, setToasts] = useState([]);
  const [permintaanKonfirmasi, setPermintaanKonfirmasi] = useState(null);
  const dialogRef = useRef(null);
  const tombolSetujuRef = useRef(null);

  const hapusToast = useCallback((id) => {
    setToasts((sebelumnya) => sebelumnya.filter((toast) => toast.id !== id));
  }, []);

  const tambahToast = useCallback((pesan, tipe = 'info', durasi = 4500) => {
    if (!pesan) return;
    const id = `${Date.now()}-${Math.random().toString(36).slice(2)}`;
    setToasts((sebelumnya) => [...sebelumnya, { id, pesan, tipe }].slice(-4));
    window.setTimeout(() => hapusToast(id), durasi);
  }, [hapusToast]);

  const sukses = useCallback((pesan) => tambahToast(pesan, 'sukses'), [tambahToast]);
  const galat = useCallback((pesan) => tambahToast(pesan, 'galat'), [tambahToast]);
  const info = useCallback((pesan) => tambahToast(pesan, 'info'), [tambahToast]);

  const konfirmasi = useCallback((opsi = {}) => new Promise((resolve) => {
    setPermintaanKonfirmasi({
      judul: opsi.judul || 'Konfirmasi',
      pesan: opsi.pesan || 'Apakah Anda yakin ingin melanjutkan?',
      teksSetuju: opsi.teksSetuju || 'Ya, lanjutkan',
      teksBatal: opsi.teksBatal || 'Batal',
      resolve,
    });
  }), []);

  const selesaikanKonfirmasi = useCallback((nilai) => {
    permintaanKonfirmasi?.resolve(nilai);
    setPermintaanKonfirmasi(null);
  }, [permintaanKonfirmasi]);

  useEffect(() => {
    if (!permintaanKonfirmasi) return;
    tombolSetujuRef.current?.focus();

    const tanganiTombol = (event) => {
      if (event.key === 'Escape') {
        selesaikanKonfirmasi(false);
        return;
      }
      if (event.key !== 'Tab') return;
      const tombol = dialogRef.current?.querySelectorAll('button');
      if (!tombol?.length) return;
      const pertama = tombol[0];
      const terakhir = tombol[tombol.length - 1];
      if (event.shiftKey && document.activeElement === pertama) {
        event.preventDefault();
        terakhir.focus();
      } else if (!event.shiftKey && document.activeElement === terakhir) {
        event.preventDefault();
        pertama.focus();
      }
    };

    document.addEventListener('keydown', tanganiTombol);
    return () => document.removeEventListener('keydown', tanganiTombol);
  }, [permintaanKonfirmasi, selesaikanKonfirmasi]);

  const nilai = useMemo(() => ({ sukses, galat, info, konfirmasi }), [sukses, galat, info, konfirmasi]);

  return (
    <InteraksiContext.Provider value={nilai}>
      <MotionConfig reducedMotion="user">
      {children}

      <div className="pointer-events-none fixed inset-x-0 top-4 z-[2000] flex flex-col items-center gap-2 px-4" aria-live="polite" aria-atomic="false">
        <AnimatePresence initial={false}>
          {toasts.map((toast) => {
            const konfigurasi = ikonToast[toast.tipe] || ikonToast.info;
            const Ikon = konfigurasi.Ikon;
            return (
              <motion.div
                key={toast.id}
                initial={{ opacity: 0, y: -18, scale: 0.97 }}
                animate={{ opacity: 1, y: 0, scale: 1 }}
                exit={{ opacity: 0, y: -12, scale: 0.97 }}
                transition={{ duration: 0.22, ease: 'easeOut' }}
                role={toast.tipe === 'galat' ? 'alert' : 'status'}
                className={`pointer-events-auto flex w-full max-w-sm items-start gap-3 rounded-xl border px-4 py-3 shadow-lg backdrop-blur-sm ${konfigurasi.kelas}`}
              >
                <Ikon className="mt-0.5 h-5 w-5 shrink-0" aria-hidden="true" />
                <p className="flex-1 font-poppins text-sm font-medium leading-relaxed">{toast.pesan}</p>
                <button
                  type="button"
                  onClick={() => hapusToast(toast.id)}
                  className="rounded-full p-0.5 opacity-60 transition-opacity hover:opacity-100"
                  aria-label="Tutup notifikasi"
                >
                  <X className="h-4 w-4" aria-hidden="true" />
                </button>
              </motion.div>
            );
          })}
        </AnimatePresence>
      </div>

      <AnimatePresence>
        {permintaanKonfirmasi && (
          <motion.div
            initial={{ opacity: 0 }}
            animate={{ opacity: 1 }}
            exit={{ opacity: 0 }}
            className="fixed inset-0 z-[2100] flex items-center justify-center bg-black/50 p-4 backdrop-blur-sm"
            onClick={() => selesaikanKonfirmasi(false)}
          >
            <motion.div
              ref={dialogRef}
              role="alertdialog"
              aria-modal="true"
              aria-labelledby="judul-konfirmasi"
              aria-describedby="pesan-konfirmasi"
              initial={{ opacity: 0, scale: 0.95, y: 12 }}
              animate={{ opacity: 1, scale: 1, y: 0 }}
              exit={{ opacity: 0, scale: 0.95, y: 12 }}
              transition={{ duration: 0.2 }}
              onClick={(event) => event.stopPropagation()}
              className="w-full max-w-sm rounded-2xl bg-white p-6 shadow-2xl"
            >
              <h2 id="judul-konfirmasi" className="font-poppins text-lg font-bold text-[#4b2e2b]">
                {permintaanKonfirmasi.judul}
              </h2>
              <p id="pesan-konfirmasi" className="mt-2 font-poppins text-sm leading-relaxed text-[#4b2e2b]/75">
                {permintaanKonfirmasi.pesan}
              </p>
              <div className="mt-6 flex justify-end gap-3">
                <button
                  type="button"
                  onClick={() => selesaikanKonfirmasi(false)}
                  className="min-h-11 rounded-xl border border-[#4b2e2b]/20 px-4 font-poppins text-sm font-semibold text-[#4b2e2b] transition-colors hover:bg-[#f3ede6]"
                >
                  {permintaanKonfirmasi.teksBatal}
                </button>
                <button
                  ref={tombolSetujuRef}
                  type="button"
                  onClick={() => selesaikanKonfirmasi(true)}
                  className="min-h-11 rounded-xl bg-[#4b2e2b] px-5 font-poppins text-sm font-semibold text-[#f3ede6] transition-colors hover:bg-[#3d2523]"
                >
                  {permintaanKonfirmasi.teksSetuju}
                </button>
              </div>
            </motion.div>
          </motion.div>
        )}
      </AnimatePresence>
      </MotionConfig>
    </InteraksiContext.Provider>
  );
};
