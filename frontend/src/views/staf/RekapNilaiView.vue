<script setup lang="ts">
import TabelMemuat from '@/components/TabelMemuat.vue'
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import StafLayout from '@/components/StafLayout.vue'
import { apiClient } from '@/api/client'
import FilterJadwal from '@/components/FilterJadwal.vue'
import { labelStatusNilai } from '@/lib/koreksi'

interface BarisNilai {
  peserta_id: number
  nama_siswa: string
  nis: string
  kelas: string
  status_peserta: string
  /** Tidak pernah memulai ujian hingga sesinya berakhir: nilai 0 dihitung otomatis. */
  tidak_mengerjakan?: boolean
  nilai_status: string | null
  total: string | null
  maksimal: string | null
  nilai_akhir: string | null
}

const jadwalId = ref<number | null>(null)
const kelasId = ref<number | ''>('')
const baris = ref<BarisNilai[]>([])
const keyword = ref('')
const loading = ref(false)
const errorMessage = ref('')

const tampil = computed(() => {
  const k = keyword.value.trim().toLowerCase()
  return k ? baris.value.filter((b) => b.nama_siswa?.toLowerCase().includes(k) || b.nis?.includes(k)) : baris.value
})
const UKURAN_HALAMAN = 25
const halaman = ref(1)
const totalHalaman = computed(() => Math.max(1, Math.ceil(tampil.value.length / UKURAN_HALAMAN)))
const tampilHalaman = computed(() => tampil.value.slice((halaman.value - 1) * UKURAN_HALAMAN, halaman.value * UKURAN_HALAMAN))
const infoHalaman = computed(() => {
  const total = tampil.value.length
  return { total, dari: total === 0 ? 0 : (halaman.value - 1) * UKURAN_HALAMAN + 1, sampai: Math.min(total, halaman.value * UKURAN_HALAMAN) }
})
const menunggu = computed(() => baris.value.filter((b) => b.status_peserta === 'selesai' && b.nilai_status !== 'final').length)
const final = computed(() => baris.value.filter((b) => b.nilai_status === 'final' && !b.tidak_mengerjakan).length)
const tidakMengerjakan = computed(() => baris.value.filter((b) => b.tidak_mengerjakan).length)

const INTERVAL_MS = 30_000
const otomatis = ref(true)
const diperbarui = ref('')
/** Hanya balasan permintaan terakhir yang dipakai, agar balasan lama tidak menimpa pilihan baru. */
let permintaan = 0

/** `senyap`: penyegaran tanpa kerangka pemuatan; data lama dipertahankan bila gagal. */
async function muatNilai(senyap = false) {
  if (!jadwalId.value) return
  const nomor = ++permintaan
  if (!senyap) {
    baris.value = []
    diperbarui.value = ''
    loading.value = true
  }
  errorMessage.value = ''
  try {
    const res = await apiClient.get('/nilai', {
      params: kelasId.value !== '' ? { jadwal_id: jadwalId.value, kelas_id: kelasId.value } : { jadwal_id: jadwalId.value }
    })
    if (nomor !== permintaan) return
    baris.value = res.data.data ?? []
    diperbarui.value = new Date().toLocaleTimeString('id-ID')
  } catch (err) {
    if (nomor !== permintaan) return
    errorMessage.value = err instanceof Error ? err.message : 'Gagal memuat rekap nilai.'
  } finally {
    if (nomor === permintaan) loading.value = false
  }
}

const timer = setInterval(() => {
  if (otomatis.value && !loading.value && document.visibilityState === 'visible') void muatNilai(true)
}, INTERVAL_MS)
onBeforeUnmount(() => clearInterval(timer))

watch([jadwalId, kelasId], () => muatNilai())
// Pencarian atau pilihan baru: kembali ke halaman pertama. Penyegaran otomatis mempertahankan halaman.
watch([keyword, jadwalId, kelasId], () => {
  halaman.value = 1
})
watch(totalHalaman, (total) => {
  if (halaman.value > total) halaman.value = total
})
</script>

