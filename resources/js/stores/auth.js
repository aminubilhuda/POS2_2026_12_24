import { defineStore } from 'pinia';
import { api, getToken, setToken } from '../lib/api';

export const useAuthStore = defineStore('auth', {
  state: () => ({
    user: null,
    storeName: 'TokoKu',
    setupCompleted: true,
    license: null,
    initialized: false,
  }),

  getters: {
    isAuthenticated: (state) => Boolean(state.user && getToken()),
    permissions: (state) => state.user?.permissions || [],
    roles: (state) => state.user?.roles || [],
  },

  actions: {
    can(permission) {
      if (!permission) return true;
      return this.permissions.includes(permission);
    },

    async bootstrap() {
      if (this.initialized) return;
      try {
        const [setup, license] = await Promise.all([
          api.get('/setup/status', { skipAuthRedirect: true }),
          api.get('/license/status', { skipAuthRedirect: true }),
        ]);
        this.setupCompleted = Boolean(setup.setup_completed);
        this.storeName = setup.store_name || 'TokoKu';
        this.license = license;

        if (getToken()) {
          try {
            const me = await api.get('/auth/me', { skipAuthRedirect: true });
            this.user = me.user;
          } catch {
            setToken('');
            this.user = null;
          }
        }
      } finally {
        this.initialized = true;
      }
    },

    async refreshLicense() {
      this.license = await api.get('/license/status', { skipAuthRedirect: true });
      return this.license;
    },

    async login(username, password) {
      const res = await api.post('/auth/login', { username, password }, { skipAuthRedirect: true });
      setToken(res.token);
      this.user = res.user;
      await this.refreshLicense();
      return res.user;
    },

    async initializeSetup(payload) {
      const res = await api.post('/setup/initialize', payload, { skipAuthRedirect: true });
      setToken(res.token);
      this.user = res.user;
      this.storeName = payload.store_name || 'TokoKu';
      this.setupCompleted = true;
      await this.refreshLicense();
      return res;
    },

    async logout() {
      try {
        await api.post('/auth/logout', {}, { skipAuthRedirect: true });
      } catch {
        // ignore
      }
      setToken('');
      this.user = null;
    },
  },
});
