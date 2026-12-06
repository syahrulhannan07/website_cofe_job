import React, { useState } from 'react';
import { Turnstile } from '@marsidev/react-turnstile';

export const turnstileSiteKey = import.meta.env.VITE_CLOUDFLARE_TURNSTILE_SITE_KEY;

const TurnstileWidget = ({ turnstileRef, onTokenChange }) => {
    const [pesanTurnstile, setPesanTurnstile] = useState('');

    return (
        <div className="grup-input">
            <p className="label-input block text-[15px] text-[#4B2E2B] font-semibold mb-2">
                Verifikasi keamanan
            </p>
            {turnstileSiteKey ? (
                <Turnstile
                    ref={turnstileRef}
                    siteKey={turnstileSiteKey}
                    options={{ theme: 'auto' }}
                    onSuccess={(token) => {
                        onTokenChange(token);
                        setPesanTurnstile('');
                    }}
                    onExpire={() => {
                        onTokenChange('');
                        setPesanTurnstile('Verifikasi kedaluwarsa. Selesaikan CAPTCHA kembali.');
                    }}
                    onError={(errorCode) => {
                        onTokenChange('');
                        if (String(errorCode) === '110200') {
                            setPesanTurnstile(
                                `Domain "${window.location.hostname}" belum diizinkan pada widget Cloudflare Turnstile (Kode: 110200). Tambahkan "${window.location.hostname}" di Hostname Management Cloudflare atau akses melalui host yang terdaftar (mis. http://127.0.0.1:8000).`
                            );
                        } else {
                            setPesanTurnstile(
                                `CAPTCHA Cloudflare gagal dimuat${errorCode ? ` (Kode: ${errorCode})` : ''}. Coba muat ulang halaman.`
                            );
                        }
                    }}
                />
            ) : (
                <p className="text-sm text-red-700" role="alert">
                    Cloudflare Turnstile belum dikonfigurasi. Isi site key di file .env.
                </p>
            )}
            {pesanTurnstile && (
                <p className="mt-2 text-sm text-red-700" role="alert">{pesanTurnstile}</p>
            )}
        </div>
    );
};

export default TurnstileWidget;
