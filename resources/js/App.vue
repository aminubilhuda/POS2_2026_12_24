<template>
  <div class="toast-stack" aria-live="polite">
    <div v-for="t in toast.items" :key="t.id" class="toast" :class="t.type">
      {{ t.message }}
    </div>
  </div>
  <RouterView />
</template>

<script setup>
import { useToastStore } from './stores/toast';

const toast = useToastStore();
</script>
