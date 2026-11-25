import { useEffect } from 'react';

export function useNotifikasiRealtime(padaNotifikasi) {
  useEffect(() => {
    const idPengguna = localStorage.getItem('id_pengguna');
    if (!idPengguna || !window.Echo) return undefined;

    const namaChannel = `App.Models.Pengguna.${idPengguna}`;
    const channel = window.Echo.private(namaChannel).notification((notifikasi) => {
      padaNotifikasi?.(notifikasi);
    });

    return () => window.Echo?.leaveChannel(namaChannel);
  }, [padaNotifikasi]);
}
