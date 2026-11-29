import { ref } from 'vue';
import api from './api';

const storedUser = localStorage.getItem('pos_dmasiv_user');
let parsedUser = null;
try { parsedUser = storedUser ? JSON.parse(storedUser) : null; } catch { localStorage.removeItem('pos_dmasiv_user'); }

function readStoredArray(key) {
  try {
    const value = JSON.parse(localStorage.getItem(key) || '[]');
    return Array.isArray(value) ? value : [];
  } catch {
    localStorage.removeItem(key);
    return [];
  }
}

export const currentUser = ref(parsedUser);
export const permissions = ref(readStoredArray('pos_dmasiv_permissions'));
export const roles = ref(readStoredArray('pos_dmasiv_roles'));
export const isAuthenticated = ref(Boolean(localStorage.getItem('pos_dmasiv_token')));

export function clearSession() {
  localStorage.removeItem('pos_dmasiv_token');
  localStorage.removeItem('pos_dmasiv_user');
  localStorage.removeItem('pos_dmasiv_permissions');
  localStorage.removeItem('pos_dmasiv_roles');
  currentUser.value = null;
  permissions.value = [];
  roles.value = [];
  isAuthenticated.value = false;
}

export async function login(credentials) {
  const { data } = await api.post('/login', { ...credentials, device_name: 'pos-dmasiv-web' });
  localStorage.setItem('pos_dmasiv_token', data.token);
  localStorage.setItem('pos_dmasiv_user', JSON.stringify(data.user));
  currentUser.value = data.user;
  permissions.value = data.permissions || [];
  roles.value = data.roles || [];
  localStorage.setItem('pos_dmasiv_permissions', JSON.stringify(permissions.value));
  localStorage.setItem('pos_dmasiv_roles', JSON.stringify(roles.value));
  isAuthenticated.value = true;
  return data;
}

export async function hydrateSession() {
  if (!isAuthenticated.value) return null;
  const { data } = await api.get('/me');
  currentUser.value = data.user;
  permissions.value = data.permissions || [];
  roles.value = data.roles || [];
  localStorage.setItem('pos_dmasiv_user', JSON.stringify(data.user));
  localStorage.setItem('pos_dmasiv_permissions', JSON.stringify(permissions.value));
  localStorage.setItem('pos_dmasiv_roles', JSON.stringify(roles.value));
  return data;
}

export async function logout() {
  try { await api.post('/logout'); } catch { /* Clear local authentication even if the server is unreachable. */ }
  clearSession();
}
