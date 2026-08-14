<template>
  <div :class="['h-2 bg-gray-100 rounded-full overflow-hidden', ancho]">
    <div :class="['h-full rounded-full', color]" :style="{ width: `${Math.min(100, Math.max(0, pct))}%` }" />
  </div>
</template>

<script setup>
defineProps({
  pct: { type: Number, default: 0 },
  // Clase completa, no interpolada: Tailwind necesita verla literal.
  color: { type: String, default: 'bg-blue-500' },
  ancho: { type: String, default: 'w-32' },
});
</script>
