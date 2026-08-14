<template>
  <div class="bg-white rounded-xl shadow-sm border p-6">
    <div class="flex items-center">
      <div :class="['p-3 rounded-lg', fondo]">
        <slot name="icon" />
      </div>
      <div class="ml-4 min-w-0">
        <p class="text-sm text-gray-500">{{ label }}</p>
        <p class="text-2xl font-bold text-gray-900 truncate">{{ value }}</p>
        <p v-if="hint" class="text-xs text-gray-400 mt-0.5">{{ hint }}</p>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed } from 'vue';

const props = defineProps({
  label: String,
  value: [String, Number],
  hint: String,
  color: { type: String, default: 'blue' },
});

// Las clases se escriben completas porque Tailwind sólo emite las que
// encuentra literales en el fuente; interpolarlas las dejaría sin estilo.
const fondos = {
  blue: 'bg-blue-100',
  green: 'bg-green-100',
  purple: 'bg-purple-100',
  orange: 'bg-orange-100',
  red: 'bg-red-100',
  teal: 'bg-teal-100',
};

const fondo = computed(() => fondos[props.color] || fondos.blue);
</script>
