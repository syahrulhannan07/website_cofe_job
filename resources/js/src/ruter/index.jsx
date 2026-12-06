import React from 'react';
import { createBrowserRouter } from 'react-router-dom';
import TataLetakUtama from '../tata-letak/TataLetakUtama';
import TataLetakFooterSahaja from '../tata-letak/TataLetakFooterSahaja';
import TataLetakAdmin from '../admin-perusahaan/tata-letak/TataLetakAdmin';
import TataLetakSuperAdmin from '../super-admin/tata-letak/TataLetakSuperAdmin';
import HalamanErrorKopi from '../komponen/umum/HalamanErrorKopi';

// Halaman publik — lazy loading untuk code splitting
const Beranda = React.lazy(() => import('../halaman/beranda'));
const Lowongan = React.lazy(() => import('../halaman/lowongan'));
const Perusahaan = React.lazy(() => import('../halaman/perusahaan'));
const DetailPerusahaan = React.lazy(() => import('../halaman/perusahaan/DetailPerusahaan'));
const DetailLowongan = React.lazy(() => import('../halaman/lowongan/komponen/DetailLowongan'));
const Profil = React.lazy(() => import('../halaman/profil'));
const StatusLamaran = React.lazy(() => import('../halaman/status_lamaran'));
const DetailStatusLamaran = React.lazy(() => import('../halaman/status_lamaran/DetailStatusLamaran'));
const Masuk = React.lazy(() => import('../halaman/autentikasi/Masuk'));
const Daftar = React.lazy(() => import('../halaman/autentikasi/Daftar'));
const AturUlangSandi = React.lazy(() => import('../halaman/autentikasi/AturUlangSandi'));
const Melamar = React.lazy(() => import('../halaman/melamar'));
const HalamanBantuanAi = React.lazy(() => import('../halaman/bantuan-ai'));

// Fitur Admin Perusahaan — lazy loading
const DashboardAdmin = React.lazy(() => import('../admin-perusahaan/halaman/dashboard'));
const ProfilAdmin = React.lazy(() => import('../admin-perusahaan/halaman/profil'));
const PelamarAdmin = React.lazy(() => import('../admin-perusahaan/halaman/pelamar'));
const LowonganAdmin = React.lazy(() => import('../admin-perusahaan/halaman/lowongan'));
const TambahLowongan = React.lazy(() => import('../admin-perusahaan/halaman/lowongan/TambahLowongan'));
const WawancaraAdmin = React.lazy(() => import('../admin-perusahaan/halaman/wawancara'));

// Fitur Super Admin — lazy loading
const DashboardSuperAdmin = React.lazy(() => import('../super-admin/halaman/dashboard'));
const LoginSuperAdmin = React.lazy(() => import('../super-admin/halaman/masuk'));
const VerifikasiSuperAdmin = React.lazy(() => import('../super-admin/halaman/verifikasi'));
const DetailVerifikasiSuperAdmin = React.lazy(() => import('../super-admin/halaman/verifikasi/DetailVerifikasi'));
const KelolaAkunSuperAdmin = React.lazy(() => import('../super-admin/halaman/kelola-akun'));
const HalamanDetailLowonganSuperAdmin = React.lazy(() => import('../super-admin/halaman/kelola-akun/HalamanDetailLowonganSuperAdmin'));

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
