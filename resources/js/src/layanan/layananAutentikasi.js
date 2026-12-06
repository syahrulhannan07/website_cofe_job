import api from './api';

/**
 * Layanan untuk menangani semua operasi autentikasi pengguna.
 */
const layananAutentikasi = {
    /**
     * Masuk dengan surel dan kata sandi.
     * @param {{ surel: string, kataSandi: string }} dataKredensial
     */
    masuk: async (dataKredensial) => {
        const respons = await api.post('/auth/login', dataKredensial);
        return respons.data;
    },

    /**
     * Masuk khusus untuk Super Admin (UC-10).
     * [UPDATE LOGIC]
     */
    masukSuperAdmin: async (dataKredensial) => {
        const respons = await api.post('/auth/portal-pusat/login', dataKredensial);
        return respons.data;
    },

    /**
     * Keluar dari aplikasi.
     */
    keluar: async () => {
        const respons = await api.post('/auth/logout');
        localStorage.removeItem('token');
        return respons.data;
    },

    /**
     * Mendaftarkan pengguna baru.
     * @param {{ namaLengkap: string, surel: string, kataSandi: string, peran: string }} dataPengguna
     */
    daftar: async (dataPengguna, endpoint = '/auth/register') => {
        let config = {};
        if (dataPengguna instanceof FormData) {
            config = {
                transformRequest: [(data, headers) => {
                    delete headers['Content-Type'];
                    return data;
                }]
            };
        }
        const respons = await api.post(endpoint, dataPengguna, config);
        return respons.data;
    },

    kirimOtpRegistrasi: async (data) => {
        const respons = await api.post('/auth/kirim-otp-registrasi', data);
        return respons.data;
    },

    /**
     * Login/Daftar menggunakan akun Google (Firebase).
     * Mengirim data dari Firebase ke backend Laravel untuk mendapatkan JWT token.
     * @param {{ nama_pengguna: string, email: string, fcm_token?: string }} dataGoogle
     */
    googleAuth: async (dataGoogle) => {
        const respons = await api.post('/auth/google-auth', dataGoogle);
        return respons.data;
    },

    forgotPassword: async (email) => {
        const respons = await api.post('/auth/forgot-password', { email });
        return respons.data;
    },

    resetPassword: async (dataReset) => {
        const respons = await api.post('/auth/reset-password', dataReset);
        return respons.data;
    },

    /**
     * Mengambil data profil pengguna yang sedang masuk.
     */
    ambilProfilSaya: async () => {
        const respons = await api.get('/auth/me');
        return respons.data;
    },
};

export default layananAutentikasi;
