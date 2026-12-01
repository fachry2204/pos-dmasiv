import axios from 'axios';

const api = axios.create({
  baseURL: import.meta.env.VITE_API_BASE_URL || '/api',
  headers: { Accept: 'application/json' },
  timeout: 20000,
});

api.interceptors.request.use((config) => {
  const token = localStorage.getItem('pos_dmasiv_token');
  if (token) config.headers.Authorization = `Bearer ${token}`;
  return config;
});

api.interceptors.response.use(
  (response) => response,
  (error) => {
    if (error.response?.status === 401) {
      localStorage.removeItem('pos_dmasiv_token');
      localStorage.removeItem('pos_dmasiv_user');
      window.dispatchEvent(new CustomEvent('pos:unauthorized'));
    }
    return Promise.reject(error);
  },
);

export function errorMessage(error, fallback = 'Terjadi kesalahan. Coba lagi.') {
  const data = error?.response?.data;
  if (data?.message) {
    const firstValidation = data.errors ? Object.values(data.errors).flat()[0] : null;
    return firstValidation || data.message;
  }
  if (error?.code === 'ECONNABORTED') return 'Koneksi terlalu lama. Periksa jaringan lalu coba lagi.';
  if (!error?.response) return 'Tidak dapat terhubung ke server. Pastikan backend Laravel berjalan.';
  return fallback;
}

export function unwrapPage(response) {
  const data = response?.data;
  return Array.isArray(data) ? data : (data?.data || []);
}

export function money(value = 0) {
  return new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 }).format(Number(value || 0));
}

export function dateTime(value) {
  if (!value) return '—';
  return new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value));
}

export function dateOnly(value) {
  if (!value) return '—';
  return new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium' }).format(new Date(value));
}

export default api;

/** Asks for confirmation, runs a DELETE request and reports the outcome (the server explains why something cannot be deleted). */
export async function deleteWithConfirm(question, url) {
  if (!window.confirm(question)) return { cancelled: true };
  try {
    const { data } = await api.delete(url);
    return { ok: true, message: data?.message || 'Data dihapus.' };
  } catch (e) {
    window.scrollTo({ top: 0, behavior: 'smooth' });
    return { ok: false, message: errorMessage(e) };
  }
}
