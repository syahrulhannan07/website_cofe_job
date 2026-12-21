const ZONA_WAKTU_WIB = 'Asia/Jakarta';

const formatterWaktuWIB = new Intl.DateTimeFormat('id-ID', {
    day: '2-digit',
    month: 'long',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
    hour12: false,
    timeZone: ZONA_WAKTU_WIB,
});

const formatterTanggalWIB = new Intl.DateTimeFormat('id-ID', {
    day: 'numeric',
    month: 'long',
    year: 'numeric',
    timeZone: ZONA_WAKTU_WIB,
});

/**
 * Parse string timestamp dari API dengan mempertahankan informasi timezone aslinya.
 * String tanpa offset (mis. "YYYY-MM-DD HH:mm:ss") dinormalisasi ke WIB agar tidak bergantung
 * pada timezone browser pengguna.
 */
export const parseTimestampApi = (value) => {
    if (!value) return null;
    if (value instanceof Date) {
        return Number.isNaN(value.getTime()) ? null : value;
    }

    const raw = String(value).trim();
    if (!raw) return null;

    const hasExplicitTimezone = /(?:[zZ]|[+-]\d{2}:\d{2})$/.test(raw);
    let normalized = raw;

    if (!hasExplicitTimezone) {
        if (/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(?::\d{2})?$/.test(raw)) {
            normalized = `${raw.replace(' ', 'T')}+07:00`;
        } else if (/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?$/.test(raw)) {
            normalized = `${raw}+07:00`;
        }
    }

    const date = new Date(normalized);
    return Number.isNaN(date.getTime()) ? null : date;
};

/**
 * Format timestamp ke WIB: "DD MMMM YYYY - HH.mm" (contoh: "21 Desember 2026 - 13.45").
 */
export const formatWaktuWIB = (value, fallback = 'Waktu tidak tersedia') => {
    const date = parseTimestampApi(value);
    if (!date) return fallback;

    const parts = formatterWaktuWIB.formatToParts(date);
    const get = (type) => parts.find((part) => part.type === type)?.value || '';
    const rawHour = get('hour');
    const hour = rawHour === '24' ? '00' : rawHour.padStart(2, '0');
    const minute = get('minute').padStart(2, '0');

    return `${get('day')} ${get('month')} ${get('year')} - ${hour}.${minute}`;
};

/**
 * Format tanggal ke WIB: "D MMMM YYYY" (contoh: "21 Desember 2026").
 */
export const formatTanggalWIB = (value, fallback = 'Tanggal tidak tersedia') => {
    const date = parseTimestampApi(value);
    if (!date) return fallback;

    return formatterTanggalWIB.format(date);
};
