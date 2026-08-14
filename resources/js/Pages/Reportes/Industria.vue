<template>
  <AuthenticatedLayout>
    <template #header>Reportería de industria</template>

    <div class="space-y-6">
      <!-- Cobertura: de dónde salen los números -->
      <div class="bg-white rounded-xl shadow-sm border p-4 flex flex-wrap items-center justify-between gap-3">
        <p class="text-sm text-gray-600">
          <span class="font-medium text-gray-900">{{ resumen.agencias }} agencias</span>
          · {{ formatoEntero(resumen.servicios) }} servicios
          · {{ resumen.periodo_desde }} a {{ resumen.periodo_hasta }}
          · <span :class="resumen.cobertura_destino < 0.3 ? 'text-amber-700' : 'text-gray-600'">
            {{ formatoPct(resumen.cobertura_destino) }} de las ventas con destino cargado
          </span>
        </p>
        <div class="flex items-center gap-4">
          <p class="text-xs text-gray-400">
            Última carga: {{ resumen.ultima_corrida || 'sin registro' }}
          </p>
          <a
            :href="route('reportes.pdf')"
            class="inline-flex items-center px-4 py-2 bg-blue-600 text-white text-sm rounded-lg hover:bg-blue-700 transition-colors"
          >
            <svg class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
            </svg>
            Reporte en PDF
          </a>
        </div>
      </div>

      <!-- Indicadores principales -->
      <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-6">
        <StatCard label="Ventas" :value="formatoUsd(resumen.ventas_usd)" color="blue" hint="dólares al cambio de la venta">
          <template #icon>
            <svg class="w-6 h-6 text-blue-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 9v1" />
            </svg>
          </template>
        </StatCard>

        <StatCard label="Ticket promedio" :value="formatoUsd(resumen.ticket_promedio)" color="green" hint="por servicio vendido">
          <template #icon>
            <svg class="w-6 h-6 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 7h.01M7 3h5c.512 0 1.024.195 1.414.586l7 7a2 2 0 010 2.828l-7 7a2 2 0 01-2.828 0l-7-7A1.994 1.994 0 013 12V7a4 4 0 014-4z" />
            </svg>
          </template>
        </StatCard>

        <StatCard label="Pasajeros" :value="formatoEntero(resumen.pax)" color="purple" hint="en servicios vigentes">
          <template #icon>
            <svg class="w-6 h-6 text-purple-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z" />
            </svg>
          </template>
        </StatCard>

        <StatCard label="Anticipación aérea" :value="`${resumen.aereo_anticipacion} días`" color="teal"
                  :hint="`${formatoEntero(resumen.aereo_tramos)} tramos · ${resumen.aereo_agencias} agencias`">
          <template #icon>
            <svg class="w-6 h-6 text-teal-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
            </svg>
          </template>
        </StatCard>
      </div>

      <!-- Mix de producto: cubre el 100% de la facturación -->
      <div class="bg-white rounded-xl shadow-sm border p-6">
        <div class="flex items-center justify-between mb-1">
          <h3 class="text-lg font-semibold text-gray-900">Mix de producto</h3>
          <a :href="route('reportes.export', 'mix')" class="text-sm text-blue-600 hover:text-blue-700">Descargar CSV</a>
        </div>
        <p class="text-sm text-gray-500 mb-4">Sobre el total facturado; no depende de que el destino esté cargado.</p>

        <div class="space-y-3">
          <div v-for="p in mix.items" :key="p.id" class="flex items-center gap-4">
            <span class="w-44 text-sm text-gray-700 truncate">{{ p.nombre }}</span>
            <BarraProgreso :pct="(p.usd / maxMix) * 100" color="bg-blue-500" ancho="flex-1" />
            <span class="w-28 text-sm text-gray-900 text-right tabular-nums">{{ formatoUsd(p.usd) }}</span>
            <span class="w-24 text-xs text-gray-500 text-right tabular-nums">ticket {{ formatoUsd(p.ticket) }}</span>
          </div>
        </div>
      </div>

      <!-- Estacionalidad -->
      <div class="bg-white rounded-xl shadow-sm border p-6">
        <div class="flex flex-wrap items-center justify-between gap-3 mb-1">
          <h3 class="text-lg font-semibold text-gray-900">Estacionalidad</h3>
          <div class="flex gap-2">
            <button
              v-for="opcion in ejes" :key="opcion.valor"
              @click="cambiarEje(opcion.valor)"
              :class="[
                'px-3 py-1 text-sm rounded-lg transition-colors',
                filters.eje === opcion.valor ? 'bg-blue-600 text-white' : 'bg-gray-100 text-gray-700 hover:bg-gray-200',
              ]"
            >
              {{ opcion.label }}
            </button>
          </div>
        </div>
        <p class="text-sm text-gray-500 mb-4">
          Por trimestre. La diferencia entre ambas curvas es la anticipación con que se compra.
        </p>

        <div class="flex items-end gap-2 h-40">
          <div v-for="t in estacionalidad.items" :key="t.id" class="flex-1 flex flex-col items-center gap-1">
            <div class="w-full bg-gray-100 rounded-t flex items-end" style="height: 120px">
              <div class="w-full bg-blue-500 rounded-t transition-all" :style="{ height: `${(t.usd / maxTrimestre) * 100}%` }" />
            </div>
            <span class="text-xs text-gray-500 whitespace-nowrap">{{ t.anio }}·T{{ t.trimestre }}</span>
          </div>
        </div>
      </div>

      <!-- Rutas aéreas: el destino acá viene completo -->
      <div class="bg-white rounded-xl shadow-sm border overflow-hidden">
        <div class="p-6 pb-4 flex flex-wrap items-center justify-between gap-3">
          <div>
            <h3 class="text-lg font-semibold text-gray-900">Rutas aéreas más demandadas</h3>
            <p class="text-sm text-gray-500">
              Origen y destino reales del GDS, de {{ resumen.aereo_agencias }} agencias emisoras.
            </p>
          </div>
          <a :href="route('reportes.export', 'rutas')" class="text-sm text-blue-600 hover:text-blue-700">Descargar CSV</a>
        </div>

        <div class="overflow-x-auto">
          <table class="w-full">
            <thead class="bg-gray-50 border-b">
              <tr>
                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Ruta</th>
                <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Tramos</th>
                <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Tarifa</th>
                <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Anticipación</th>
                <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Agencias</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-gray-200">
              <tr v-for="r in rutas.items" :key="r.id" class="hover:bg-gray-50">
                <td class="px-6 py-3 whitespace-nowrap">
                  <span class="font-mono text-sm font-medium text-gray-900">{{ r.origen }} → {{ r.destino }}</span>
                </td>
                <td class="px-6 py-3 text-right text-sm text-gray-900 tabular-nums">{{ formatoEntero(r.tramos) }}</td>
                <td class="px-6 py-3 text-right text-sm text-gray-900 tabular-nums">{{ formatoUsd(r.usd) }}</td>
                <td class="px-6 py-3 text-right text-sm text-gray-600 tabular-nums">{{ r.anticipacion }} días</td>
                <td class="px-6 py-3 text-right">
                  <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-teal-100 text-teal-800">
                    {{ r.agencias }}
                  </span>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <p class="px-6 py-3 text-xs text-gray-500 bg-gray-50 border-t">
          Se omiten {{ formatoEntero(rutas.suprimidas) }} rutas de {{ formatoEntero(rutas.total_celdas) }} por anonimato.
        </p>
      </div>

      <!-- Destinos de venta -->
      <div class="bg-white rounded-xl shadow-sm border overflow-hidden">
        <div class="p-6 pb-4 flex flex-wrap items-center justify-between gap-3">
          <div>
            <h3 class="text-lg font-semibold text-gray-900">Destinos por facturación</h3>
            <p class="text-sm text-amber-700">
              Cubre sólo el {{ formatoPct(resumen.cobertura_destino) }} de las ventas: el resto no tiene la ciudad cargada en origen.
            </p>
          </div>
          <a :href="route('reportes.export', 'destinos')" class="text-sm text-blue-600 hover:text-blue-700">Descargar CSV</a>
        </div>

        <div class="overflow-x-auto">
          <table class="w-full">
            <thead class="bg-gray-50 border-b">
              <tr>
                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Destino</th>
                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">País</th>
                <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Facturación</th>
                <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Pasajeros</th>
                <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Agencias</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-gray-200">
              <tr v-for="d in destinos.items" :key="d.id" class="hover:bg-gray-50">
                <td class="px-6 py-3 whitespace-nowrap text-sm font-medium text-gray-900">{{ d.destino }}</td>
                <td class="px-6 py-3 whitespace-nowrap text-sm text-gray-600">{{ d.pais }}</td>
                <td class="px-6 py-3 text-right text-sm text-gray-900 tabular-nums">{{ formatoUsd(d.usd) }}</td>
                <td class="px-6 py-3 text-right text-sm text-gray-600 tabular-nums">{{ formatoEntero(d.pax) }}</td>
                <td class="px-6 py-3 text-right">
                  <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-blue-100 text-blue-800">
                    {{ d.agencias }}
                  </span>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <p class="px-6 py-3 text-xs text-gray-500 bg-gray-50 border-t">
          Se omiten {{ formatoEntero(destinos.suprimidas) }} destinos de {{ formatoEntero(destinos.total_celdas) }} por anonimato.
        </p>
      </div>

      <!-- Metodología: si el reporte se vende, es parte del producto -->
      <div class="bg-gray-50 rounded-xl border p-6">
        <h3 class="text-sm font-semibold text-gray-900 mb-2">Cómo se construye este reporte</h3>
        <ul class="text-sm text-gray-600 space-y-1 list-disc list-inside">
          <li>
            Se omite toda celda con menos de {{ resumen.k_minimo }} agencias, o donde una sola supere el 50% del total,
            para que ninguna agencia pueda deducir las cifras de otra por resta.
          </li>
          <li>Los importes se expresan en dólares al tipo de cambio vigente en el momento de cada venta.</li>
          <li>Quedan afuera las licencias de prueba y demostración, y las bases sin actividad reciente.</li>
          <li>Las ventas anuladas y devueltas no suman; se informan aparte como tasa de anulación.</li>
          <li>Las rutas aéreas y las ventas por destino se miden por separado y no deben sumarse entre sí.</li>
        </ul>
      </div>
    </div>
  </AuthenticatedLayout>
</template>

<script setup>
import { computed } from 'vue';
import { router } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import StatCard from '@/Components/StatCard.vue';
import BarraProgreso from '@/Components/BarraProgreso.vue';

const props = defineProps({
  resumen: Object,
  destinos: Object,
  rutas: Object,
  estacionalidad: Object,
  mix: Object,
  filters: Object,
});

const ejes = [
  { valor: 'venta', label: 'Cuándo se vendió' },
  { valor: 'viaje', label: 'Cuándo se viaja' },
];

const maxMix = computed(() => Math.max(...props.mix.items.map((p) => p.usd), 1));
const maxTrimestre = computed(() => Math.max(...props.estacionalidad.items.map((t) => t.usd), 1));

const cambiarEje = (eje) => {
  router.get(route('reportes.industria'), { ...props.filters, eje }, {
    preserveState: true,
    preserveScroll: true,
  });
};

const formatoUsd = (n) =>
  'USD ' + new Intl.NumberFormat('es-AR', { maximumFractionDigits: 0 }).format(n || 0);

const formatoEntero = (n) => new Intl.NumberFormat('es-AR').format(n || 0);

const formatoPct = (n) => `${((n || 0) * 100).toFixed(1)}%`;
</script>
