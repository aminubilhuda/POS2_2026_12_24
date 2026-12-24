<template>
  <div class="center-screen">
    <div class="auth-card" style="max-width:520px;">
      <div class="t-title">Aktivasi Lisensi Offline</div>
      <div class="t-caption">
        Masa demo 14 hari telah berakhir atau jam perangkat tidak sinkron. Kirim ID Perangkat di bawah ini untuk mendapatkan kode aktivasi Ed25519.
      </div>

      <div class="card" style="margin:0;background:var(--surface);">
        <div class="t-caption fw-800">ID Perangkat</div>
        <div class="t-title tabular" style="color:var(--primary-text);letter-spacing:0.06em;">
          {{ auth.license?.device_id || '-' }}
        </div>
        <div class="t-caption" style="margin-top:4px;">Status: <strong>{{ auth.license?.status }}</strong></div>
      </div>

      <form style="display:flex;flex-direction:column;gap:12px;" @submit.prevent="activate">
        <div class="form-field">
          <label class="form-label">Kode Aktivasi (Ed25519)</label>
          <textarea v-model="code" class="form-textarea" rows="3" required placeholder="Tempel kode aktivasi di sini..."></textarea>
        </div>
        <button type="submit" class="btn-pill btn-primary btn-lg" :disabled="saving">
          {{ saving ? 'Memverifikasi...' : 'Aktifkan Lisensi' }}
        </button>
      </form>
    </div>
  </div>
</template>

<script setup>
import { ref } from 'vue';
import { useRouter } from 'vue-router';
import { api } from '../lib/api';
import { useAuthStore } from '../stores/auth';
import { useToastStore } from '../stores/toast';

const auth = useAuthStore();
const toast = useToastStore();
const router = useRouter();

const code = ref('');
const saving = ref(false);

async function activate() {
  saving.value = true;
  try {
    await api.post('/license/activate', { activation_code: code.value.trim() });
    await auth.refreshLicense();
    toast.success('Lisensi aktif!');
    router.push(auth.isAuthenticated ? '/dashboard' : '/login');
  } catch (e) {
    toast.error(e.message);
  } finally {
    saving.value = false;
  }
}
</script>
