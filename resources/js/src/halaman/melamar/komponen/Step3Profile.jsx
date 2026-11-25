import React, { useEffect, useState, useRef } from 'react';
import iconEdit from '../../../aset/melamar/PencilSquare (3).svg';
import placeholderProfile from '../../../aset/profil/placeholder_profil.jpg';
import layananProfil from '../../../layanan/layananProfil';
import BagianPendidikan from '../../profil/komponen/BagianPendidikan';
import BagianKeahlian from '../../profil/komponen/BagianKeahlian';
import BagianPengalaman from '../../profil/komponen/BagianPengalaman';
import { useInteraksi } from '../../../komponen/umum/PenyediaInteraksi';

const FieldTextarea = ({ label, field, value, onChange, onBlur, placeholder, rows = 5 }) => (
    <div className="bg-[#C69C6D] rounded-lg p-5 flex flex-col gap-3 w-full">
        <label className="font-poppins font-semibold text-[15px] text-[#4B2E2B]">{label}</label>
        <textarea
            rows={rows}
            value={value || ''}
            onChange={(e) => onChange(field, e.target.value)}
            onBlur={() => onBlur(field, value)}
            placeholder={placeholder}
            className="w-full bg-white rounded-lg px-4 py-3 font-poppins font-medium text-[13px] text-[#4B2E2B] placeholder:text-[#4B2E2B]/30 focus:outline-none focus:ring-2 focus:ring-[#4B2E2B]/10 resize-none transition-all border-none"
        />
    </div>
);

const FieldInput = ({ label, field, value, isEditing, onChange, placeholder, type = "text" }) => (
    <div className="flex flex-col gap-1.5 w-full">
        <label className="font-poppins font-semibold text-[15px] text-[#4B2E2B]">{label}</label>
        <input
            type={type}
            value={value || ''}
            onChange={(e) => isEditing && onChange(field, e.target.value)}
            placeholder={placeholder}
            readOnly={!isEditing}
            className={`w-full rounded-lg px-4 py-2.5 font-poppins font-medium text-[14px] text-[#4B2E2B] placeholder:text-[#4B2E2B]/30 focus:outline-none transition-all ${
                isEditing 
                    ? 'bg-white border-2 border-[#4B2E2B]/30 focus:border-[#4B2E2B]' 
                    : 'bg-white/80 border-none opacity-90'
            }`}
        />
    </div>
);

const FieldSelect = ({ label, field, value, isEditing, onChange, options }) => (
    <div className="flex flex-col gap-1.5 w-full">
        <label className="font-poppins font-semibold text-[15px] text-[#4B2E2B]">{label}</label>
        <select
            value={value || ''}
            onChange={(e) => isEditing && onChange(field, e.target.value)}
            disabled={!isEditing}
            className={`w-full rounded-lg px-4 py-2.5 font-poppins font-medium text-[14px] text-[#4B2E2B] focus:outline-none transition-all appearance-none cursor-pointer ${
                isEditing 
                    ? 'bg-white border-2 border-[#4B2E2B]/30 focus:border-[#4B2E2B]' 
                    : 'bg-white/80 border-none opacity-90'
            }`}
        >
            <option value="" disabled>Pilih Jenis Kelamin</option>
            {options.map((opt) => (
                <option key={opt.value} value={opt.value}>{opt.label}</option>
            ))}
        </select>
    </div>
);