<template>
  <StafLayout>
    <div class="space-y-4">
      <div>
        <h1 class="text-2xl font-bold tracking-tight text-slate-900">Rekap Nilai</h1>
        <p class="text-sm text-slate-500">Nilai bersifat sementara sampai seluruh essay selesai dikoreksi.</p>
      </div>
      <div v-if="errorMessage" class="rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-700" role="alert">{{ errorMessage }}</div>

      <FilterJadwal v-model:jadwal-id="jadwalId" v-model:kelas-id="kelasId" @error="errorMessage = $event">
        <label class="min-w-0 text-xs font-semibold text-slate-600">
          Cari nama / NIS
          <input v-model="keyword" class="input mt-1 !min-h-0 !py-2 text-sm" placeholder="Ketik untuk mencari..." />
        </label>
        <template #ringkasan>
          <span class="rounded-full bg-emerald-100 px-2.5 py-1 font-semibold text-emerald-800">Final: <strong>{{ final }}</strong></span>
          <span class="rounded-full bg-amber-100 px-2.5 py-1 font-semibold text-amber-800">Menunggu koreksi essay: <strong>{{ menunggu }}</strong></span>
          <span v-if="tidakMengerjakan" class="rounded-full bg-red-100 px-2.5 py-1 font-semibold text-red-800">Tidak mengerjakan: <strong>{{ tidakMengerjakan }}</strong></span>
          <span class="rounded-full bg-slate-100 px-2.5 py-1 font-semibold text-slate-700">Total peserta: <strong>{{ baris.length }}</strong></span>
        </template>
      </FilterJadwal>

      <div v-if="jadwalId" class="flex flex-wrap items-center gap-3 text-xs text-slate-600">
        <label class="flex items-center gap-2 font-medium">
          <input v-model="otomatis" type="checkbox" class="h-4 w-4" />
          Segarkan otomatis tiap 30 detik
        </label>
        <button type="button" class="font-semibold text-brand-600" @click="muatNilai(true)">Segarkan sekarang</button>
        <span v-if="diperbarui" role="status">Diperbarui {{ diperbarui }}</span>
      </div>

      <div class="card overflow-x-auto bg-white">
        <table class="w-full min-w-[640px] text-left text-sm">
          <thead class="border-b border-slate-200 bg-slate-50 text-xs text-slate-500">
            <tr>
              <th class="px-3 py-2">Nama</th>
              <th class="px-3 py-2">NIS</th>
              <th class="px-3 py-2">Kelas</th>
              <th class="px-3 py-2 text-right">Skor</th>
              <th class="px-3 py-2 text-right">Nilai</th>
              <th class="px-3 py-2">Status</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="b in tampilHalaman" :key="b.peserta_id" class="border-b border-slate-100">
              <td class="px-3 py-2 font-medium text-slate-900">{{ b.nama_siswa }}</td>
              <td class="px-3 py-2">{{ b.nis }}</td>
              <td class="px-3 py-2">{{ b.kelas }}</td>
              <td class="px-3 py-2 text-right">{{ b.total ?? '-' }} / {{ b.maksimal ?? '-' }}</td>
              <td class="px-3 py-2 text-right font-bold">{{ b.nilai_akhir ?? '-' }}</td>
              <td class="px-3 py-2">
                <span v-if="b.tidak_mengerjakan" class="rounded-full bg-red-100 px-2 py-0.5 text-xs font-semibold text-red-800">Tidak mengerjakan</span>
                <span v-else class="rounded-full px-2 py-0.5 text-xs font-semibold" :class="labelStatusNilai(b.nilai_status, b.status_peserta).kelas">
                  {{ labelStatusNilai(b.nilai_status, b.status_peserta).teks }}
                </span>
              </td>
            </tr>
            <TabelMemuat v-if="loading && tampil.length === 0" :kolom="6" />
            <tr v-if="!loading && tampil.length === 0">
              <td colspan="6" class="px-3 py-8 text-center text-slate-500">Belum ada data nilai.</td>
            </tr>
          </tbody>
        </table>
      </div>

      <nav v-if="infoHalaman.total > UKURAN_HALAMAN" class="flex flex-col gap-2 rounded-2xl border border-slate-200 bg-white px-4 py-3 text-xs text-slate-600 sm:flex-row sm:items-center sm:justify-between" aria-label="Paginasi">
        <span>Menampilkan {{ infoHalaman.dari }}-{{ infoHalaman.sampai }} dari {{ infoHalaman.total }}</span>
        <div class="flex items-center gap-2">
          <button class="btn-secondary !min-h-0 !py-1.5 text-xs" :disabled="halaman <= 1" @click="halaman--">Sebelumnya</button>
          <span class="font-mono">{{ halaman }} / {{ totalHalaman }}</span>
          <button class="btn-secondary !min-h-0 !py-1.5 text-xs" :disabled="halaman >= totalHalaman" @click="halaman++">Berikutnya</button>
        </div>
      </nav>
    </div>
  </StafLayout>
</template>
