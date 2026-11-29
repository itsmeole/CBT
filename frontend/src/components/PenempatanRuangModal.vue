<script setup lang="ts">
import { tanggalPendek } from '@/lib/waktu'
import { computed, onMounted, ref } from 'vue'
import { apiClient } from '@/api/client'
import { statusPilihan, toggleSemua } from '@/lib/pilihSemua'
import { ringkasPerRuang, susunPayloadPenempatan, validasiPenempatan, type PetaPenempatan } from '@/lib/penempatan'

/**
 * Penempatan peserta ke ruang ujian untuk satu jadwal. Ruang tiap siswa mengikuti pemetaan tetap
 * (Master Data > Pemetaan Ruangan); di sini cukup memilih kelas peserta dan waktu sesi.
 */
const props = defineProps<{
  jadwal: { id: number; nama: string; tanggal: string; tahun_ajaran_id: number; tingkat?: string | null }
}>()
const emit = defineEmits<{ (e: 'close'): void; (e: 'saved'): void; (e: 'ke-pemetaan'): void }>()

interface KelasItem {
  id: number
  nama: string
  tahun_ajaran_id: number
  tingkat?: string | number | null
}
interface SiswaItem {
  id: number
  nis: string
  kelas_id: number
  nama?: string
  user?: { name: string }
  kelas?: { nama: string }
}
interface RuangItem {
  id: number
  nama: string
  kode?: string | null
  kapasitas: number
}

const kelasList = ref<KelasItem[]>([])
const siswaList = ref<SiswaItem[]>([])
const ruangList = ref<RuangItem[]>([])
const pemetaan = ref<PetaPenempatan>({})
const sudahDitempatkan = ref<Set<number>>(new Set())
const jumlahSesiAda = ref(0)

const sesiKe = ref(1)
const jamMulai = ref('08:00')
const jamAkhir = ref('09:30')
const kelasDipilih = ref<number[]>([])

const loading = ref(true)
const menyimpan = ref(false)
const konfirmasiReset = ref(false)
const pesanError = ref('')
const pesanInfo = ref('')

// Mapel khusus satu tingkat hanya menawarkan kelas di tingkat itu.
const kelasTahunIni = computed(() => kelasList.value.filter((k) => k.tahun_ajaran_id === props.jadwal.tahun_ajaran_id && (!props.jadwal.tingkat || String(k.tingkat) === String(props.jadwal.tingkat))))
const statusKelas = computed(() => statusPilihan(kelasTahunIni.value.map((k) => k.id), kelasDipilih.value))
function pilihSemuaKelas() {
  kelasDipilih.value = toggleSemua(kelasTahunIni.value.map((k) => k.id), kelasDipilih.value)
}

const kandidat = computed(() => siswaList.value.filter((s) => kelasDipilih.value.includes(s.kelas_id) && !sudahDitempatkan.value.has(s.id)))
const kandidatIds = computed(() => kandidat.value.map((s) => s.id))
const belumDipetakan = computed(() => kandidat.value.filter((s) => pemetaan.value[s.id] === undefined))
const namaSiswa = (s: SiswaItem) => s.nama ?? s.user?.name ?? '-'

/** Peta penempatan jadwal ini = pemetaan tetap, hanya untuk siswa peserta. */
const peta = computed<PetaPenempatan>(() => {
  const hasil: PetaPenempatan = {}
  for (const id of kandidatIds.value) if (pemetaan.value[id] !== undefined) hasil[id] = pemetaan.value[id]
  return hasil
})
const ruangTerpakai = computed(() => ruangList.value.filter((r) => Object.values(peta.value).includes(r.id)))
const ringkasan = computed(() => ringkasPerRuang(peta.value, ruangTerpakai.value))
const validasi = computed(() => {
  if (kandidat.value.length === 0) return { ok: false, alasan: 'Pilih kelas peserta terlebih dahulu.' }
  if (belumDipetakan.value.length > 0) {
    return { ok: false, alasan: `${belumDipetakan.value.length} siswa belum dipetakan ke ruang. Atur dulu di Master Data > Pemetaan Ruangan.` }
  }
  return validasiPenempatan(peta.value, kandidatIds.value, ruangTerpakai.value)
})
const jamValid = computed(() => jamMulai.value !== '' && jamAkhir.value > jamMulai.value)

