<template>
  <div class="center-screen">
    <form class="auth-card" style="max-width:520px;" @submit.prevent="submit">
      <div style="display:flex;align-items:center;gap:12px;">
        <div class="brand-logo">
          <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="#052E16" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
            <path d="M4 7h16l-1.5 11a2 2 0 0 1-2 1.75H7.5a2 2 0 0 1-2-1.75L4 7Z"/>
            <path d="M9 7V5a3 3 0 0 1 6 0v2"/>
          </svg>
        </div>
        <div>
          <div class="t-title">Setup Awal Toko</div>
          <div class="t-caption">Lengkapi identitas toko, akun Owner, dan printer struk.</div>
        </div>
      </div>

      <div class="form-field">
        <label class="form-label">Nama Toko *</label>
        <input v-model="form.store_name" class="form-input" required placeholder="Contoh: TokoKu Mart" />
      </div>

      <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
        <div class="form-field">
          <label class="form-label">Telepon Toko</label>
          <input v-model="form.store_phone" class="form-input" placeholder="0812-xxxx-xxxx" />
        </div>
        <div class="form-field">
          <label class="form-label">Lebar Kertas Struk</label>
          <select v-model="form.printer_paper_width" class="form-select">
            <option value="80">80 mm</option>
            <option value="58">58 mm</option>
          </select>
        </div>
      </div>

      <div class="form-field">
        <label class="form-label">Alamat Toko</label>
        <input v-model="form.store_address" class="form-input" placeholder="Jl. Merdeka No. 10" />
      </div>

      <div class="form-field">
        <label class="form-label">Nama / Path Printer (opsional)</label>
        <input v-model="form.printer_name" class="form-input" placeholder="Contoh: \\localhost\POS-80 atau tcp://192.168.1.50:9100" />
      </div>

      <hr style="border:none;border-top:1px solid var(--border);" />

      <div class="form-field">
        <label class="form-label">Nama Owner *</label>
        <input v-model="form.owner_name" class="form-input" required placeholder="Pemilik Toko" />
      </div>

      <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
        <div class="form-field">
          <label class="form-label">Username Owner *</label>
          <input v-model="form.owner_username" class="form-input" required placeholder="owner" />
        </div>
        <div class="form-field">
          <label class="form-label">Password Owner * (min 6)</label>
          <input v-model="form.owner_password" type="password" class="form-input" required minlength="6" />
        </div>
      </div>

      <button type="submit" class="btn-pill btn-primary btn-lg" :disabled="saving">
        {{ saving ? 'Menyimpan...' : 'Simpan & Mulai Aplikasi' }}
      </button>
    </form>
  </div>
</template>

<script setup>
import { reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useAuthStore } from '../stores/auth';
import { useToastStore } from '../stores/toast';

const auth = useAuthStore();
const toast = useToastStore();
const router = useRouter();
const saving = ref(false);

const form = reactive({
  store_name: 'TokoKu',
  store_address: '',
  store_phone: '',
  printer_name: '',
  printer_paper_width: '80',
  owner_name: 'Pemilik Toko',
  owner_username: 'owner',
  owner_password: '',
});

async function submit() {
  saving.value = true;
  try {
    await auth.initializeSetup(form);
    toast.success('Setup awal selesai! Selamat datang.');
    router.push('/dashboard');
  } catch (e) {
    toast.error(e.message);
  } finally {
    saving.value = false;
  }
}
</script>
