<script setup lang="ts">
import { tanggalPendek } from '@/lib/waktu'
import { computed, onMounted, ref, watch } from 'vue'
import StafLayout from '@/components/StafLayout.vue'
import { apiClient } from '@/api/client'
import { useAuthStore } from '@/stores/auth'
import { LABEL_LAPORAN, basisLaporan, cetakDaftarHadirRuang, cetakLaporan, jenisUntukRole, type JenisLaporan } from '@/lib/laporan'

interface Opsi {
  id: number
  label: string
}

const auth = useAuthStore()
const jenisTersedia = computed(() => jenisUntukRole(auth.role))
const jenis = ref<JenisLaporan>('daftar-hadir')
const jadwalOpsi = ref<Opsi[]>([])
const sesiOpsi = ref<Opsi[]>([])
const kelasOpsi = ref<Opsi[]>([])
const jadwalId = ref<number | null>(null)
const sesiId = ref<number | null>(null)
const kelasId = ref<number | ''>('')
const sedangProses = ref(false)
const percobaan = ref(0)
const errorMessage = ref('')
const feedback = ref('')

const tahunOpsi = ref<Opsi[]>([])
const ruangOpsi = ref<Opsi[]>([])
const tahunId = ref<number | null>(null)
const ruangId = ref<number | ''>('')
const judulUjian = ref('')
const tanggalUjian = ref('')

const basis = computed(() => basisLaporan(jenis.value))
const siap = computed(() => {
  if (basis.value === 'pemetaan') return tahunId.value !== null
  return basis.value === 'jadwal' ? jadwalId.value !== null : sesiId.value !== null
})
const pakaiKelas = computed(() => jenis.value === 'rekap-nilai')

/** Pilihan tahun ajaran dan ruang hanya dimuat saat daftar hadir dari pemetaan dipilih. */
async function muatPemetaan() {
  if (tahunOpsi.value.length > 0) return
  try {
    const [tahun, ruang] = await Promise.all([apiClient.get('/tahun-ajaran'), apiClient.get('/ruang')])
    const daftarTahun: Array<{ id: number; nama: string; semester: number; aktif: boolean }> = tahun.data.data ?? []
    tahunOpsi.value = daftarTahun.map((t) => ({ id: t.id, label: `${t.nama} (Semester ${t.semester})${t.aktif ? ' - aktif' : ''}` }))
    tahunId.value = (daftarTahun.find((t) => t.aktif) ?? daftarTahun[0])?.id ?? null
    ruangOpsi.value = (ruang.data.data ?? []).map((r: { id: number; kode?: string | null; nama: string }) => ({
      id: r.id,
      label: r.kode ? `${r.kode} - ${r.nama}` : r.nama
    }))
  } catch (err) {
    errorMessage.value = err instanceof Error ? err.message : 'Gagal memuat tahun ajaran dan ruang.'
  }
}

async function muat() {
  try {
    const [jadwal, sesi, kelas] = await Promise.all([
      apiClient.get('/jadwal'),
      apiClient.get('/pengawasan/sesi'),
      apiClient.get('/kelas')
    ])
    jadwalOpsi.value = (jadwal.data.data ?? []).map((j: { id: number; nama: string; mapel?: { nama: string } }) => ({
      id: j.id,
      label: `${j.nama}${j.mapel ? ` - ${j.mapel.nama}` : ''}`
    }))
    sesiOpsi.value = (sesi.data.data ?? []).map(
      (s: { id: number; jadwal: string; mapel: string; ruang: string; tanggal: string | null; sesi_ke: number }) => ({
        id: s.id,
        label: `${tanggalPendek(s.tanggal)} ${s.jadwal} - ${s.mapel ?? ''} (${s.ruang ?? 'Ruang'}, sesi ${s.sesi_ke})`.trim()
      })
    )
    kelasOpsi.value = (kelas.data.data ?? []).map((k: { id: number; nama: string }) => ({ id: k.id, label: k.nama }))
    jadwalId.value = jadwalOpsi.value[0]?.id ?? null
    sesiId.value = sesiOpsi.value[0]?.id ?? null
    if (!jenisTersedia.value.includes(jenis.value)) jenis.value = jenisTersedia.value[0] ?? 'daftar-hadir'
  } catch (err) {
    errorMessage.value = err instanceof Error ? err.message : 'Gagal memuat pilihan dokumen.'
  }
}

