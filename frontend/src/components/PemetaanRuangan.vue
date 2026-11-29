<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { apiClient } from '@/api/client'
import { acakPemetaan, hitungTerisi, ringkasKelasDiRuang, ruangLain, uraiRentang, type PetaRuang } from '@/lib/pemetaanRuang'
import { statusPilihan, toggleSemua } from '@/lib/pilihSemua'

/**
 * Pemetaan tetap siswa ke ruang ujian (sekali per tahun ajaran). Tiap ruang tampil sebagai kotak;
 * klik kotak untuk memilih kelas lalu mencentang siswa, atau acak otomatis untuk banyak kelas sekaligus.
 */
interface TahunAjaran {
  id: number
  nama: string
  semester: number
  aktif: boolean
}
interface Kelas {
  id: number
  nama: string
  tahun_ajaran_id: number
}
interface Siswa {
  id: number
  nis: string
  kelas_id: number
  user?: { name: string }
  nama?: string
}
interface Ruang {
  id: number
  kode?: string | null
  nama: string
  kapasitas: number
}

const tahunList = ref<TahunAjaran[]>([])
const kelasList = ref<Kelas[]>([])
const siswaList = ref<Siswa[]>([])
const ruangList = ref<Ruang[]>([])
const peta = ref<PetaRuang>({})
const tahunId = ref<number | null>(null)

const loading = ref(true)
const menyimpan = ref(false)
const pesanError = ref('')
const pesanInfo = ref('')

const kelasTahun = computed(() => kelasList.value.filter((k) => k.tahun_ajaran_id === tahunId.value))
const kelasIdTahun = computed(() => new Set(kelasTahun.value.map((k) => k.id)))
const siswaTahun = computed(() => siswaList.value.filter((s) => kelasIdTahun.value.has(s.kelas_id)))
const namaKelas = (id: number) => kelasList.value.find((k) => k.id === id)?.nama ?? '-'
const namaSiswa = (s: Siswa) => s.nama ?? s.user?.name ?? '-'
const labelRuang = (r: Ruang) => (r.kode ? `${r.kode} · ${r.nama}` : r.nama)
const namaRuang = (id: number) => {
  const r = ruangList.value.find((x) => x.id === id)
  return r ? labelRuang(r) : `Ruang ${id}`
}

// Hanya siswa yang masih ada yang dihitung; pemetaan milik siswa yang sudah dihapus diabaikan.
const petaAktif = computed<PetaRuang>(() => {
  const hasil: PetaRuang = {}
  for (const s of siswaTahun.value) if (peta.value[s.id] !== undefined) hasil[s.id] = peta.value[s.id]
  return hasil
})
const terisi = computed(() => hitungTerisi(petaAktif.value))
const jumlahDipetakan = computed(() => Object.keys(petaAktif.value).length)
const belumDipetakan = computed(() => siswaTahun.value.length - jumlahDipetakan.value)
const totalKursi = computed(() => ruangList.value.reduce((jumlah, r) => jumlah + r.kapasitas, 0))

async function muat() {
  loading.value = true
  pesanError.value = ''
  try {
    const [ta, kelas, siswa, ruang] = await Promise.all([
      apiClient.get('/tahun-ajaran'),
      apiClient.get('/kelas'),
      apiClient.get('/siswa'),
      apiClient.get('/ruang')
    ])
    tahunList.value = ta.data.data ?? []
    kelasList.value = kelas.data.data ?? []
    siswaList.value = siswa.data.data ?? []
    ruangList.value = ruang.data.data ?? []
    tahunId.value = (tahunList.value.find((t) => t.aktif) ?? tahunList.value[0])?.id ?? null
  } catch (err) {
    pesanError.value = err instanceof Error ? err.message : 'Gagal memuat data pemetaan.'
  } finally {
    loading.value = false
  }
}