const Step3Profile = ({ data, onChange }) => {
    const interaksi = useInteraksi();
    const [profilData, setProfilData] = useState(null);
    const [loadingProfil, setLoadingProfil] = useState(true);

    const [isEditingDasar, setIsEditingDasar] = useState(false);
    const [editData, setEditData] = useState({});

    const fileInputRef = useRef(null);
    const [uploadingFoto, setUploadingFoto] = useState(false);

    const fetchProfil = async () => {
        try {
            const res = await layananProfil.ambilProfil();
            if (res.status === 'success') {
                setProfilData(res.data);
                onChange({ 
                    ...data, 
                    ...res.data,
                    tentangSaya: res.data.tentang_saya 
                });
            }
        } catch (err) {
            console.error('Gagal memuat profil:', err);
        } finally {
            setLoadingProfil(false);
        }
    };

    useEffect(() => {
        fetchProfil();
    }, []);

    const handleChange = (field, value) => {
        onChange({ ...data, [field]: value });
    };

    const handleBlurTentangSaya = async (field, value) => {
        try {
            await layananProfil.updateProfil({ tentang_saya: value });
        } catch (error) {
            console.error("Gagal update tentang saya:", error);
        }
    };

    // Handler Form Info Dasar Inline
    const toggleEditDasar = (e) => {
        e.preventDefault();
        if (!isEditingDasar) {
            setEditData({
                nama_lengkap: profilData?.nama_lengkap || '',
                tanggal_lahir: profilData?.tanggal_lahir || '',
                jenis_kelamin: profilData?.jenis_kelamin || '',
                nomor_telepon: profilData?.nomor_telepon || '',
                alamat: profilData?.alamat || '',
                email: profilData?.pengguna?.email || ''
            });
            setIsEditingDasar(true);
        } else {
            setIsEditingDasar(false); // Batalkan
        }
    };

    const handleEditDasarChange = (field, value) => {
        setEditData(prev => ({ ...prev, [field]: value }));
    };

    const handleSimpanDasar = async (e) => {
        e.preventDefault();
        try {
            await layananProfil.updateProfil(editData);
            setIsEditingDasar(false);
            fetchProfil(); // Refresh data dari server
        } catch (error) {
            console.error("Gagal update info dasar:", error);
            if (error.response?.data?.errors) {
                const pesanError = Object.values(error.response.data.errors).flat().join("\n");
                interaksi.galat("Kesalahan Validasi:\n" + pesanError);
            } else {
                interaksi.galat("Gagal menyimpan data.");
            }
        }
    };

    const handleCameraClick = () => {
        if (fileInputRef.current) {
            fileInputRef.current.click();
        }
    };

    const handleFileChange = async (e) => {
        const file = e.target.files[0];
        if (file) {
            if (file.size > 2 * 1024 * 1024) {
                interaksi.galat("Ukuran file terlalu besar! Maksimal 2MB.");
                return;
            }

            const allowedTypes = ['image/jpeg', 'image/png', 'image/jpg'];
            if (!allowedTypes.includes(file.type)) {
                interaksi.galat("Format file tidak didukung! Gunakan JPG atau PNG.");
                return;
            }

            const formData = new FormData();
            formData.append('foto_profil', file);
            
            setUploadingFoto(true);
            try {
                const respons = await layananProfil.updateProfil(formData);
                if (respons.status === 'success') {
                    setProfilData(prev => ({
                        ...prev,
                        foto_profil: respons.data.foto_profil
                    }));
                    interaksi.sukses("Foto profil berhasil diperbarui!");
                }
            } catch (error) {
                console.error("Gagal mengunggah foto profil:", error);
                interaksi.galat("Gagal mengunggah foto profil ke server. Pastikan koneksi stabil.");
            } finally {
                setUploadingFoto(false);
                e.target.value = '';
            }
        }
    };

    return (
        <div className="pembungkus-tahap-profil w-full flex flex-col gap-6">
            {/* Banner Instruksi Hijau */}
            <div className="w-full bg-[#6B8E23] rounded-2xl px-6 py-6">
                <h2 className="font-poppins font-semibold text-2xl text-white leading-tight">
                    Perbarui Profile
                </h2>
                <p className="font-poppins font-medium text-[15px] text-white/90 mt-2 leading-relaxed max-w-3xl">
                    Harap periksa kelengkapan data diri, memperbaruinya jika perlu untuk melengkapi lamaran Anda. Profile Anda sangat diperlukan untuk perusahaan yang akan ditinjau oleh HRD
                </p>
            </div>

            {/* Layout 2 Kolom */}
            <div className="flex flex-col-reverse lg:flex-row gap-6 items-start">
                
                {/* Kolom Kiri — Form Dinamis Profil */}
                <div className="pembungkus-kolom-kiri min-w-0 flex-1 bg-[#F5F1EA] rounded-2xl p-4 border border-[#4B2E2B]/10 flex flex-col gap-6 w-full">
                    
                    {/* Tentang Saya (Textarea biasa, tapi di-save onBlur) */}
                    <FieldTextarea 
                        label="Tentang Saya" 
                        field="tentangSaya" 
                        value={data.tentangSaya} 
                        onChange={handleChange}
                        onBlur={handleBlurTentangSaya}
                        placeholder="Ceritakan diri Anda secara singkat..." 
                        rows={8} 
                    />
                    
                    <BagianPendidikan 
                        initialData={profilData?.pendidikan || []} 
                        onRefresh={fetchProfil} 
                    />
                    
                    <BagianKeahlian 
                        initialData={profilData?.skills || []} 
                        onRefresh={fetchProfil} 
                    />
                    
                    <BagianPengalaman 
                        initialData={profilData?.pengalaman_kerja || []} 
                        onRefresh={fetchProfil} 
                    />
                </div>

                {/* Kolom Kanan — Kartu Info Personal */}
                <div className="pembungkus-kolom-kanan min-w-0 w-full lg:w-80 lg:shrink-0 bg-[#C69C6D] rounded-2xl p-5 flex flex-col gap-6">
                    {/* Avatar Section */}
                    <div className="flex justify-center mb-1">
                        <div className="relative">
                            <div 
                                onClick={() => { if (isEditingDasar && !uploadingFoto) handleCameraClick() }}
                                className={`w-24 h-24 rounded-full border-4 border-[#4B2E2B]/20 overflow-hidden flex items-center justify-center bg-[#F3EDE6] relative group ${uploadingFoto ? 'opacity-50' : ''} ${isEditingDasar && !uploadingFoto ? 'cursor-pointer hover:border-[#4B2E2B]/40' : ''} transition-all`}
                            >
                                <img 
                                    src={profilData?.foto_profil 
                                        ? (profilData.foto_profil.startsWith('http') ? profilData.foto_profil : `/storage/${profilData.foto_profil}`)
                                        : placeholderProfile}
                                    alt="Foto" 
                                    className="w-full h-full object-cover transition-opacity duration-300" 
                                />
                                {isEditingDasar && !uploadingFoto && (
                                    <div className="absolute inset-0 bg-black/40 flex flex-col items-center justify-center opacity-0 group-hover:opacity-100 transition-opacity duration-300">
                                        <svg xmlns="http://www.w3.org/2000/svg" className="h-8 w-8 text-white mb-1" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                          <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M3 9a2 2 0 012-2h.93a2 2 0 001.664-.89l.812-1.22A2 2 0 0110.07 4h3.86a2 2 0 011.664.89l.812 1.22A2 2 0 0018.07 7H19a2 2 0 012 2v9a2 2 0 01-2 2H5a2 2 0 01-2-2V9z" />
                                          <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M15 13a3 3 0 11-6 0 3 3 0 016 0z" />
                                        </svg>
                                        <span className="text-white font-poppins text-[12px] font-semibold text-center">Ubah Foto</span>
                                    </div>
                                )}
                                {uploadingFoto && (
                                    <div className="absolute inset-0 flex items-center justify-center bg-black/20">
                                        <div className="animate-spin rounded-full h-8 w-8 border-b-2 border-white"></div>
                                    </div>
                                )}
                            </div>

                            <input 
                                type="file" 
                                ref={fileInputRef} 
                                className="hidden" 
                                accept="image/png, image/jpeg, image/jpg"
                                onChange={handleFileChange}
                            />

                            {/* Tombol Pensil untuk Info Dasar */}
                            <button 
                                onClick={toggleEditDasar}
                                className={`absolute bottom-1 right-1 bg-white p-2.5 rounded-full border hover:bg-gray-50 transition-colors shadow-sm cursor-pointer z-10 ${isEditingDasar ? 'border-[#4B2E2B] bg-gray-50' : 'border-[#4B2E2B]/10'}`}
                                title="Edit Info Dasar"
                            >
                                <img src={iconEdit} alt="edit" className="w-5 h-5" />
                            </button>
                        </div>
                    </div>

                    {/* Personal Info Fields */}
                    <div className="flex flex-col gap-4">
                        <FieldInput 
                            label="Nama Lengkap" 
                            field="nama_lengkap"
                            value={isEditingDasar ? editData.nama_lengkap : profilData?.nama_lengkap} 
                            isEditing={isEditingDasar}
                            onChange={handleEditDasarChange}
                            placeholder="Nama belum diisi" 
                        />
                        <FieldInput 
                            label="Tanggal Lahir" 
                            field="tanggal_lahir"
                            value={isEditingDasar ? editData.tanggal_lahir : profilData?.tanggal_lahir} 
                            isEditing={isEditingDasar}
                            onChange={handleEditDasarChange}
                            placeholder="Tanggal lahir belum diisi"
                            type="date"
                        />
                        <FieldSelect 
                            label="Jenis Kelamin" 
                            field="jenis_kelamin"
                            value={isEditingDasar ? editData.jenis_kelamin : profilData?.jenis_kelamin} 
                            isEditing={isEditingDasar}
                            onChange={handleEditDasarChange}
                            options={[
                                { value: 'Laki-laki', label: 'Laki-laki' },
                                { value: 'Perempuan', label: 'Perempuan' }
                            ]}
                        />
                        <FieldInput 
                            label="Nomor Telepon" 
                            field="nomor_telepon"
                            value={isEditingDasar ? editData.nomor_telepon : profilData?.nomor_telepon} 
                            isEditing={isEditingDasar}
                            onChange={handleEditDasarChange}
                            placeholder="Nomor belum diisi" 
                        />
                        <FieldInput 
                            label="Alamat" 
                            field="alamat"
                            value={isEditingDasar ? editData.alamat : profilData?.alamat} 
                            isEditing={isEditingDasar}
                            onChange={handleEditDasarChange}
                            placeholder="Alamat belum diisi" 
                        />
                        <FieldInput 
                            label="Email" 
                            field="email"
                            value={isEditingDasar ? editData.email : profilData?.pengguna?.email} 
                            isEditing={isEditingDasar}
                            onChange={handleEditDasarChange}
                            placeholder="Email belum diisi" 
                        />
                    </div>

                    {/* Tombol Simpan jika mode Edit */}
                    {isEditingDasar && (
                        <div className="flex flex-col gap-3 mt-4">
                            <button 
                                onClick={handleSimpanDasar}
                                className="w-full bg-[#4B2E2B] text-white py-2.5 rounded-full font-poppins font-semibold text-[15px] text-center hover:bg-[#3d2523] transition-all active:scale-95"
                            >
                                Simpan Perubahan
                            </button>
                            <button 
                                onClick={toggleEditDasar}
                                className="w-full bg-transparent border-2 border-[#4B2E2B] text-[#4B2E2B] py-2.5 rounded-full font-poppins font-semibold text-[15px] text-center hover:bg-[#4B2E2B]/5 transition-all active:scale-95"
                            >
                                Batal
                            </button>
                        </div>
                    )}
                </div>
            </div>
        </div>
    );
};

export default Step3Profile;
