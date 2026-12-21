import React, { useState, useEffect, useRef, useCallback } from 'react';
import { Link, NavLink, useLocation, useNavigate } from 'react-router-dom';
import logoGambar from '../../aset/logo navbar.png';
import api from '../../layanan/api';
import layananProfil from '../../layanan/layananProfil';
import GearIcon from './GearIcon';
import BellIcon from './BellIcon';
import { useInteraksi } from './PenyediaInteraksi';
import {
  HomeIcon,
  LowonganIcon,
  PerusahaanIcon,
  StatusLamaranIcon,
  ProfileIcon,
  MasukIcon,
  DaftarIcon,
} from './MobileIcons';

const BottomNav = ({ items }) => (
  <div
    className="pointer-events-none fixed inset-x-0 bottom-0 z-[1100] px-3 md:hidden"
    style={{ paddingBottom: 'max(0.75rem, env(safe-area-inset-bottom))' }}
  >
    <nav
      aria-label="Navigasi bawah"
      className="pointer-events-auto mx-auto flex w-full max-w-[430px] items-center justify-center gap-1 rounded-full border border-[#c69c6d]/30 bg-[#4b2e2b] px-2 py-2 shadow-[0_-8px_30px_rgba(0,0,0,0.4)]"
    >
      {items.map(({ to, label, Icon, end }) => (
        <NavLink
          key={to}
          to={to}
          end={end}
          className={({ isActive }) => `flex min-h-[52px] min-w-0 flex-1 flex-col items-center justify-center gap-1 rounded-full px-1 py-1.5 font-poppins transition-colors duration-200 ${
            isActive
              ? 'bg-[#c69c6d] text-[#4b2e2b] shadow-sm'
              : 'text-[#f3ede6] hover:bg-white/5 hover:text-[#c69c6d]'
          }`}
        >
          <Icon className="h-[19px] w-[19px] shrink-0" />
          <span className="w-full text-center text-[10px] font-semibold leading-[1.15]">{label}</span>
        </NavLink>
      ))}
    </nav>
  </div>
);