async function muatPemetaan() {
  if (tahunId.value === null) return
  try {
    const res = await apiClient.get('/pemetaan-ruang', { params: { tahun_ajaran_id: tahunId.value } })
    const baru: PetaRuang = {}
    for (const p of (res.data.data ?? []) as { siswa_id: number; ruang_id: number }[]) baru[p.siswa_id] = p.ruang_id
    peta.value = baru
  } catch (err) {
    pesanError.value = err instanceof Error ? err.message : 'Gagal memuat pemetaan.'
  }
}

watch(tahunId, () => void muatPemetaan())
onMounted(muat)

// ---------- Atur satu ruang ----------
const ruangAktif = ref<Ruang | null>(null)
const kelasModal = ref<number | ''>('')
const cari = ref('')
/** Pilihan di modal: seluruh siswa yang dicentang untuk ruang ini (lintas kelas). */
const pilih = ref<Set<number>>(new Set())
const awalDiRuang = ref<Set<number>>(new Set())

function bukaRuang(r: Ruang) {
  ruangAktif.value = r
  const awal = new Set(siswaTahun.value.filter((s) => peta.value[s.id] === r.id).map((s) => s.id))
  awalDiRuang.value = awal
  pilih.value = new Set(awal)
  kelasModal.value = kelasTahun.value[0]?.id ?? ''
  cari.value = ''
  rentangTeks.value = ''
  pesanRentang.value = ''
  pesanError.value = ''
}

/** Daftar absen kelas terpilih: urut nama, bernomor 1..n (nomor tetap walau daftar disaring pencarian). */
const daftarAbsen = computed(() =>
  siswaTahun.value
    .filter((s) => s.kelas_id === kelasModal.value)
    .sort((a, b) => namaSiswa(a).localeCompare(namaSiswa(b), 'id'))
    .map((s, i) => ({ siswa: s, nomor: i + 1 }))
)
const siswaModal = computed(() => {
  const k = cari.value.trim().toLowerCase()
  return daftarAbsen.value.filter(({ siswa: s }) => k === '' || namaSiswa(s).toLowerCase().includes(k) || s.nis.includes(k))
})

const rentangTeks = ref('')
const pesanRentang = ref('')
const rentangGalat = ref(false)
function terapkanRentang(centang: boolean) {
  pesanRentang.value = ''
  const hasil = uraiRentang(rentangTeks.value, daftarAbsen.value.length)
  rentangGalat.value = hasil.error !== undefined
  if (hasil.error) {
    pesanRentang.value = hasil.error
    return
  }
  const sasaran = daftarAbsen.value.filter((d) => hasil.nomor.includes(d.nomor))
  const dilewati = sasaran.filter((d) => ruangLain(peta.value, d.siswa.id, ruangAktif.value!.id) !== null)
  const baru = new Set(pilih.value)
  for (const d of sasaran) {
    if (ruangLain(peta.value, d.siswa.id, ruangAktif.value!.id) !== null) continue
    if (centang) baru.add(d.siswa.id)
    else baru.delete(d.siswa.id)
  }
  pilih.value = baru
  const diubah = sasaran.length - dilewati.length
  pesanRentang.value = `${diubah} siswa ${centang ? 'dicentang' : 'dilepas'}${dilewati.length > 0 ? `; ${dilewati.length} dilewati karena sudah di ruang lain` : ''}.`
}
const bisaDipilih = computed(() => (ruangAktif.value ? siswaModal.value.map((d) => d.siswa).filter((s) => ruangLain(peta.value, s.id, ruangAktif.value!.id) === null) : []))
const statusSemua = computed(() =>
  statusPilihan(
    bisaDipilih.value.map((s) => s.id),
    [...pilih.value]
  )
)
const melebihi = computed(() => (ruangAktif.value ? pilih.value.size > ruangAktif.value.kapasitas : false))

