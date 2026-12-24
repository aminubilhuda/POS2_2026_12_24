<template>
  <div class="center-screen">
    <form class="auth-card" @submit.prevent="submit">
      <div style="display:flex;align-items:center;gap:12px;">
        <div class="brand-logo">
          <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="#052E16" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
            <path d="M4 7h16l-1.5 11a2 2 0 0 1-2 1.75H7.5a2 2 0 0 1-2-1.75L4 7Z"/>
            <path d="M9 7V5a3 3 0 0 1 6 0v2"/>
          </svg>
        </div>
        <div>
          <div class="t-title" style="color:var(--primary-text);">{{ auth.storeName }}</div>
          <div class="t-caption">Masuk ke Aplikasi Kasir Desktop</div>
        </div>
      </div>

      <div class="form-field">
        <label class="form-label" for="loginUsername">Username</label>
        <input id="loginUsername" v-model="username" class="form-input" required autofocus placeholder="Masukkan username" />
      </div>

      <div class="form-field">
        <label class="form-label" for="loginPassword">Password</label>
        <input id="loginPassword" v-model="password" type="password" class="form-input" required placeholder="Masukkan password" />
      </div>

      <div v-if="errorMsg" class="t-caption fw-800" style="color:var(--danger);">{{ errorMsg }}</div>

      <button type="submit" class="btn-pill btn-primary btn-lg" :disabled="loading">
        {{ loading ? 'Memeriksa...' : 'Masuk' }}
      </button>

      <div class="t-caption" style="text-align:center;">
        Bekerja 100% offline di PC lokal Anda.
      </div>
    </form>
  </div>
</template>

<script setup>
import { ref } from 'vue';
import { useRouter } from 'vue-router';
import { useAuthStore } from '../stores/auth';
import { useToastStore } from '../stores/toast';

const auth = useAuthStore();
const toast = useToastStore();
const router = useRouter();

const username = ref('');
const password = ref('');
const errorMsg = ref('');
const loading = ref(false);

async function submit() {
  errorMsg.value = '';
  loading.value = true;
  try {
    await auth.login(username.value.trim(), password.value);
    toast.success(`Selamat datang, ${auth.user.name}`);
    if (auth.license && !auth.license.is_valid) {
      router.push('/license');
    } else if (auth.can('sale.create')) {
      router.push('/kasir');
    } else {
      router.push('/dashboard');
    }
  } catch (e) {
    errorMsg.value = e.message;
  } finally {
    loading.value = false;
  }
}
</script>
