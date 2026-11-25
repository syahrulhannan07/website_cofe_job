import React, { useState, useEffect, useCallback } from 'react'; // [UPDATE LOGIC]
import { useNavigate } from 'react-router-dom';
import PenyaringStatus from './komponen/PenyaringStatus';
import GarisWaktuStatus from './komponen/GarisWaktuStatus';
import api from '../../layanan/api'; // [UPDATE LOGIC]
import { useInteraksi } from '../../komponen/umum/PenyediaInteraksi';
import { useNotifikasiRealtime } from '../../hooks/useNotifikasiRealtime';
import { KeadaanGalat, KeadaanKosong } from '../../komponen/umum/StatusTampilan';

const StatusLamaran = () => {
    const navigate = useNavigate();
    const [statusAktif, setStatusAktif] = useState('Semua');
    const [kataKunci, setKataKunci] = useState('');
    // [UPDATE LOGIC]
    const [dataLamaran, setDataLamaran] = useState([]);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState(null);
    const interaksi = useInteraksi();

    // [UPDATE LOGIC]
    const ambilData = useCallback(async () => {
        try {
            setError(null);
            const response = await api.get('/pelamar/lamaran');
            if (response.data && response.data.status === 'success') {
                const rawData = response.data.data || [];
                const mappedData = rawData.map(item => ({
                    id: item.id_lamaran,
                    posisi: item.posisi || 'Posisi Tidak Diketahui',
                    nama_perusahaan: item.nama_kafe || 'Kafe Tidak Diketahui',
                    logo_perusahaan: item.logo_kafe,
                    tanggal_lamar: item.dibuat_pada
                        ? new Date(item.dibuat_pada).toLocaleDateString('id-ID', { day: 'numeric', month: 'long', year: 'numeric' })
                        : 'Tanggal tidak tersedia',
                    status: item.status || 'Diproses'
                }));
                setDataLamaran(mappedData);
            } else {
                setError('Gagal memuat data lamaran.');
            }
        } catch (err) {
            console.error(err);
            setError('Terjadi kesalahan saat memuat data lamaran.');
        } finally {
            setLoading(false);
        }
    }, []);

    useEffect(() => {
        ambilData();
    }, [ambilData]);

    const tanganiNotifikasi = useCallback((notifikasi) => {
        ambilData();
        interaksi.info(notifikasi?.judul || 'Ada pembaruan status lamaran Anda.');
    }, [ambilData, interaksi]);

    useNotifikasiRealtime(tanganiNotifikasi);

    // Fungsi pemfilteran data secara real-time
    const dataTerpilih = dataLamaran.filter(item => {
        const cocokStatus = statusAktif === 'Semua' || item.status.toLowerCase().includes(statusAktif.toLowerCase());
        const cocokTeks = item.posisi.toLowerCase().includes(kataKunci.toLowerCase()) || 
                          item.nama_perusahaan.toLowerCase().includes(kataKunci.toLowerCase());
        return cocokStatus && cocokTeks;
    });

    return (
        <div className="halaman-status-lamaran-induk w-full min-h-screen bg-[#F3EDE6]">
            <main className="wadah-konten-maksimal w-full max-w-5xl mx-auto px-4 py-8 md:py-12">
                
                {/* Bagian Filter & Pencarian */}
                <section className="area-interaksi-status relative z-30">
                    <PenyaringStatus 
                        statusAktif={statusAktif} 
                        setStatusAktif={setStatusAktif} 
                        kataKunci={kataKunci}
                        setKataKunci={setKataKunci}
                    />
                </section>

                {/* Bagian Timeline & Kartu Status */}
                <section className="area-garis-waktu-lamaran mt-4">
                    {/* [UPDATE LOGIC] */}
                    {loading ? (
                        <div className="flex justify-center items-center py-20 text-[#4B2E2B]/60 font-medium font-poppins text-lg italic">
                            Sedang memuat riwayat lamaran...
                        </div>
                    ) : error ? (
                        <KeadaanGalat pesan={error} padaCobaLagi={ambilData} />
                    ) : dataTerpilih.length === 0 ? (
                        <KeadaanKosong
                            judul={dataLamaran.length === 0 ? 'Belum ada lamaran' : 'Tidak ada hasil'}
                            pesan={dataLamaran.length === 0
                                ? 'Jelajahi lowongan yang tersedia dan kirim lamaran pertama Anda.'
                                : 'Coba ubah kata kunci atau filter status untuk melihat lamaran lain.'}
                            teksAksi={dataLamaran.length === 0 ? 'Cari Lowongan' : undefined}
                            padaAksi={dataLamaran.length === 0 ? () => navigate('/lowongan') : undefined}
                        />
                    ) : (
                        <GarisWaktuStatus lamaran={dataTerpilih} />
                    )}
                </section>
            </main>

            {/* Dekorasi Latar Belakang Halus */}
            <div className="dekorasi-lingkaran absolute top-0 right-0 w-[300px] h-[300px] bg-[#4B2E2B]/5 rounded-full blur-[80px] -z-10 pointer-events-none"></div>
            <div className="dekorasi-lingkaran-2 absolute bottom-0 left-0 w-[250px] h-[250px] bg-[#C69C6D]/10 rounded-full blur-[60px] -z-10 pointer-events-none"></div>
        </div>
    );
};

export default StatusLamaran;