const Navbar = () => {
  const interaksi = useInteraksi();
  const [isAuthenticated, setIsAuthenticated] = useState(false);
  const [userRole, setUserRole] = useState(null);
  const location = useLocation();
  const navigate = useNavigate();

  const [showNotifications, setShowNotifications] = useState(false);
  const [notifications, setNotifications] = useState([]);
  const [unreadNotificationCount, setUnreadNotificationCount] = useState(0);
  const [userAvatarUrl, setUserAvatarUrl] = useState(null);
  const [avatarError, setAvatarError] = useState(false);
  const dropdownRef = useRef(null);
  const mobileDropdownRef = useRef(null);
  const gearRef = useRef(null);
  const desktopNavRef = useRef(null);
  const mobileHeaderRef = useRef(null);
  const avatarFetchedForTokenRef = useRef(null);
  const [showGearMenu, setShowGearMenu] = useState(false);
  const [isScrolled, setIsScrolled] = useState(false);

  const isLoggedIn = isAuthenticated;
  const unreadCount = unreadNotificationCount;
  const warnaTeks = isScrolled ? 'text-[#4b2e2b]' : 'text-[#f3ede6]';

  const onOpenChangePassword = useCallback(() => {
    setShowGearMenu(false);
    setShowNotifications(false);
    if (userRole === 'Pelamar') {
      navigate('/profil', { state: { bukaGantiPassword: true } });
    }
  }, [navigate, userRole]);

  const onNavigateProfile = useCallback(() => {
    setShowGearMenu(false);
    setShowNotifications(false);
    const target = userRole === 'Pelamar'
      ? '/profil'
      : (userRole === 'Admin_Perusahaan' ? '/admin' : '/super-admin');
    navigate(target);
  }, [navigate, userRole]);

  const fetchNotifications = async () => {
    try {
      const response = await api.get('/notifikasi');
      if (response.data && response.data.status === 'success') {
        setNotifications(response.data.data || []);
        setUnreadNotificationCount(response.data.meta?.unread_count || 0);
      }
    } catch (error) {
      console.error('Gagal mengambil notifikasi:', error);
    }
  };

  const handleKlikNotifikasi = async (notif) => {
    if (!notif.dibaca) {
      setNotifications(prev =>
        prev.map(n => (n.id === notif.id ? { ...n, dibaca: 1 } : n))
      );
      setUnreadNotificationCount(prev => Math.max(0, prev - 1));
      api.put(`/notifikasi/${notif.id}/baca`).catch(() => fetchNotifications());
    }
    if (notif.url) {
      window.open(notif.url, '_blank', 'noopener,noreferrer');
      setShowNotifications(false);
    }
  };

  const handleMarkAllAsRead = async () => {
    try {
      setNotifications(prev => prev.map(n => ({ ...n, dibaca: 1 })));
      setUnreadNotificationCount(0);
      await api.put('/notifikasi/baca-semua');
    } catch (error) {
      console.error('Gagal menandai semua notifikasi sebagai dibaca:', error);
      fetchNotifications();
    }
  };

  const formatTime = (dateStr) => {
    if (!dateStr) return '';
    try {
      const date = new Date(dateStr);
      const now = new Date();
      const diffMs = now - date;
      const diffMins = Math.floor(diffMs / 60000);
      const diffHours = Math.floor(diffMins / 60);
      const diffDays = Math.floor(diffHours / 24);
      if (diffMins < 1) return 'Baru saja';
      if (diffMins < 60) return `${diffMins} menit yang lalu`;
      if (diffHours < 24) return `${diffHours} jam yang lalu`;
      return `${diffDays} hari yang lalu`;
    } catch (e) {
      return dateStr;
    }
  };

  useEffect(() => {
    const handleScroll = () => {
      setIsScrolled(window.scrollY > 20);
    };
    handleScroll();
    window.addEventListener('scroll', handleScroll, { passive: true });
    return () => {
      window.removeEventListener('scroll', handleScroll);
    };
  }, []);

  useEffect(() => {
    const updateNavbarHeight = () => {
      const desktopRect = desktopNavRef.current?.getBoundingClientRect();
      const mobileRect = mobileHeaderRef.current?.getBoundingClientRect();
      const activeRect = desktopRect && desktopRect.height > 0
        ? desktopRect
        : (mobileRect && mobileRect.height > 0 ? mobileRect : null);

      if (activeRect) {
        const bottom = Math.ceil(activeRect.bottom);
        document.documentElement.style.setProperty('--navbar-height', `${bottom}px`);
      }
    };

    updateNavbarHeight();

    const resizeObserver = typeof ResizeObserver !== 'undefined'
      ? new ResizeObserver(updateNavbarHeight)
      : null;

    if (resizeObserver) {
      if (desktopNavRef.current) resizeObserver.observe(desktopNavRef.current);
      if (mobileHeaderRef.current) resizeObserver.observe(mobileHeaderRef.current);
    }

    window.addEventListener('resize', updateNavbarHeight, { passive: true });
    return () => {
      resizeObserver?.disconnect();
      window.removeEventListener('resize', updateNavbarHeight);
      document.documentElement.style.removeProperty('--navbar-height');
    };
  }, [isScrolled]);

  useEffect(() => {
    const token = localStorage.getItem('token');
    const role = localStorage.getItem('peran');
    setIsAuthenticated(!!token);
    setUserRole(role);

    if (!token) {
      avatarFetchedForTokenRef.current = null;
      setUserAvatarUrl(null);
      setAvatarError(false);
      return;
    }

    fetchNotifications();
    const userId = localStorage.getItem('id_pengguna');
    if (userId && window.Echo) {
      window.Echo.private(`App.Models.Pengguna.${userId}`)
        .notification((notification) => {
          fetchNotifications();
          interaksi.info(notification?.judul || 'Ada notifikasi baru.');
        });
    }
    return () => {
      if (userId && window.Echo) {
        window.Echo.leaveChannel(`App.Models.Pengguna.${userId}`);
      }
    };
  }, [location]);

  useEffect(() => {
    const token = localStorage.getItem('token');
    if (!isAuthenticated || !token || userRole !== 'Pelamar') {
      if (userRole !== 'Pelamar') {
        avatarFetchedForTokenRef.current = null;
        setUserAvatarUrl(null);
        setAvatarError(false);
      }
      return;
    }

    if (avatarFetchedForTokenRef.current === token) {
      return;
    }

    let isActive = true;
    avatarFetchedForTokenRef.current = token;

    layananProfil.ambilProfil()
      .then((respons) => {
        if (!isActive) return;
        const rawAvatar = respons?.data?.foto_profil;
        if (respons?.status === 'success' && rawAvatar) {
          const resolvedUrl = rawAvatar.startsWith('http')
            ? rawAvatar
            : `/storage/${rawAvatar}`;
          setUserAvatarUrl(resolvedUrl);
          setAvatarError(false);
        } else {
          setUserAvatarUrl(null);
          setAvatarError(false);
        }
      })
      .catch((error) => {
        if (!isActive) return;
        console.error('Gagal mengambil foto profil navbar:', error);
        setUserAvatarUrl(null);
        setAvatarError(true);
      });

    return () => {
      isActive = false;
    };
  }, [isAuthenticated, userRole]);

  useEffect(() => {
    const handleClickOutside = (event) => {
      const clickedDesktopNotif = dropdownRef.current && dropdownRef.current.contains(event.target);
      const clickedMobileNotif = mobileDropdownRef.current && mobileDropdownRef.current.contains(event.target);
      if (!clickedDesktopNotif && !clickedMobileNotif) {
        setShowNotifications(false);
      }
      if (gearRef.current && !gearRef.current.contains(event.target)) {
        setShowGearMenu(false);
      }
    };
    document.addEventListener('mousedown', handleClickOutside);
    return () => {
      document.removeEventListener('mousedown', handleClickOutside);
    };
  }, []);

  const ruteDashboard = userRole === 'Admin_Perusahaan' ? '/admin' : '/super-admin';
  const itemNavigasiTambahan = !isLoggedIn
    ? [
        { to: '/masuk', label: 'Masuk', Icon: MasukIcon },
        { to: '/daftar', label: 'Daftar', Icon: DaftarIcon },
      ]
    : userRole === 'Pelamar'
      ? [{ to: '/status-lamaran', label: 'Status Lamaran', Icon: StatusLamaranIcon }]
      : [{ to: ruteDashboard, label: 'Dashboard', Icon: ProfileIcon }];

  const itemNavigasiBawah = [
    { to: '/', label: 'Beranda', Icon: HomeIcon, end: true },
    { to: '/lowongan', label: 'Lowongan', Icon: LowonganIcon },
    { to: '/perusahaan', label: 'Perusahaan', Icon: PerusahaanIcon },
    ...itemNavigasiTambahan,
  ];

  return (
    <>
    {/* Desktop navigation - visible on md+ only */}
    <div className="wadah-navbar hidden md:flex w-full justify-center px-4">
      <nav ref={desktopNavRef} className={`navigasi-utama flex items-center justify-between w-[calc(100%-2rem)] max-w-5xl min-h-[56px] md:min-h-[64px] rounded-full ${isScrolled ? 'bg-[#f3ede6] text-[#4b2e2b] shadow-lg shadow-[#4b2e2b]/20 border border-[#4b2e2b]/10' : 'bg-[#4b2e2b] text-[#f3ede6] shadow-lg shadow-[#4b2e2b]/30'} px-6 md:px-10 gap-2 md:gap-0 fixed top-4 md:top-6 z-[60] left-1/2 -translate-x-1/2 transition-colors duration-300 ease-in-out`}>

        <div className="grup-kiri flex items-center gap-3 md:gap-8 flex-1 min-w-0 justify-start">
          <div className="area-logo flex flex-col items-center justify-center w-[32px] h-[40px] md:w-[40px] md:h-[48px] shrink-0">
              <img src={logoGambar} alt="Logo CAFE JOB" className="gambar-logo w-full h-full object-contain" />
              <span className="sr-only">CAFE JOB</span>
          </div>

          <div className="tautan-desktop hidden md:flex items-center gap-6 h-[21px] justify-center">
            <Link to="/" className={`tautan-nav font-poppins font-[700] text-[14px] leading-[21px] ${warnaTeks} hover:opacity-80 transition-opacity whitespace-nowrap`}>
              Beranda
            </Link>
            <Link to="/lowongan" className={`tautan-nav font-poppins font-[700] text-[14px] leading-[21px] ${warnaTeks} hover:opacity-80 transition-opacity whitespace-nowrap`}>
              Lowongan
            </Link>
            <Link to="/perusahaan" className={`tautan-nav font-poppins font-[700] text-[14px] leading-[21px] ${warnaTeks} hover:opacity-80 transition-opacity whitespace-nowrap`}>
              Perusahaan
            </Link>
            {isLoggedIn && userRole === 'Pelamar' && (
              <Link to="/status-lamaran" className={`tautan-nav font-poppins font-[700] text-[14px] leading-[21px] ${warnaTeks} hover:opacity-80 transition-opacity whitespace-nowrap`}>
                Status Lamaran
              </Link>
            )}
          </div>
        </div>

        <div className="grup-kanan flex items-center gap-2 md:gap-[20px] shrink-0 justify-end">

          {!isLoggedIn ? (
            <>
              <Link to="/masuk" className={`tombol-masuk font-poppins font-[700] text-[14px] leading-[21px] ${warnaTeks} hover:opacity-80 transition-opacity shrink-0 hidden md:inline`}>
                Masuk
              </Link>
              <Link to="/daftar" className="tombol-daftar hidden md:flex flex-row items-center justify-center bg-[#c69c6d] rounded-[15px] w-[66px] h-[31px] hover:bg-opacity-90 transition-opacity shrink-0">
                <span className="teks-daftar font-poppins font-[700] text-[14px] leading-[21px] text-[#4b2e2b]">Daftar</span>
              </Link>
            </>
          ) : (
            <div>
              <div className="flex items-center gap-1 mr-2">
                <div className="relative flex items-center" ref={dropdownRef}>
                  <button
                    onClick={() => {
                      const nextShow = !showNotifications;
                      setShowNotifications(nextShow);
                      if (nextShow) {
                        fetchNotifications();
                      }
                    }}
                    className={`tombol-lonceng relative flex items-center justify-center w-8 h-8 rounded-full ${warnaTeks} hover:text-[#c69c6d] hover:bg-white/5 transition-all focus:outline-none shrink-0`}
                    aria-label="Notifikasi"
                    aria-expanded={showNotifications}
                    aria-controls="panel-notifikasi"
                  >
                    <BellIcon className="w-5 h-5" />
                    {unreadCount > 0 && (
                      <span className="absolut-badge absolute -top-1 -right-1 flex h-4 w-4 items-center justify-center rounded-full bg-red-600 text-[10px] font-bold text-white shadow-sm ring-1 ring-red-400">
                        {unreadCount}
                      </span>
                    )}
                  </button>

                  {showNotifications && (
                    <div id="panel-notifikasi" className="panel-notifikasi absolute right-0 top-full mt-2 w-72 sm:w-80 rounded-xl bg-[#4b2e2b]/95 backdrop-blur-md border border-[#c69c6d]/30 shadow-2xl z-50 overflow-hidden font-poppins text-left">
                      <div className="flex items-center justify-between px-3 py-2.5 border-b border-[#c69c6d]/20 bg-[#3d2523]">
                        <span className="text-[#f3ede6] font-bold text-xs">Notifikasi</span>
                        {unreadCount > 0 && (
                          <button onClick={handleMarkAllAsRead} className="text-[#c69c6d] text-[10px] font-semibold hover:opacity-80 transition-opacity">
                            Tandai semua dibaca
                          </button>
                        )}
                      </div>
                      <div className="max-h-60 overflow-y-auto divide-y divide-[#c69c6d]/10">
                        {notifications.length === 0 ? (
                          <div className="px-3 py-6 text-center text-[#f3ede6]/50 text-xs italic">
                            Tidak ada notifikasi
                          </div>
                        ) : (
                          notifications.map((n) => (
                            <button type="button" key={n.id} onClick={() => handleKlikNotifikasi(n)} className={`w-full px-3 py-2.5 cursor-pointer transition-colors flex items-start gap-2 text-left ${n.dibaca ? 'hover:bg-white/5 bg-transparent' : 'bg-white/5 hover:bg-white/10'}`}>
                              {!n.dibaca && <span className="mt-1 h-1.5 w-1.5 shrink-0 rounded-full bg-[#c69c6d]" />}
                              <div className="flex-1 min-w-0">
                                <div className="flex items-start justify-between gap-1">
                                  <h4 className={`text-xs text-[#f3ede6] truncate ${!n.dibaca ? 'font-bold' : 'font-medium'}`}>{n.judul}</h4>
                                </div>
                                <p className="text-[11px] text-[#f3ede6]/70 mt-0.5 break-words line-clamp-2">{n.pesan}</p>
                                <span className="text-[9px] text-[#f3ede6]/40 block mt-0.5">{formatTime(n.dibuat_pada)}</span>
                              </div>
                            </button>
                          ))
                        )}
                      </div>
                    </div>
                  )}
                </div>

                {userRole === 'Pelamar' && (
                  <div className="relative flex items-center" ref={gearRef}>
                    <button
                      onClick={() => setShowGearMenu((prev) => !prev)}
                      className={`tombol-pengaturan flex items-center justify-center w-8 h-8 rounded-full ${warnaTeks} hover:text-[#c69c6d] hover:bg-white/5 transition-all focus:outline-none cursor-pointer shrink-0`}
                      aria-label="Menu"
                      title="Menu"
                      aria-expanded={showGearMenu}
                      aria-controls="panel-pengaturan"
                    >
                      <GearIcon className="w-5 h-5" />
                    </button>

                    {showGearMenu && (
                      <div id="panel-pengaturan" className="absolute right-0 top-full mt-2 w-44 rounded-xl bg-[#4b2e2b]/95 backdrop-blur-md border border-[#c69c6d]/30 shadow-2xl z-50 overflow-hidden font-poppins">
                        <button
                          onClick={onOpenChangePassword}
                          className="flex items-center gap-3 w-full px-4 py-3 text-[#f3ede6] text-sm font-medium hover:bg-white/10 transition-colors text-left"
                        >
                          <GearIcon className="w-4 h-4 text-[#c69c6d]" />
                          Ganti Password
                        </button>
                      </div>
                    )}
                  </div>
                )}

                <Link
                  to={userRole === 'Pelamar' ? '/profil' : (userRole === 'Admin_Perusahaan' ? '/admin' : '/super-admin')}
                  className={`tombol-profil-mobile flex md:hidden items-center justify-center w-8 h-8 rounded-full ${warnaTeks} hover:text-[#c69c6d] hover:bg-white/5 transition-all focus:outline-none shrink-0`}
                  aria-label={userRole === 'Pelamar' ? 'Profil' : 'Dashboard'}
                  title={userRole === 'Pelamar' ? 'Profil' : 'Dashboard'}
                >
                  <ProfileIcon className="w-5 h-5" />
                </Link>

                <Link
                  to={userRole === 'Pelamar' ? '/profil' : (userRole === 'Admin_Perusahaan' ? '/admin' : '/super-admin')}
                  className="tombol-profil hidden md:flex flex-row items-center justify-center bg-[#c69c6d] rounded-[15px] px-4 h-[31px] hover:bg-opacity-90 transition-opacity shrink-0"
                >
                  <span className="teks-profil font-poppins font-[700] text-[14px] leading-[21px] text-[#4b2e2b]">
                    {userRole === 'Pelamar' ? 'Profile' : 'Dashboard'}
                  </span>
                </Link>
              </div>
            </div>
          )}
        </div>

      </nav>
    </div>

    {/* Mobile compact floating top bar - visible on < 768px only */}
    <header
      ref={mobileHeaderRef}
      aria-label="Navigasi atas mobile"
      className="fixed top-3 left-4 right-4 z-[60] md:hidden h-14 max-h-14 min-h-[56px] rounded-2xl bg-[#4B2E2B] px-4 shadow-lg flex items-center justify-between"
    >
      {/* Kiri (selalu tampil): Logo Coffee Job rata tengah vertikal */}
      <Link to="/" className="flex items-center h-full shrink-0" aria-label="Beranda CAFE JOB">
        <img src={logoGambar} alt="Logo CAFE JOB" className="block h-9 w-auto object-contain" />
      </Link>

      {/* Kanan: kosong saat belum login; tampilkan kontrol saat sudah login */}
      {isAuthenticated && (
        <div className="flex items-center gap-2 shrink-0">
          {/* Notifikasi */}
          <div className="relative flex items-center" ref={mobileDropdownRef}>
            <button
              type="button"
              onClick={() => {
                const nextShow = !showNotifications;
                setShowNotifications(nextShow);
                setShowGearMenu(false);
                if (nextShow) {
                  fetchNotifications();
                }
              }}
              className="relative flex min-w-[40px] min-h-[40px] items-center justify-center rounded-full text-[#F3EDE6] hover:text-[#C69C6D] hover:bg-white/10 transition-colors shrink-0"
              aria-label="Notifikasi"
              aria-expanded={showNotifications}
              aria-controls="panel-notifikasi-mobile"
            >
              <BellIcon className="w-5 h-5" />
              {unreadNotificationCount > 0 && (
                <span className="absolute top-0.5 right-0.5 flex h-4 min-w-[16px] items-center justify-center rounded-full bg-red-600 px-1 text-[10px] font-bold text-white shadow-sm ring-1 ring-red-400">
                  {unreadNotificationCount}
                </span>
              )}
            </button>

            {showNotifications && (
              <div
                id="panel-notifikasi-mobile"
                className="fixed left-4 right-4 top-[76px] ml-auto max-w-sm rounded-xl bg-[#4b2e2b]/95 backdrop-blur-md border border-[#c69c6d]/30 shadow-2xl z-50 overflow-hidden font-poppins text-left"
              >
                <div className="flex items-center justify-between px-3 py-2.5 border-b border-[#c69c6d]/20 bg-[#3d2523]">
                  <span className="text-[#f3ede6] font-bold text-xs">Notifikasi</span>
                  {unreadNotificationCount > 0 && (
                    <button
                      type="button"
                      onClick={handleMarkAllAsRead}
                      className="text-[#c69c6d] text-[10px] font-semibold hover:opacity-80 transition-opacity"
                    >
                      Tandai semua dibaca
                    </button>
                  )}
                </div>
                <div className="max-h-60 overflow-y-auto divide-y divide-[#c69c6d]/10">
                  {notifications.length === 0 ? (
                    <div className="px-3 py-6 text-center text-[#f3ede6]/50 text-xs italic">
                      Tidak ada notifikasi
                    </div>
                  ) : (
                    notifications.map((n) => (
                      <button
                        type="button"
                        key={n.id}
                        onClick={() => handleKlikNotifikasi(n)}
                        className={`w-full px-3 py-2.5 cursor-pointer transition-colors flex items-start gap-2 text-left ${n.dibaca ? 'hover:bg-white/5 bg-transparent' : 'bg-white/5 hover:bg-white/10'}`}
                      >
                        {!n.dibaca && <span className="mt-1 h-1.5 w-1.5 shrink-0 rounded-full bg-[#c69c6d]" />}
                        <div className="flex-1 min-w-0">
                          <div className="flex items-start justify-between gap-1">
                            <h4 className={`text-xs text-[#f3ede6] truncate ${!n.dibaca ? 'font-bold' : 'font-medium'}`}>{n.judul}</h4>
                          </div>
                          <p className="text-[11px] text-[#f3ede6]/70 mt-0.5 break-words line-clamp-2">{n.pesan}</p>
                          <span className="text-[9px] text-[#f3ede6]/40 block mt-0.5">{formatTime(n.dibuat_pada)}</span>
                        </div>
                      </button>
                    ))
                  )}
                </div>
              </div>
            )}
          </div>

          {/* Gear / Ganti Password (khusus Pelamar, hormati guard role) */}
          {userRole === 'Pelamar' && (
            <button
              type="button"
              onClick={onOpenChangePassword}
              className="flex min-w-[40px] min-h-[40px] items-center justify-center rounded-full text-[#F3EDE6] hover:text-[#C69C6D] hover:bg-white/10 transition-colors shrink-0"
              aria-label="Pengaturan akun"
              title="Ganti Password"
            >
              <GearIcon className="w-5 h-5" />
            </button>
          )}

          {/* Avatar / Profil */}
          <button
            type="button"
            onClick={onNavigateProfile}
            className="flex min-w-[40px] min-h-[40px] items-center justify-center rounded-full shrink-0 transition-opacity hover:opacity-90"
            aria-label={userRole === 'Pelamar' ? 'Profil' : 'Dashboard'}
            title={userRole === 'Pelamar' ? 'Profil' : 'Dashboard'}
          >
            {userRole === 'Pelamar' && userAvatarUrl && !avatarError ? (
              <img
                src={userAvatarUrl}
                alt="Foto Profil"
                className="w-9 h-9 rounded-full object-cover border border-[#C69C6D]"
                onError={() => setAvatarError(true)}
              />
            ) : (
              <span className="flex w-9 h-9 items-center justify-center rounded-full border border-[#C69C6D] bg-[#C69C6D]/15 text-[#C69C6D]">
                <ProfileIcon className="w-5 h-5" />
              </span>
            )}
          </button>
        </div>
      )}
    </header>

    <BottomNav items={itemNavigasiBawah} />
    </>
  );
};

export default Navbar;