function ubahPilihan(id: number, nilai: boolean) {
  const baru = new Set(pilih.value)
  if (nilai) baru.add(id)
  else baru.delete(id)
  pilih.value = baru
}
function pilihSemuaKelas() {
  const idKelas = bisaDipilih.value.map((s) => s.id)
  const dipilih = toggleSemua(idKelas, [...pilih.value].filter((id) => idKelas.includes(id)))
  const baru = new Set([...pilih.value].filter((id) => !idKelas.includes(id)))
  for (const id of dipilih) baru.add(id)
  pilih.value = baru
}

async function simpanRuang() {
  const r = ruangAktif.value
  if (!r || tahunId.value === null || melebihi.value || menyimpan.value) return
  menyimpan.value = true
  pesanError.value = ''
  try {
    await apiClient.post('/pemetaan-ruang', {
      tahun_ajaran_id: tahunId.value,
      pemetaan: [{ ruang_id: r.id, siswa_ids: [...pilih.value] }],
      lepas_siswa_ids: [...awalDiRuang.value].filter((id) => !pilih.value.has(id))
    })
    await muatPemetaan()
    pesanInfo.value = `Pemetaan ${labelRuang(r)} disimpan (${pilih.value.size} siswa).`
    ruangAktif.value = null
  } catch (err) {
    pesanError.value = err instanceof Error ? err.message : 'Gagal menyimpan pemetaan.'
  } finally {
    menyimpan.value = false
  }
}

// ---------- Acak otomatis ----------
const tampilAcak = ref(false)
const kelasAcak = ref<number[]>([])
const ruangAcak = ref<number[]>([])
const timpa = ref(false)

function bukaAcak() {
  kelasAcak.value = kelasTahun.value.map((k) => k.id)
  ruangAcak.value = ruangList.value.map((r) => r.id)
  timpa.value = false
  pesanError.value = ''
  tampilAcak.value = true
}
const statusKelasAcak = computed(() =>
  statusPilihan(
    kelasTahun.value.map((k) => k.id),
    kelasAcak.value
  )
)
const statusRuangAcak = computed(() =>
  statusPilihan(
    ruangList.value.map((r) => r.id),
    ruangAcak.value
  )
)
const ruangAcakTerpilih = computed(() => ruangList.value.filter((r) => ruangAcak.value.includes(r.id)))

async function jalankanAcak() {
  if (tahunId.value === null || menyimpan.value) return
  pesanError.value = ''
  const hasil = acakPemetaan(siswaTahun.value, kelasAcak.value, ruangAcakTerpilih.value, peta.value, timpa.value)
  if (hasil.error) {
    pesanError.value = hasil.error
    return
  }
  const perRuang = new Map<number, number[]>()
  for (const [siswaId, ruangId] of Object.entries(hasil.peta)) {
    perRuang.set(ruangId, [...(perRuang.get(ruangId) ?? []), Number(siswaId)])
  }
  menyimpan.value = true
  try {
    await apiClient.post('/pemetaan-ruang', {
      tahun_ajaran_id: tahunId.value,
      pemetaan: [...perRuang.entries()].map(([ruang_id, siswa_ids]) => ({ ruang_id, siswa_ids }))
    })
    await muatPemetaan()
    pesanInfo.value = `${Object.keys(hasil.peta).length} siswa dipetakan secara acak.`
    tampilAcak.value = false
  } catch (err) {
    pesanError.value = err instanceof Error ? err.message : 'Gagal menyimpan hasil acak.'
  } finally {
    menyimpan.value = false
  }
}

// ---------- Reset ----------
const konfirmasiReset = ref(false)
async function resetPemetaan() {
  if (tahunId.value === null) return
  menyimpan.value = true
  try {
    await apiClient.delete('/pemetaan-ruang', { data: { tahun_ajaran_id: tahunId.value } })
    await muatPemetaan()
    pesanInfo.value = 'Seluruh pemetaan tahun ajaran ini direset.'
    konfirmasiReset.value = false
  } catch (err) {
    pesanError.value = err instanceof Error ? err.message : 'Gagal mereset pemetaan.'
  } finally {
    menyimpan.value = false
  }
}

