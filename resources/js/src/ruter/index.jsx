import { createBrowserRouter } from 'react-router-dom';
import TataLetakUtama from '../tata-letak/TataLetakUtama';
import TataLetakFooterSahaja from '../tata-letak/TataLetakFooterSahaja';
import TataLetakAdmin from '../admin-perusahaan/tata-letak/TataLetakAdmin';
import TataLetakSuperAdmin from '../super-admin/tata-letak/TataLetakSuperAdmin';
import Beranda from '../halaman/beranda';
import Lowongan from '../halaman/lowongan';
import Perusahaan from '../halaman/perusahaan';
import DetailPerusahaan from '../halaman/perusahaan/DetailPerusahaan';
import DetailLowongan from '../halaman/lowongan/komponen/DetailLowongan';
import Profil from '../halaman/profil';
import StatusLamaran from '../halaman/status_lamaran';
import DetailStatusLamaran from '../halaman/status_lamaran/DetailStatusLamaran';
import Masuk from '../halaman/autentikasi/Masuk';
import Daftar from '../halaman/autentikasi/Daftar';
import AturUlangSandi from '../halaman/autentikasi/AturUlangSandi';
import Melamar from '../halaman/melamar';
import HalamanBantuanAi from '../halaman/bantuan-ai';
import HalamanErrorKopi from '../komponen/umum/HalamanErrorKopi';

// Fitur Admin Perusahaan
import DashboardAdmin from '../admin-perusahaan/halaman/dashboard';
import ProfilAdmin    from '../admin-perusahaan/halaman/profil';
import PelamarAdmin   from '../admin-perusahaan/halaman/pelamar';
import LowonganAdmin  from '../admin-perusahaan/halaman/lowongan';
import TambahLowongan  from '../admin-perusahaan/halaman/lowongan/TambahLowongan';
import WawancaraAdmin from '../admin-perusahaan/halaman/wawancara';

import DashboardSuperAdmin from '../super-admin/halaman/dashboard';
import LoginSuperAdmin    from '../super-admin/halaman/masuk';
import VerifikasiSuperAdmin from '../super-admin/halaman/verifikasi';
import DetailVerifikasiSuperAdmin from '../super-admin/halaman/verifikasi/DetailVerifikasi';
import KelolaAkunSuperAdmin from '../super-admin/halaman/kelola-akun';
import HalamanDetailLowonganSuperAdmin from '../super-admin/halaman/kelola-akun/HalamanDetailLowonganSuperAdmin';


const elemenGalat = (
    <HalamanErrorKopi
        code="500"
        message="Halaman ini sedang tidak dapat ditampilkan."
        subMessage="Terjadi kendala saat memuat halaman. Silakan muat ulang atau kembali ke beranda."
    />
);

const ruter = createBrowserRouter([
    // --- Rute Publik (Pelamar) ---
    {
        path: '/',
        errorElement: elemenGalat,
        element: <TataLetakUtama />,
        children: [
            { index: true, element: <Beranda /> },
            { path: 'lowongan', element: <Lowongan /> },
            { path: 'perusahaan', element: <Perusahaan /> },
            { path: 'profil', element: <Profil /> },
            { path: 'status-lamaran', element: <StatusLamaran /> },
            { path: 'status-lamaran/:id', element: <DetailStatusLamaran /> },
            { path: 'bantuan-ai', element: <HalamanBantuanAi /> },
        ],
    },

    // --- Rute Tanpa Navbar (Hanya Footer) ---
    {
        path: '/',
        element: <TataLetakFooterSahaja />,
        children: [
            { path: 'perusahaan/:id', element: <DetailPerusahaan /> },
            { path: 'lowongan/:id', element: <DetailLowongan /> },
            { path: 'melamar', element: <Melamar /> },
        ],
    },

    // --- Rute Autentikasi ---
    { path: '/masuk', element: <Masuk /> },
    { path: '/daftar', element: <Daftar /> },
    { path: '/atur-ulang-sandi', element: <AturUlangSandi /> },

    // --- Rute Admin Perusahaan (Struktur Refactored) ---
    {
        path: '/admin',
        errorElement: elemenGalat,
        element: <TataLetakAdmin />,
        children: [
            { index: true, element: <DashboardAdmin /> },
            { path: 'profil',    element: <ProfilAdmin /> },
            { path: 'pelamar',   element: <PelamarAdmin /> },
            { path: 'lowongan',  element: <LowonganAdmin /> },
            { path: 'lowongan/tambah', element: <TambahLowongan /> },
            { path: 'lowongan/edit/:id', element: <TambahLowongan /> },
            { path: 'wawancara', element: <WawancaraAdmin /> },
        ],
    },

    // --- Rute Super Admin (UC-10, UC-11, UC-12) ---
    // Halaman Tanpa Layout Sidebar/Topbar
    { path: '/auth/portal-pusat/login', element: <LoginSuperAdmin /> },
    { path: '/super-admin/kelola-akun/lowongan/:id', element: <HalamanDetailLowonganSuperAdmin /> },
    { path: '/super-admin/verifikasi/:id', element: <DetailVerifikasiSuperAdmin /> }, // Rute detail verifikasi super admin

    // Panel terproteksi — dengan layout sidebar Super Admin
    {
        path: '/super-admin',
        errorElement: elemenGalat,
        element: <TataLetakSuperAdmin />,
        children: [
            { index: true,         element: <DashboardSuperAdmin /> },
            { path: 'dashboard',   element: <DashboardSuperAdmin /> },
            { path: 'verifikasi',  element: <VerifikasiSuperAdmin /> },
            { path: 'kelola-akun', element: <KelolaAkunSuperAdmin /> },
        ],
    },
]);


export default ruter;