/** Siswa baru: dari kelas yang sudah ikut jadwal ini, tetapi belum tercatat sebagai peserta sesi mana pun. */
const siswaBaru = computed(() => {
  const kelasIkut = new Set(siswaList.value.filter((s) => sudahDitempatkan.value.has(s.id)).map((s) => s.kelas_id))
  return siswaList.value.filter((s) => kelasIkut.has(s.kelas_id) && !sudahDitempatkan.value.has(s.id))
})
const siswaBaruDipetakan = computed(() => siswaBaru.value.filter((s) => pemetaan.value[s.id] !== undefined))
const menyinkronkan = ref(false)

async function tambahkanSiswaBaru() {
  if (menyinkronkan.value) return
  menyinkronkan.value = true
  pesanError.value = ''
  pesanInfo.value = ''
  try {
    const res = await apiClient.post(`/jadwal/${props.jadwal.id}/penempatan/sinkron`)
    const { ditambahkan, dilewati } = res.data.data as { ditambahkan: number; dilewati: { nama: string; alasan: string }[] }
    await muat()
    const catatan = dilewati.length > 0 ? ` Tidak ditambahkan: ${dilewati.map((d) => `${d.nama} (${d.alasan})`).join('; ')}.` : ''
    pesanInfo.value = `${ditambahkan} siswa ditambahkan ke sesi yang sudah ada.${catatan}`
  } catch (err) {
    pesanError.value = err instanceof Error ? err.message : 'Gagal menambahkan siswa baru.'
  } finally {
    menyinkronkan.value = false
  }
}
const labelRuang = (r: { nama: string; kode?: string | null }) => (r.kode ? `${r.kode} · ${r.nama}` : r.nama)

async function muat() {
  loading.value = true
  try {
    const [kelas, siswa, ruang, ada, petaRes] = await Promise.all([
      apiClient.get('/kelas'),
      apiClient.get('/siswa'),
      apiClient.get('/ruang'),
      apiClient.get(`/jadwal/${props.jadwal.id}/penempatan`),
      apiClient.get('/pemetaan-ruang', { params: { tahun_ajaran_id: props.jadwal.tahun_ajaran_id } })
    ])
    kelasList.value = kelas.data.data ?? []
    siswaList.value = siswa.data.data ?? []
    ruangList.value = ruang.data.data ?? []
    const baru: PetaPenempatan = {}
    for (const p of (petaRes.data.data ?? []) as { siswa_id: number; ruang_id: number }[]) baru[p.siswa_id] = p.ruang_id
    pemetaan.value = baru
    const sesi: { sesi_ke: number; peserta: { siswa_id: number }[] }[] = ada.data.data.sesi ?? []
    jumlahSesiAda.value = sesi.length
    sudahDitempatkan.value = new Set(sesi.flatMap((s) => s.peserta.map((p) => p.siswa_id)))
    sesiKe.value = sesi.length > 0 ? Math.max(...sesi.map((s) => s.sesi_ke)) + 1 : 1
  } catch (err) {
    pesanError.value = err instanceof Error ? err.message : 'Gagal memuat data penempatan.'
  } finally {
    loading.value = false
  }
}

async function simpan() {
  if (!validasi.value.ok || !jamValid.value || menyimpan.value) return
  menyimpan.value = true
  pesanError.value = ''
  try {
    await apiClient.post(`/jadwal/${props.jadwal.id}/penempatan`, {
      sesi_ke: sesiKe.value,
      jam_mulai: jamMulai.value,
      jam_akhir: jamAkhir.value,
      penempatan: susunPayloadPenempatan(peta.value, ruangTerpakai.value)
    })
    emit('saved')
  } catch (err) {
    pesanError.value = err instanceof Error ? err.message : 'Gagal menyimpan penempatan.'
  } finally {
    menyimpan.value = false
  }
}

