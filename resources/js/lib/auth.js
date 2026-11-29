import { ref } from 'vue';
import api from './api';
import { disableOfflineSession } from './offlineStore';

const storedUser = localStorage.getItem('pos_dmasiv_user');
let parsedUser = null;
try { parsedUser = storedUser ? JSON.parse(storedUser) : null; } catch { localStorage.removeItem('pos_dmasiv_user'); }

export const currentUser = ref(parsedUser);
export const permissions = ref([]);
export const roles = ref([]);
export const isAuthenticated = ref(Boolean(localStorage.getItem('pos_dmasiv_token')));

export function activateOfflineSession(user, grantPermissions = []) {
  currentUser.value = user || currentUser.value;
  permissions.value = grantPermissions;
  roles.value = ['Kasir Offline'];
  isAuthenticated.value = Boolean(currentUser.value);
}

export function clearSession() {
  localStorage.removeItem('pos_dmasiv_token');
  localStorage.removeItem('pos_dmasiv_user');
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
  return data;
}

export async function logout() {
  try { await api.post('/logout'); } catch { /* Preserve pending offline sales if the server is unreachable. */ }
  await disableOfflineSession().catch(() => {});
  clearSession();
}