async function cetak() {
  if (!siap.value || sedangProses.value) return
  sedangProses.value = true
  percobaan.value = 0
  errorMessage.value = ''
  feedback.value = ''
  try {
    if (basis.value === 'pemetaan') {
      await cetakDaftarHadirRuang({
        tahun_ajaran_id: tahunId.value as number,
        ruang_id: ruangId.value === '' ? undefined : ruangId.value,
        judul: judulUjian.value,
        tanggal: tanggalUjian.value || undefined
      })
    } else {
      await cetakLaporan(
        jenis.value,
        {
          jadwal_id: jadwalId.value ?? undefined,
          sesi_ruang_id: sesiId.value ?? undefined,
          kelas_id: pakaiKelas.value && kelasId.value !== '' ? kelasId.value : undefined
        },
        { onPercobaan: (ke) => (percobaan.value = ke) }
      )
    }
    feedback.value = `${LABEL_LAPORAN[jenis.value]} berhasil dibuat dan diunduh.`
  } catch (err) {
    errorMessage.value = err instanceof Error ? err.message : 'Gagal membuat dokumen.'
  } finally {
    sedangProses.value = false
  }
}

watch(jenis, () => {
  feedback.value = ''
  errorMessage.value = ''
  if (basis.value === 'pemetaan') void muatPemetaan()
})
onMounted(muat)
</script>

<template>
  <StafLayout>
    <div class="mx-auto max-w-2xl space-y-4">
      <div>
        <h1 class="text-2xl font-bold tracking-tight text-slate-900">Cetak Dokumen</h1>
        <p class="text-sm text-slate-500">Buat file Excel daftar hadir (per sesi, semua ruang, atau langsung dari pemetaan ruangan) dan rekap nilai. Setiap ruang berada di lembar kerja sendiri, siap dicetak pada kertas A4.</p>
      </div>

      <div v-if="errorMessage" class="rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-700" role="alert">{{ errorMessage }}</div>
      <div v-if="feedback" class="rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-800" role="status">{{ feedback }}</div>

      <div class="card space-y-3 bg-white p-4">
        <label class="block text-xs font-semibold text-slate-600">
          Jenis dokumen
          <select v-model="jenis" class="input mt-1">
            <option v-for="j in jenisTersedia" :key="j" :value="j">{{ LABEL_LAPORAN[j] }}</option>
          </select>
        </label>

        <label v-if="basis === 'jadwal'" class="block text-xs font-semibold text-slate-600">
          Jadwal ujian
          <select v-model="jadwalId" class="input mt-1">
            <option v-for="j in jadwalOpsi" :key="j.id" :value="j.id">{{ j.label }}</option>
          </select>
        </label>
        <label v-else-if="basis === 'sesi'" class="block text-xs font-semibold text-slate-600">
          Sesi ruang
          <select v-model="sesiId" class="input mt-1">
            <option v-for="s in sesiOpsi" :key="s.id" :value="s.id">{{ s.label }}</option>
          </select>
        </label>
        <template v-else>
          <label class="block text-xs font-semibold text-slate-600">
            Tahun ajaran
            <select id="cetak-tahun" v-model="tahunId" class="input mt-1">
              <option v-for="t in tahunOpsi" :key="t.id" :value="t.id">{{ t.label }}</option>
            </select>
          </label>
          <label class="block text-xs font-semibold text-slate-600">
            Ruang
            <select id="cetak-ruang" v-model="ruangId" class="input mt-1">
              <option value="">Semua ruang (satu lembar kerja per ruang)</option>
              <option v-for="r in ruangOpsi" :key="r.id" :value="r.id">{{ r.label }}</option>
            </select>
          </label>
          <label class="block text-xs font-semibold text-slate-600">
            Nama ujian (opsional, dicetak di kop)
            <input id="cetak-judul" v-model="judulUjian" maxlength="150" class="input mt-1" placeholder="Contoh: Penilaian Akhir Semester Ganjil" />
          </label>
          <label class="block text-xs font-semibold text-slate-600">
            Tanggal ujian (opsional)
            <input id="cetak-tanggal" v-model="tanggalUjian" type="date" class="input mt-1" />
          </label>
        </template>
        <p v-if="basis === 'sesi' && sesiOpsi.length === 0" class="text-xs text-amber-700">Belum ada sesi yang bisa Anda cetak (pengawas hanya sesi yang ditugaskan).</p>

        <label v-if="pakaiKelas" class="block text-xs font-semibold text-slate-600">
          Kelas (opsional)
          <select v-model="kelasId" class="input mt-1">
            <option value="">Semua kelas</option>
            <option v-for="k in kelasOpsi" :key="k.id" :value="k.id">{{ k.label }}</option>
          </select>
        </label>

        <button class="btn-primary w-full" :disabled="!siap || sedangProses" @click="cetak">
          {{ sedangProses ? `Membuat Excel... (${percobaan})` : 'Buat & Unduh Excel' }}
        </button>
      </div>
    </div>
  </StafLayout>
</template>