async function resetPenempatan() {
  menyimpan.value = true
  pesanError.value = ''
  try {
    await apiClient.delete(`/jadwal/${props.jadwal.id}/penempatan`)
    konfirmasiReset.value = false
    await muat()
    pesanInfo.value = 'Penempatan sebelumnya direset. Silakan atur ulang.'
  } catch (err) {
    pesanError.value = err instanceof Error ? err.message : 'Gagal mereset penempatan.'
  } finally {
    menyimpan.value = false
  }
}

onMounted(muat)
</script>

<template>
  <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-3" role="dialog" aria-modal="true" aria-labelledby="judul-penempatan">
    <div class="card flex max-h-[94vh] w-full max-w-3xl flex-col bg-white">
      <div class="flex items-start justify-between border-b border-slate-200 p-4">
        <div>
          <h2 id="judul-penempatan" class="text-lg font-bold text-slate-900">Penempatan Peserta ke Ruang</h2>
          <p class="text-xs text-slate-500">{{ jadwal.nama }} - {{ tanggalPendek(jadwal.tanggal) }}</p>
        </div>
        <button class="rounded-lg p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-600" aria-label="Tutup" @click="emit('close')">✕</button>
      </div>

      <p v-if="loading" class="p-8 text-center text-sm text-slate-500">Memuat data...</p>

      <div v-else class="flex-1 space-y-4 overflow-y-auto p-4">
        <div v-if="pesanError" class="rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-700" role="alert">{{ pesanError }}</div>
        <div v-if="pesanInfo" class="rounded-xl border border-sky-200 bg-sky-50 p-3 text-sm text-sky-800" role="status">{{ pesanInfo }}</div>

        <div v-if="jumlahSesiAda > 0" class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
          <span>Jadwal ini sudah memiliki {{ jumlahSesiAda }} sesi ruang dan {{ sudahDitempatkan.size }} peserta tertempatkan. Siswa tersebut tidak dihitung lagi di bawah.</span>
          <template v-if="!konfirmasiReset">
            <button class="btn-secondary !min-h-0 !py-1.5 text-xs" @click="konfirmasiReset = true">Reset Penempatan</button>
          </template>
          <span v-else class="flex items-center gap-2">
            <span class="text-xs font-semibold">Hapus semua sesi & penempatan jadwal ini?</span>
            <button class="btn-primary !min-h-0 !bg-red-600 !py-1.5 text-xs" :disabled="menyimpan" @click="resetPenempatan">Ya, reset</button>
            <button class="btn-secondary !min-h-0 !py-1.5 text-xs" @click="konfirmasiReset = false">Batal</button>
          </span>
        </div>

        <div v-if="siswaBaru.length > 0" class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-sky-200 bg-sky-50 p-3 text-sm text-sky-900" role="status">
          <span>
            <strong>{{ siswaBaru.length }} siswa baru</strong> di kelas peserta jadwal ini belum masuk daftar peserta
            ({{ siswaBaruDipetakan.length }} sudah dipetakan ke ruang). Tambahkan ke sesi yang sudah ada tanpa mereset penempatan.
          </span>
          <button id="btn-tambah-siswa-baru" class="btn-primary !min-h-0 !py-1.5 text-xs" :disabled="menyinkronkan || siswaBaruDipetakan.length === 0" @click="tambahkanSiswaBaru">
            {{ menyinkronkan ? 'Menambahkan...' : 'Tambahkan Siswa Baru' }}
          </button>
        </div>

        <section class="grid gap-3 sm:grid-cols-3" aria-label="Waktu sesi">
          <label class="text-xs font-semibold text-slate-600">
            Sesi ke
            <input v-model.number="sesiKe" type="number" min="1" max="20" class="input mt-1" />
          </label>
          <label class="text-xs font-semibold text-slate-600">
            Jam mulai
            <input v-model="jamMulai" type="time" class="input mt-1" />
          </label>
          <label class="text-xs font-semibold text-slate-600">
            Jam akhir
            <input v-model="jamAkhir" type="time" class="input mt-1" :aria-invalid="!jamValid" />
            <span v-if="!jamValid" class="mt-1 block font-normal text-red-700">Jam akhir harus setelah jam mulai.</span>
          </label>
        </section>

        <section aria-label="Pilih kelas">
          <h3 class="mb-1 text-xs font-bold text-slate-500">Kelas peserta</h3>
          <div class="overflow-hidden rounded-xl border border-slate-200">
            <label
              v-if="kelasTahunIni.length > 0"
              class="flex cursor-pointer items-center gap-2 border-b border-slate-200 bg-slate-50 px-3 py-2 text-sm font-semibold text-slate-700"
            >
              <input
                type="checkbox"
                class="h-4 w-4 rounded text-brand-600"
                aria-label="Pilih semua kelas"
                :checked="statusKelas === 'semua'"
                :indeterminate.prop="statusKelas === 'sebagian'"
                @change="pilihSemuaKelas"
              />
              <span>Pilih semua</span>
              <span class="ml-auto text-xs font-medium tabular-nums text-slate-500">{{ kelasDipilih.length }}/{{ kelasTahunIni.length }} dipilih</span>
            </label>
            <div class="grid max-h-48 gap-0.5 overflow-y-auto p-1.5 sm:grid-cols-2">
              <label v-for="k in kelasTahunIni" :key="k.id" class="flex cursor-pointer items-center gap-2 rounded-lg px-2 py-1.5 text-sm hover:bg-slate-50">
                <input v-model="kelasDipilih" type="checkbox" :value="k.id" class="h-4 w-4 rounded text-brand-600" />
                <span>{{ k.nama }}</span>
                <span class="ml-auto text-xs text-slate-400">{{ siswaList.filter((s) => s.kelas_id === k.id).length }} siswa</span>
              </label>
              <p v-if="kelasTahunIni.length === 0" class="p-2 text-xs italic text-slate-400">Tidak ada kelas pada tahun ajaran jadwal ini.</p>
            </div>
          </div>
        </section>

        <section aria-label="Hasil penempatan" class="space-y-2">
          <h3 class="text-xs font-bold text-slate-500">Penempatan sesuai pemetaan ruangan ({{ kandidat.length }} siswa)</h3>

          <div v-if="belumDipetakan.length > 0" class="rounded-xl border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900" role="alert">
            <p>
              <strong>{{ belumDipetakan.length }} siswa belum dipetakan ke ruang</strong>, antara lain:
              {{ belumDipetakan.slice(0, 5).map(namaSiswa).join(', ') }}{{ belumDipetakan.length > 5 ? ', ...' : '' }}.
            </p>
            <button type="button" class="mt-1 text-xs font-semibold text-brand-700 underline" @click="emit('ke-pemetaan')">Buka Pemetaan Ruangan</button>
          </div>

          <ul v-if="ringkasan.length > 0" class="flex flex-wrap gap-2" aria-label="Isi tiap ruang">
            <li
              v-for="r in ringkasan"
              :key="r.ruangId"
              class="rounded-full border px-3 py-1 text-xs font-semibold"
              :class="r.melebihi ? 'border-red-300 bg-red-50 text-red-700' : 'border-slate-200 bg-slate-50 text-slate-700'"
            >
              {{ labelRuang(ruangList.find((x) => x.id === r.ruangId) ?? r) }}: {{ r.jumlah }}/{{ r.kapasitas }}<span v-if="r.melebihi"> (melebihi!)</span>
            </li>
          </ul>
          <p v-if="kandidat.length === 0" class="rounded-xl border border-dashed border-slate-300 p-6 text-center text-sm text-slate-500">Pilih kelas peserta terlebih dahulu.</p>
        </section>
      </div>

      <div class="flex flex-col gap-2 border-t border-slate-200 p-4 sm:flex-row sm:items-center sm:justify-between">
        <p class="text-xs" :class="validasi.ok && jamValid ? 'text-emerald-700' : 'text-amber-700'" role="status">
          {{ validasi.ok ? (jamValid ? 'Penempatan siap disimpan.' : 'Perbaiki jam sesi.') : validasi.alasan }}
        </p>
        <div class="flex gap-2">
          <button class="btn-secondary" :disabled="menyimpan" @click="emit('close')">Batal</button>
          <button class="btn-primary" :disabled="!validasi.ok || !jamValid || menyimpan" @click="simpan">
            {{ menyimpan ? 'Menyimpan...' : 'Simpan Penempatan' }}
          </button>
        </div>
      </div>
    </div>
  </div>
</template>
