import React, { useEffect, useState, useCallback } from 'react';
import BagianHero from './komponen/BagianHero';
import BagianCariCafe from './komponen/BagianCariCafe';
import BagianAjakan from './komponen/BagianAjakan';
import BagianLowonganTerbaru from './komponen/BagianLowonganTerbaru';
import api from '../../layanan/api';
import { KeadaanGalat } from '../../komponen/umum/StatusTampilan';

const Beranda = () => {
    const [dataBeranda, setDataBeranda] = useState({
        perusahaan_populer: [],
        lowongan_terbaru: []
    });
    const [sedangMemuat, setSedangMemuat] = useState(true);
    const [galat, setGalat] = useState(null);

    const ambilData = useCallback(async () => {
        try {
            setGalat(null);
            const respons = await api.get('/beranda');
            if (respons.data.status === 'success') {
                setDataBeranda(respons.data.data);
            } else {
                setGalat('Data beranda belum tersedia saat ini.');
            }
        } catch (error) {
            console.error('Gagal mengambil data beranda:', error);
            setGalat('Koneksi terganggu. Data lowongan dan kafe belum dapat ditampilkan.');
        } finally {
            setSedangMemuat(false);
        }
    }, []);

    useEffect(() => {
        ambilData();
    }, [ambilData]);

    return (
        <div className="wadah-halaman-beranda w-full min-h-screen bg-[#F3EDE6]">
            <BagianHero />
            {galat && (
                <div className="w-full max-w-6xl mx-auto px-4 pt-2">
                    <KeadaanGalat pesan={galat} padaCobaLagi={ambilData} />
                </div>
            )}
            <BagianCariCafe 
                data={dataBeranda.perusahaan_populer} 
                sedangMemuat={sedangMemuat} 
            />
            <BagianAjakan />
            <BagianLowonganTerbaru 
                data={dataBeranda.lowongan_terbaru} 
                sedangMemuat={sedangMemuat} 
            />
        </div>
    );
};

export default Beranda;