function persen(r: Ruang): number {
  return Math.min(100, Math.round(((terisi.value[r.id] ?? 0) / Math.max(1, r.kapasitas)) * 100))
}
</script>

<template>
  <div class="space-y-4">
    <div class="flex flex-col justify-between gap-3 sm:flex-row sm:items-center">
      <div>
        <h1 class="text-2xl font-bold tracking-tight text-slate-900">Pemetaan Ruangan</h1>
        <p class="text-sm text-slate-500">
          Tentukan sekali di ruang mana setiap siswa ujian. Penempatan pada jadwal ujian akan mengikuti pemetaan ini.
        </p>
      </div>
      <div class="flex flex-wrap items-center gap-2">
        <button class="btn-primary !min-h-0 !py-2 text-xs" :disabled="loading || ruangList.length === 0" @click="bukaAcak">Acak Otomatis</button>
        <template v-if="!konfirmasiReset">
          <button class="btn-secondary !min-h-0 !py-2 text-xs" :disabled="jumlahDipetakan === 0" @click="konfirmasiReset = true">Reset Pemetaan</button>
        </template>
        <span v-else class="flex items-center gap-2 text-xs">
          <span class="font-semibold">Hapus semua pemetaan?</span>
          <button class="btn-primary !min-h-0 !bg-red-600 !py-1.5 text-xs" :disabled="menyimpan" @click="resetPemetaan">Ya, reset</button>
          <button class="btn-secondary !min-h-0 !py-1.5 text-xs" @click="konfirmasiReset = false">Batal</button>
        </span>
      </div>
    </div>

    <div v-if="pesanError && !ruangAktif && !tampilAcak" class="rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-700" role="alert">{{ pesanError }}</div>
    <div v-if="pesanInfo" class="rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-800" role="status">{{ pesanInfo }}</div>

    <div class="card flex flex-wrap items-end gap-4 bg-white p-4">
      <label class="text-xs font-semibold text-slate-600">
        Tahun ajaran
        <select v-model="tahunId" class="input mt-1 !min-h-0 !py-2 text-sm">
          <option v-for="t in tahunList" :key="t.id" :value="t.id">{{ t.nama }} (Semester {{ t.semester }}){{ t.aktif ? ' - aktif' : '' }}</option>
        </select>
      </label>
      <p class="text-sm text-slate-600" role="status">
        <strong class="tabular-nums">{{ jumlahDipetakan }}</strong> dari <strong class="tabular-nums">{{ siswaTahun.length }}</strong> siswa sudah dipetakan
        <span v-if="belumDipetakan > 0" class="ml-1 rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-800">{{ belumDipetakan }} belum</span>
        <span class="ml-2 text-xs text-slate-400">Total kursi {{ totalKursi }}</span>
      </p>
    </div>

    <p v-if="loading" class="p-8 text-center text-sm text-slate-500">Memuat data...</p>
    <p v-else-if="ruangList.length === 0" class="rounded-xl border border-dashed border-slate-300 p-8 text-center text-sm text-slate-500">
      Belum ada ruang ujian. Tambahkan dulu di Master Data &rarr; Ruang Ujian.
    </p>

    <div v-else class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
      <button
        v-for="r in ruangList"
        :key="r.id"
        type="button"
        class="card flex flex-col gap-2 bg-white p-4 text-left transition-colors hover:border-brand-500 focus-visible:outline-2 focus-visible:outline-brand-600"
        @click="bukaRuang(r)"
      >
        <div class="flex items-start justify-between gap-2">
          <div class="min-w-0">
            <p class="truncate text-base font-bold text-slate-900">{{ r.nama }}</p>
            <p v-if="r.kode" class="font-mono text-xs text-slate-500">{{ r.kode }}</p>
          </div>
          <span class="shrink-0 rounded-full px-2 py-0.5 text-xs font-bold tabular-nums" :class="(terisi[r.id] ?? 0) >= r.kapasitas ? 'bg-amber-100 text-amber-800' : 'bg-slate-100 text-slate-700'">
            {{ terisi[r.id] ?? 0 }}/{{ r.kapasitas }}
          </span>
        </div>
        <div class="h-2 overflow-hidden rounded-full bg-slate-200" role="img" :aria-label="`Terisi ${persen(r)} persen`">
          <div class="h-full bg-brand-600" :style="{ width: persen(r) + '%' }"></div>
        </div>
        <ul class="flex min-h-6 flex-wrap gap-1.5">
          <li
            v-for="(jumlah, kelasId) in ringkasKelasDiRuang(petaAktif, siswaTahun, r.id)"
            :key="kelasId"
            class="rounded-md bg-brand-50 px-2 py-0.5 text-[11px] font-semibold text-brand-700"
          >
            {{ namaKelas(Number(kelasId)) }} · {{ jumlah }}
          </li>
          <li v-if="(terisi[r.id] ?? 0) === 0" class="text-xs italic text-slate-400">Belum ada siswa</li>
        </ul>
        <span class="text-xs font-semibold text-brand-600">Atur isi ruang &rarr;</span>
      </button>
    </div>

    <!-- Modal: atur isi satu ruang -->
    <div v-if="ruangAktif" class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-3" role="dialog" aria-modal="true" aria-labelledby="judul-atur-ruang">
      <div class="card flex max-h-[92vh] w-full max-w-2xl flex-col bg-white">
        <div class="flex items-start justify-between border-b border-slate-200 p-4">
          <div>
            <h2 id="judul-atur-ruang" class="text-lg font-bold text-slate-900">Atur isi {{ labelRuang(ruangAktif) }}</h2>
            <p class="text-xs text-slate-500">Pilih kelas, lalu centang siswa yang ditempatkan di ruang ini. Siswa yang sudah di ruang lain tidak bisa dipilih.</p>
          </div>
          <button class="rounded-lg p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-600" aria-label="Tutup" @click="ruangAktif = null">✕</button>
        </div>

        <div class="flex-1 space-y-3 overflow-y-auto p-4">
          <div v-if="pesanError" class="rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-700" role="alert">{{ pesanError }}</div>

          <div class="grid gap-2 sm:grid-cols-2">
            <label class="text-xs font-semibold text-slate-600">
              Kelas
              <select v-model="kelasModal" class="input mt-1 !min-h-0 !py-2 text-sm">
                <option v-for="k in kelasTahun" :key="k.id" :value="k.id">{{ k.nama }}</option>
              </select>
            </label>
            <label class="text-xs font-semibold text-slate-600">
              Cari siswa
              <input v-model="cari" class="input mt-1 !min-h-0 !py-2 text-sm" placeholder="Nama / NIS..." />
            </label>
          </div>

          <div class="rounded-xl border border-slate-200 bg-slate-50 p-3">
            <label class="block text-xs font-semibold text-slate-600" for="rentang-absen">Centang sekaligus berdasarkan nomor absen</label>
            <div class="mt-1 flex flex-wrap items-center gap-2">
              <input
                id="rentang-absen"
                v-model="rentangTeks"
                class="input !min-h-0 min-w-0 flex-1 !py-2 text-sm"
                placeholder="Contoh: 1-12 atau 1-10, 15, 20-25"
                inputmode="numeric"
                @keydown.enter.prevent="terapkanRentang(true)"
              />
              <button type="button" class="btn-primary !min-h-0 !py-2 text-xs" @click="terapkanRentang(true)">Centang</button>
              <button type="button" class="btn-secondary !min-h-0 !py-2 text-xs" @click="terapkanRentang(false)">Lepas centang</button>
            </div>
            <p v-if="pesanRentang" class="mt-1 text-xs" :class="rentangGalat ? 'text-red-700' : 'text-emerald-700'" role="status">{{ pesanRentang }}</p>
            <p v-else class="mt-1 text-xs text-slate-500">Nomor absen mengikuti urutan nama pada daftar di bawah. Siswa yang sudah di ruang lain otomatis dilewati.</p>
          </div>

          <div class="overflow-hidden rounded-xl border border-slate-200">
            <label v-if="bisaDipilih.length > 0" class="flex cursor-pointer items-center gap-2 border-b border-slate-200 bg-slate-50 px-3 py-2 text-sm font-semibold text-slate-700">
              <input
                type="checkbox"
                class="h-4 w-4 rounded text-brand-600"
                aria-label="Pilih semua siswa yang tersedia"
                :checked="statusSemua === 'semua'"
                :indeterminate.prop="statusSemua === 'sebagian'"
                @change="pilihSemuaKelas"
              />
              <span>Pilih semua yang tersedia</span>
            </label>
            <ul class="max-h-72 divide-y divide-slate-100 overflow-y-auto">
              <li v-for="d in siswaModal" :key="d.siswa.id">
                <label
                  class="flex items-center gap-2 px-3 py-2 text-sm"
                  :class="ruangLain(peta, d.siswa.id, ruangAktif.id) !== null ? 'cursor-not-allowed bg-slate-50 text-slate-400' : 'cursor-pointer hover:bg-slate-50'"
                >
                  <input
                    type="checkbox"
                    class="h-4 w-4 rounded text-brand-600"
                    :checked="pilih.has(d.siswa.id)"
                    :disabled="ruangLain(peta, d.siswa.id, ruangAktif.id) !== null"
                    @change="ubahPilihan(d.siswa.id, ($event.target as HTMLInputElement).checked)"
                  />
                  <span class="w-7 shrink-0 text-right font-mono text-xs tabular-nums text-slate-500">{{ d.nomor }}</span>
                  <span class="min-w-0 flex-1 truncate">{{ namaSiswa(d.siswa) }}</span>
                  <span class="font-mono text-xs">{{ d.siswa.nis }}</span>
                  <span v-if="ruangLain(peta, d.siswa.id, ruangAktif.id) !== null" class="shrink-0 rounded bg-slate-200 px-1.5 py-0.5 text-[11px] font-semibold text-slate-600">
                    {{ namaRuang(ruangLain(peta, d.siswa.id, ruangAktif.id)!) }}
                  </span>
                </label>
              </li>
              <li v-if="siswaModal.length === 0" class="p-4 text-center text-xs italic text-slate-400">Tidak ada siswa.</li>
            </ul>
          </div>
        </div>

        <div class="flex flex-col gap-2 border-t border-slate-200 p-4 sm:flex-row sm:items-center sm:justify-between">
          <p class="text-xs font-semibold tabular-nums" :class="melebihi ? 'text-red-700' : 'text-slate-600'" role="status">
            Terpilih {{ pilih.size }} / {{ ruangAktif.kapasitas }} kursi<span v-if="melebihi"> - melebihi kapasitas!</span>
          </p>
          <div class="flex gap-2">
            <button class="btn-secondary" :disabled="menyimpan" @click="ruangAktif = null">Batal</button>
            <button class="btn-primary" :disabled="melebihi || menyimpan" @click="simpanRuang">{{ menyimpan ? 'Menyimpan...' : 'Simpan' }}</button>
          </div>
        </div>
      </div>
    </div>

    <!-- Modal: acak otomatis -->
    <div v-if="tampilAcak" class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-3" role="dialog" aria-modal="true" aria-labelledby="judul-acak">
      <div class="card flex max-h-[92vh] w-full max-w-2xl flex-col bg-white">
        <div class="flex items-start justify-between border-b border-slate-200 p-4">
          <div>
            <h2 id="judul-acak" class="text-lg font-bold text-slate-900">Acak Otomatis</h2>
            <p class="text-xs text-slate-500">Siswa dari kelas terpilih dibagi merata dan acak ke ruang terpilih, sebatas kursi yang masih kosong.</p>
          </div>
          <button class="rounded-lg p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-600" aria-label="Tutup" @click="tampilAcak = false">✕</button>
        </div>
        <div class="flex-1 space-y-3 overflow-y-auto p-4">
          <div v-if="pesanError" class="rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-700" role="alert">{{ pesanError }}</div>
          <div class="grid gap-4 md:grid-cols-2">
            <section aria-label="Kelas yang diacak">
              <h3 class="mb-1 text-xs font-bold text-slate-500">Kelas</h3>
              <div class="rounded-xl border border-slate-200 p-1.5">
                <label class="flex cursor-pointer items-center gap-2 rounded-lg bg-slate-50 px-2 py-1.5 text-sm font-semibold">
                  <input type="checkbox" class="h-4 w-4 rounded text-brand-600" :checked="statusKelasAcak === 'semua'" :indeterminate.prop="statusKelasAcak === 'sebagian'" @change="kelasAcak = toggleSemua(kelasTahun.map((k) => k.id), kelasAcak)" />
                  Pilih semua
                </label>
                <div class="max-h-44 overflow-y-auto">
                  <label v-for="k in kelasTahun" :key="k.id" class="flex cursor-pointer items-center gap-2 rounded-lg px-2 py-1.5 text-sm hover:bg-slate-50">
                    <input v-model="kelasAcak" type="checkbox" :value="k.id" class="h-4 w-4 rounded text-brand-600" />
                    <span>{{ k.nama }}</span>
                    <span class="ml-auto text-xs text-slate-400">{{ siswaTahun.filter((s) => s.kelas_id === k.id).length }} siswa</span>
                  </label>
                </div>
              </div>
            </section>
            <section aria-label="Ruang yang dipakai">
              <h3 class="mb-1 text-xs font-bold text-slate-500">Ruang</h3>
              <div class="rounded-xl border border-slate-200 p-1.5">
                <label class="flex cursor-pointer items-center gap-2 rounded-lg bg-slate-50 px-2 py-1.5 text-sm font-semibold">
                  <input type="checkbox" class="h-4 w-4 rounded text-brand-600" :checked="statusRuangAcak === 'semua'" :indeterminate.prop="statusRuangAcak === 'sebagian'" @change="ruangAcak = toggleSemua(ruangList.map((r) => r.id), ruangAcak)" />
                  Pilih semua
                </label>
                <div class="max-h-44 overflow-y-auto">
                  <label v-for="r in ruangList" :key="r.id" class="flex cursor-pointer items-center gap-2 rounded-lg px-2 py-1.5 text-sm hover:bg-slate-50">
                    <input v-model="ruangAcak" type="checkbox" :value="r.id" class="h-4 w-4 rounded text-brand-600" />
                    <span class="truncate">{{ labelRuang(r) }}</span>
                    <span class="ml-auto shrink-0 text-xs text-slate-400">{{ terisi[r.id] ?? 0 }}/{{ r.kapasitas }}</span>
                  </label>
                </div>
              </div>
            </section>
          </div>
          <label class="flex cursor-pointer items-start gap-2 rounded-xl border border-slate-200 bg-slate-50 p-3 text-sm">
            <input v-model="timpa" type="checkbox" class="mt-0.5 h-4 w-4 rounded text-brand-600" />
            <span>
              <strong>Acak ulang kelas terpilih</strong>
              <span class="block text-xs text-slate-500">Tanpa dicentang, hanya siswa yang belum punya ruang yang diacak; pemetaan yang sudah ada tidak diubah.</span>
            </span>
          </label>
        </div>
        <div class="flex justify-end gap-2 border-t border-slate-200 p-4">
          <button class="btn-secondary" :disabled="menyimpan" @click="tampilAcak = false">Batal</button>
          <button class="btn-primary" :disabled="menyimpan || kelasAcak.length === 0 || ruangAcak.length === 0" @click="jalankanAcak">{{ menyimpan ? 'Menyimpan...' : 'Acak & Simpan' }}</button>
        </div>
      </div>
    </div>
  </div>
</template>
