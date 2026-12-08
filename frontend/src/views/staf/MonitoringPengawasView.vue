<script setup lang="ts">
import { tanggalPendek } from '@/lib/waktu'
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import StafLayout from '@/components/StafLayout.vue'
import { apiClient } from '@/api/client'
import { getEcho } from '@/lib/echo'
import { useAuthStore } from '@/stores/auth'
import { useMonitoringStore } from '@/stores/monitoring'
import {
  ALASAN_CEPAT,
  LABEL_STATUS,
  alasanValid,
  petakanPeserta,
  ringkasanStatus,
  type PesertaMentah,
  type PesertaMonitoring
} from '@/lib/monitoringLogic'
import type { PesertaStatus } from '@/stores/ujian'

interface SesiOpsi {
  id: number
  ruang: string
  /** Kunci kelompok serumpun dari server (tanggal + jam sama); semua ruang dan mapel pada jam itu satu pilihan. */
  kelompok: string
  tanggal: string | null
  sesiKe: number
  jadwalNama: string[]
  mapelNama: string[]
  ditugaskan: boolean
}
interface OpsiSesi {
  nilai: string
  label: string
}
interface PesanPeserta {
  user_id: number | null
  ruang?: string | null
  sesi_ke?: number | null
  mapel?: string | null
}

const auth = useAuthStore()
const store = useMonitoringStore()

const sesiOpsi = ref<SesiOpsi[]>([])
const sesiId = ref<number | null>(null)
/** `ruang`: satu ruang (realtime). `jadwal`: semua ruang pada satu jadwal (diperbarui berkala), untuk saling membantu antar pengawas. */
const cakupan = ref<'ruang' | 'jadwal'>('ruang')
/** Pilihan "Sesi" = kunci kelompok serumpun (satu pilihan untuk semua mapel dan ruang pada jam yang sama). */
const pilihSesi = ref('')
const filterKelas = ref('')
const filterRuang = ref('')
const filterTerbuka = ref(false)
const ruangPeserta = ref<Record<number, string>>({})
const sesiKePeserta = ref<Record<number, number | null>>({})
const mapelPeserta = ref<Record<number, string>>({})
/** Sesi serumpun (ruang dan jam sama, beda mapel) yang dipantau bersama pada cakupan satu ruang. */
const sesiIdsRuang = ref<number[]>([])
const banyakMapel = computed(() => new Set(Object.values(mapelPeserta.value).filter(Boolean)).size > 1)
const infoSesi = ref<{ jadwal: string; mapel: string; ruang: string } | null>(null)
const userIdPeserta = ref<Record<number, number | null>>({})
const ambang = ref<number | null>(null)
const errorMessage = ref('')
const feedback = ref('')
const loading = ref(false)
const suaraAktif = ref(false)
const filterStatus = ref<PesertaStatus | 'semua'>('semua')

// Modal buka kunci (FR-FE-92)
const target = ref<PesertaMonitoring | null>(null)
const alasan = ref('')
const aksiLoading = ref(false)

const ringkasan = computed(() => ringkasanStatus(store.peserta))
const tampil = computed(() =>
  store.peserta.filter(
    (p) =>
      (filterStatus.value === 'semua' || p.status === filterStatus.value) &&
      (!filterKelas.value || p.kelas === filterKelas.value) &&
      (!filterRuang.value || ruangPeserta.value[p.id] === filterRuang.value)
  )
)
/** Ringkas daftar nama: semua bila pendek, selain itu "N mapel". */
function ringkasNama(daftar: string[], satuan: string): string {
  const gabung = daftar.join(', ')
  return daftar.length > 3 || gabung.length > 60 ? `${daftar.length} ${satuan}` : gabung
}

/** Satu pilihan per kelompok serumpun (tanggal dan jam sama), apa pun mapel dan ruangnya. */
const opsiSesi = computed(() => {
  const peta = new Map<string, OpsiSesi & { ditugaskan: boolean; sesiKe: number; tanggal: string | null; jadwalNama: string[]; mapelNama: string[] }>()
  for (const s of sesiOpsi.value) {
    const ada = peta.get(s.kelompok)
    if (ada) {
      ada.ditugaskan ||= s.ditugaskan
      continue
    }
    peta.set(s.kelompok, { nilai: s.kelompok, label: '', ditugaskan: s.ditugaskan, sesiKe: s.sesiKe, tanggal: s.tanggal, jadwalNama: s.jadwalNama, mapelNama: s.mapelNama })
  }
  return [...peta.values()].map((g) => {
    const nama = g.jadwalNama.length <= 1 ? (g.jadwalNama[0] ?? '') : g.jadwalNama.length === 2 ? g.jadwalNama.join(' + ') : `${g.jadwalNama.length} jadwal`
    const mapel = g.mapelNama.length > 1 ? ` (${g.mapelNama.length} mapel)` : g.mapelNama.length === 1 ? ` - ${g.mapelNama[0]}` : ''
    return {
      nilai: g.nilai,
      label: `${tanggalPendek(g.tanggal)} ${nama} - Sesi ${g.sesiKe}${mapel}${g.ditugaskan ? ' - tugas Anda' : ''}`.replace(/\s+/g, ' ').trim()
    }
  })
})
/** Ruang pada kelompok terpilih, tanpa duplikat (ruang yang dipakai beberapa mapel muncul sekali). */
const ruangSesiOpsi = computed(() => {
  const dilihat = new Set<string>()
  return sesiOpsi.value.filter((s) => {
    if (s.kelompok !== pilihSesi.value || dilihat.has(s.ruang)) return false
    dilihat.add(s.ruang)
    return true
  })
})
/** Sesi acuan kelompok terpilih untuk pantauan semua ruang. */
const sesiAcuan = computed(() => sesiOpsi.value.find((s) => s.kelompok === pilihSesi.value) ?? null)
const kelompokTerpilih = computed(() => sesiAcuan.value)
/** Judul halaman: mapel pada kelompok terpilih (diringkas bila panjang) dan ruangnya. */
const judulSesi = computed(() => {
  const mapel = kelompokTerpilih.value?.mapelNama ?? []
  const nama = mapel.length > 1 ? ringkasNama(mapel, 'mapel') : (infoSesi.value?.mapel ?? mapel[0] ?? '')
  return infoSesi.value ? `${nama} - ${infoSesi.value.ruang}` : ''
})
const jumlahFilterAktif = computed(
  () => (cakupan.value === 'jadwal' ? 1 : 0) + (filterRuang.value ? 1 : 0) + (filterKelas.value ? 1 : 0) + (filterStatus.value !== 'semua' ? 1 : 0)
)
const kelasOpsi = computed(() => [...new Set(store.peserta.map((p) => p.kelas).filter((k): k is string => !!k))].sort())
const ruangOpsi = computed(() => [...new Set(Object.values(ruangPeserta.value).filter(Boolean))].sort())
const dapatAturAmbang = computed(() => auth.role === 'operator' || auth.role === 'superadmin')

async function muatDaftarSesi() {
  try {
    // Server hanya mengembalikan sesi yang boleh diawasi (guru: sesi yang ditugaskan).
    const res = await apiClient.get('/pengawasan/sesi')
    const opsi: SesiOpsi[] = (res.data.data ?? []).map(
      (s: {
        id: number
        jadwal_id: number
        jadwal: string
        mapel: string
        ruang: string
        tanggal: string | null
        sesi_ke: number
        ditugaskan?: boolean
        kelompok?: string
        kelompok_jadwal?: string[]
        kelompok_mapel?: string[]
      }) => ({
        id: s.id,
        // Server mengelompokkan sesi serumpun; tanpa kunci kelompok, jadwal dan nomor sesi dipakai sebagai kunci.
        kelompok: s.kelompok ?? `${s.jadwal_id}:${s.sesi_ke}`,
        tanggal: s.tanggal,
        sesiKe: s.sesi_ke,
        ruang: s.ruang ?? 'Ruang',
        ditugaskan: !!s.ditugaskan,
        jadwalNama: s.kelompok_jadwal ?? (s.jadwal ? [s.jadwal] : []),
        mapelNama: s.kelompok_mapel ?? (s.mapel ? [s.mapel] : [])
      })
    )
    sesiOpsi.value = opsi
    if (!sesiId.value && opsi.length > 0) {
      sesiId.value = opsi[0].id
      pilihSesi.value = opsi[0].kelompok
    }
  } catch (err) {
    errorMessage.value = err instanceof Error ? err.message : 'Gagal memuat daftar sesi.'
  }
}

async function muatAmbang() {
  if (!dapatAturAmbang.value) return
  try {
    const res = await apiClient.get('/lock-threshold')
    ambang.value = res.data.data?.ambang_kunci ?? null
  } catch {
    ambang.value = null
  }
}

async function muatMonitoring(tampilkanLoading = true) {
  const semuaRuang = cakupan.value === 'jadwal'
  const idAcuan = semuaRuang ? sesiAcuan.value?.id : sesiId.value
  if (!idAcuan) return
  if (tampilkanLoading) loading.value = true
  try {
    const res = await apiClient.get(semuaRuang ? `/pengawasan/sesi/${idAcuan}/monitoring-kelompok` : `/sesi-ruang/${idAcuan}/monitoring`)
    const data = res.data.data
    infoSesi.value = semuaRuang ? { jadwal: data.jadwal?.nama ?? '', mapel: data.jadwal?.mapel ?? '', ruang: 'Semua ruang' } : data.sesi
    const mentah: (PesertaMentah & PesanPeserta)[] = data.peserta ?? []
    userIdPeserta.value = Object.fromEntries(mentah.map((p) => [p.id, p.user_id]))
    ruangPeserta.value = Object.fromEntries(mentah.map((p) => [p.id, p.ruang ?? '']))
    sesiKePeserta.value = Object.fromEntries(mentah.map((p) => [p.id, p.sesi_ke ?? null]))
    mapelPeserta.value = Object.fromEntries(mentah.map((p) => [p.id, p.mapel ?? '']))
    if (!semuaRuang) sesiIdsRuang.value = (data.sesi?.sesi_ids as number[] | undefined) ?? []
    store.setPeserta(petakanPeserta(mentah, ambang.value))
    errorMessage.value = ''
  } catch (err) {
    errorMessage.value = err instanceof Error ? err.message : 'Gagal memuat data monitoring.'
  } finally {
    loading.value = false
  }
}

// ---------- Alert audio (FR-FE-91) ----------
let audioCtx: AudioContext | null = null
function bunyiAlert() {
  if (!suaraAktif.value) return
  try {
    audioCtx ??= new AudioContext()
    const osc = audioCtx.createOscillator()
    const gain = audioCtx.createGain()
    osc.frequency.value = 880
    gain.gain.value = 0.15
    osc.connect(gain)
    gain.connect(audioCtx.destination)
    osc.start()
    osc.stop(audioCtx.currentTime + 0.35)
  } catch {
    /* audio tidak tersedia; alert visual tetap tampil */
  }
}

function aktifkanSuara() {
  suaraAktif.value = !suaraAktif.value
  if (suaraAktif.value) bunyiAlert()
}

// ---------- Realtime + fallback polling (FR-FE-95) ----------
let channelNames: string[] = []
let pollTimer: ReturnType<typeof setInterval> | null = null
let detik = 0

function tangani(hasilAlert: boolean) {
  if (hasilAlert) bunyiAlert()
}

function berhenti() {
  for (const nama of channelNames) {
    try {
      getEcho().leave(nama)
    } catch {
      /* ignore */
    }
  }
  channelNames = []
}

function berlangganan(id: number) {
  berhenti()
  store.setKoneksi('menyambung')
  try {
    const echo = getEcho()
    const ids = sesiIdsRuang.value.length > 0 ? sesiIdsRuang.value : [id]
    for (const sid of ids) {
      const nama = `sesi.${sid}`
      channelNames.push(nama)
      pasangChannel(echo.private(nama))
    }

    const pusher = (echo.connector as unknown as { pusher?: { connection: { bind: (n: string, cb: (s: { current: string }) => void) => void } } }).pusher
    pusher?.connection.bind('state_change', (s) => {
      if (s.current === 'connecting') store.setKoneksi('menyambung')
      else if (s.current !== 'connected') store.setKoneksi('terputus')
    })
  } catch {
    store.setKoneksi('terputus')
  }
}

// eslint-disable-next-line @typescript-eslint/no-explicit-any
function pasangChannel(channel: any) {
  try {
    channel
      .listen('.PesertaStatusChanged', (e: { peserta_id: number; status: PesertaStatus }) =>
        tangani(store.terapkan({ jenis: 'status', pesertaId: e.peserta_id, status: e.status }))
      )
      .listen('.PesertaLocked', (e: { peserta_id: number; jumlah_kunci: number }) =>
        tangani(store.terapkan({ jenis: 'kunci', pesertaId: e.peserta_id, jumlahKunci: e.jumlah_kunci }))
      )
      .listen('.PesertaUnlocked', (e: { peserta_id: number }) =>
        tangani(store.terapkan({ jenis: 'status', pesertaId: e.peserta_id, status: 'mengerjakan' }))
      )
      .listen('.PesertaSubmitted', (e: { peserta_id: number }) =>
        tangani(store.terapkan({ jenis: 'status', pesertaId: e.peserta_id, status: 'selesai' }))
      )
      .listen('.PesertaProgress', (e: { peserta_id: number; terjawab: number; sisa_detik: number; nilai_sementara?: string | null }) =>
        tangani(store.terapkan({
          jenis: 'progress',
          pesertaId: e.peserta_id,
          terjawab: e.terjawab,
          sisaDetik: e.sisa_detik,
          nilaiSementara: e.nilai_sementara
        }))
      )
      .listen('.LockThresholdReached', (e: { peserta_id: number; jumlah_kunci: number }) =>
        tangani(store.terapkan({ jenis: 'ambang', pesertaId: e.peserta_id, jumlahKunci: e.jumlah_kunci }))
      )

    // "Realtime" hanya bila LANGGANAN channel berhasil (koneksi WebSocket saja belum cukup:
    // otorisasi channel bisa ditolak sementara socket tetap tersambung).
    channel.subscribed(() => {
      store.setKoneksi('terhubung')
      void muatMonitoring(false)
    })
    channel.error(() => store.setKoneksi('terputus'))
  } catch {
    store.setKoneksi('terputus')
  }
}

// ---------- Aksi ----------
function formatNilaiSementara(nilai: string | null): string {
  if (nilai === null || nilai === '') return '-'
  const num = Number(nilai)
  if (Number.isNaN(num)) return nilai
  return Number.isInteger(num) ? String(num) : num.toFixed(2).replace(/0+$/, '').replace(/\.$/, '')
}

function mintaBukaKunci(p: PesertaMonitoring) {
  target.value = p
  alasan.value = ''
}

async function bukaKunci() {
  if (!target.value || !alasanValid(alasan.value)) return
  aksiLoading.value = true
  try {
    await apiClient.post(`/peserta/${target.value.id}/unlock`, { alasan: alasan.value.trim() })
    store.terapkan({ jenis: 'status', pesertaId: target.value.id, status: 'mengerjakan' })
    feedback.value = `Kunci ${target.value.nama} dibuka.`
    target.value = null
  } catch (err) {
    errorMessage.value = err instanceof Error ? err.message : 'Gagal membuka kunci.'
  } finally {
    aksiLoading.value = false
  }
}

const targetReset = ref<PesertaMonitoring | null>(null)
async function resetLogin() {
  const p = targetReset.value
  if (!p) return
  const userId = userIdPeserta.value[p.id]
  if (!userId) {
    errorMessage.value = 'Akun siswa tidak ditemukan.'
    return
  }
  aksiLoading.value = true
  try {
    await apiClient.post(`/auth/reset-login/${userId}`)
    feedback.value = `Login ${p.nama} direset. Siswa dapat masuk kembali dari perangkat lain.`
    targetReset.value = null
    await muatMonitoring(false)
  } catch (err) {
    errorMessage.value = err instanceof Error ? err.message : 'Gagal mereset login.'
  } finally {
    aksiLoading.value = false
  }
}

function formatSisa(detik: number): string {
  const dua = (n: number) => String(n).padStart(2, '0')
  return `${dua(Math.floor(detik / 3600))}:${dua(Math.floor((detik % 3600) / 60))}:${dua(detik % 60)}`
}

const WARNA: Record<PesertaStatus, string> = {
  belum_login: 'bg-slate-100 text-slate-600',
  menunggu: 'bg-sky-100 text-sky-800',
  mengerjakan: 'bg-emerald-100 text-emerald-800',
  terkunci: 'bg-red-100 text-red-800',
  selesai: 'bg-slate-200 text-slate-700'
}

watch(sesiId, async (id) => {
  if (!id || cakupan.value !== 'ruang') return
  filterRuang.value = ''
  await muatMonitoring()
  berlangganan(id)
})

// Ganti sesi: ruang yang tidak ada pada sesi baru diganti ke ruang pertamanya.
watch(pilihSesi, () => {
  filterRuang.value = ''
  if (cakupan.value !== 'ruang') return
  // Ruang yang tidak ada pada kelompok baru diganti ke ruang pertamanya.
  const ruangSekarang = sesiOpsi.value.find((s) => s.id === sesiId.value)?.ruang
  const cocok = ruangSesiOpsi.value.find((s) => s.ruang === ruangSekarang)
  if (!cocok) sesiId.value = ruangSesiOpsi.value[0]?.id ?? null
  else if (cocok.id !== sesiId.value) sesiId.value = cocok.id
})

watch(cakupan, async () => {
  filterKelas.value = ''
  filterRuang.value = ''
  if (cakupan.value === 'jadwal') {
    berhenti()
    store.setKoneksi('terputus')
    await muatMonitoring()
  } else if (sesiId.value) {
    await muatMonitoring()
    berlangganan(sesiId.value)
  }
})

// Pantauan semua ruang mengikuti kelompok terpilih.
watch(pilihSesi, async () => {
  if (cakupan.value !== 'jadwal') return
  filterKelas.value = ''
  await muatMonitoring()
})

onMounted(async () => {
  // Ambang harus siap sebelum sesi dipilih, karena pemilihan sesi langsung memuat monitoring.
  await muatAmbang()
  await muatDaftarSesi()
  pollTimer = setInterval(() => {
    detik++
    // Terhubung: rekonsiliasi tiap 60 dtk. Terputus/menyambung: polling tiap 5 dtk.
    const interval = cakupan.value === 'ruang' && store.koneksi === 'terhubung' ? 60 : 5
    if (detik % interval === 0) void muatMonitoring(false)
  }, 1000)
})

onUnmounted(() => {
  if (pollTimer) clearInterval(pollTimer)
  berhenti()
  store.tutupAlert()
})
</script>

<template>
  <StafLayout>
    <div class="space-y-4">
      <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div>
          <h1 class="text-2xl font-bold tracking-tight text-slate-900">Monitoring Pengawas</h1>
          <p class="text-sm text-slate-500">
            Status siswa realtime.
            <span v-if="infoSesi">{{ judulSesi }}</span>
          </p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
          <span
            class="rounded-full px-2.5 py-1 text-xs font-semibold"
            :class="store.koneksi === 'terhubung' ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800'"
            role="status"
          >
            {{ store.koneksi === 'terhubung' ? 'Langsung' : store.koneksi === 'menyambung' ? 'Menyambung...' : 'Pembaruan berkala' }}
          </span>
          <button class="btn-secondary !min-h-0 !py-1.5 text-xs" @click="aktifkanSuara">
            {{ suaraAktif ? 'Suara alert: aktif' : 'Aktifkan suara alert' }}
          </button>
        </div>
      </div>

      <div v-if="store.alertAktif" class="flex items-center justify-between rounded-xl border border-red-300 bg-red-50 p-3 text-sm font-semibold text-red-800" role="alert">
        <span>Ada siswa yang terkunci atau melewati ambang kunci. Periksa kartu berwarna merah.</span>
        <button class="rounded-lg px-2 py-1 text-xs underline" @click="store.tutupAlert()">Tutup</button>
      </div>
      <div v-if="errorMessage" class="rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-700" role="alert">{{ errorMessage }}</div>
      <div v-if="feedback" class="rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-800" role="status">{{ feedback }}</div>

      <div class="card bg-white p-4">
        <button
          type="button"
          class="flex w-full items-center justify-between text-sm font-semibold text-slate-700 sm:hidden"
          :aria-expanded="filterTerbuka"
          @click="filterTerbuka = !filterTerbuka"
        >
          <span>
            Filter
            <span v-if="jumlahFilterAktif > 0" class="ml-1.5 rounded-full bg-brand-100 px-2 py-0.5 text-xs text-brand-700">{{ jumlahFilterAktif }} aktif</span>
          </span>
          <svg
            class="h-5 w-5 text-slate-500 transition-transform"
            :class="filterTerbuka ? 'rotate-180' : ''"
            viewBox="0 0 20 20"
            fill="currentColor"
            aria-hidden="true"
          >
            <path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 011.06.02L10 11.17l3.71-3.94a.75.75 0 111.08 1.04l-4.25 4.5a.75.75 0 01-1.08 0l-4.25-4.5a.75.75 0 01.02-1.06z" clip-rule="evenodd" />
          </svg>
        </button>
        <div :class="[filterTerbuka ? 'mt-3 flex' : 'hidden sm:flex', 'flex-col gap-3 sm:mt-0 sm:flex-row sm:items-end']">
          <label class="text-xs font-semibold text-slate-600">
            Cakupan
            <select id="pilih-cakupan" v-model="cakupan" class="input mt-1">
              <option value="ruang">Satu ruang</option>
              <option value="jadwal">Semua ruang</option>
            </select>
          </label>
          <label class="min-w-0 flex-1 text-xs font-semibold text-slate-600">
            Sesi
            <select id="pilih-sesi" v-model="pilihSesi" class="input mt-1">
              <option v-for="o in opsiSesi" :key="o.nilai" :value="o.nilai">{{ o.label }}</option>
            </select>
          </label>
          <label v-if="cakupan === 'ruang'" class="text-xs font-semibold text-slate-600">
            Ruang
            <select id="pilih-ruang" v-model="sesiId" class="input mt-1">
              <option v-for="s in ruangSesiOpsi" :key="s.id" :value="s.id">{{ s.ruang }}</option>
            </select>
          </label>
          <label v-else class="text-xs font-semibold text-slate-600">
            Ruang
            <select id="filter-ruang" v-model="filterRuang" class="input mt-1">
              <option value="">Semua ruang</option>
              <option v-for="r in ruangOpsi" :key="r" :value="r">{{ r }}</option>
            </select>
          </label>
          <label class="text-xs font-semibold text-slate-600">
            Kelas
            <select id="filter-kelas" v-model="filterKelas" class="input mt-1">
              <option value="">Semua kelas</option>
              <option v-for="k in kelasOpsi" :key="k" :value="k">{{ k }}</option>
            </select>
          </label>
          <label class="text-xs font-semibold text-slate-600">
            Filter status
            <select v-model="filterStatus" class="input mt-1">
              <option value="semua">Semua</option>
              <option v-for="(label, key) in LABEL_STATUS" :key="key" :value="key">{{ label }}</option>
            </select>
          </label>
        </div>
      </div>

      <div class="grid grid-cols-2 gap-2 sm:grid-cols-5">
        <div v-for="(label, key) in LABEL_STATUS" :key="key" class="rounded-xl p-3 text-center" :class="WARNA[key]">
          <p class="text-xs font-semibold">{{ label }}</p>
          <p class="text-xl font-bold">{{ ringkasan[key] }}</p>
        </div>
      </div>

      <p v-if="sesiOpsi.length === 0 && !loading" class="card bg-white p-8 text-center text-sm text-slate-500">
        Anda belum ditugaskan mengawasi sesi ujian apa pun.
      </p>
      <p v-else-if="loading" class="py-6 text-center text-sm text-slate-500">Memuat data...</p>
      <p v-else-if="tampil.length === 0" class="py-6 text-center text-sm text-slate-500">Tidak ada peserta.</p>

      <ul class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
        <li
          v-for="p in tampil"
          :key="p.id"
          class="card space-y-2 bg-white p-4"
          :class="p.status === 'terkunci' ? 'border-2 border-red-500 bg-red-50' : ''"
        >
          <div class="flex items-start justify-between gap-2">
            <div class="min-w-0">
              <p class="truncate text-sm font-bold text-slate-900">{{ p.nama }}</p>
              <p class="text-xs text-slate-500">{{ p.nis }} - {{ p.kelas }}<span v-if="cakupan === 'jadwal' && ruangPeserta[p.id]"> - {{ ruangPeserta[p.id] }}</span><span v-if="banyakMapel && mapelPeserta[p.id]"> - {{ mapelPeserta[p.id] }}</span></p>
            </div>
            <span class="shrink-0 rounded-full px-2 py-0.5 text-xs font-bold" :class="WARNA[p.status]">{{ LABEL_STATUS[p.status] }}</span>
          </div>
          <div class="flex items-start justify-between text-xs text-slate-600">
            <div class="space-y-0.5">
              <div>Terjawab: <strong>{{ p.terjawab }}</strong></div>
              <div>Nilai sementara: <strong class="font-mono text-slate-800">{{ formatNilaiSementara(p.nilaiSementara) }}</strong></div>
            </div>
            <span>Sisa: <strong class="font-mono">{{ p.sisaDetik > 0 ? formatSisa(p.sisaDetik) : '-' }}</strong></span>
          </div>
          <p v-if="p.jumlahKunci > 0" class="text-xs font-semibold" :class="p.melebihiAmbang ? 'text-red-700' : 'text-amber-700'">
            Dikunci {{ p.jumlahKunci }}x<span v-if="p.melebihiAmbang"> - melewati ambang{{ ambang ? ` (${ambang}x)` : '' }}, periksa siswa ini</span>
          </p>
          <div class="flex gap-2 pt-1">
            <button v-if="p.status === 'terkunci'" class="btn-primary flex-1 !min-h-touch text-xs" @click="mintaBukaKunci(p)">Buka Kunci</button>
            <button
              v-if="['belum_login', 'menunggu', 'mengerjakan', 'terkunci'].includes(p.status)"
              class="btn-secondary flex-1 !min-h-touch text-xs"
              @click="targetReset = p"
            >
              Reset Login
            </button>
          </div>
        </li>
      </ul>
    </div>

    <!-- Modal Buka Kunci -->
    <div v-if="target" class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true" aria-labelledby="judul-buka">
      <div class="card w-full max-w-md space-y-3 bg-white p-5">
        <h2 id="judul-buka" class="text-base font-bold text-slate-900">Buka kunci: {{ target.nama }}</h2>
        <p class="text-xs text-slate-500">Alasan wajib diisi (minimal 5 karakter) dan tercatat dalam riwayat aktivitas.</p>
        <div class="flex flex-wrap gap-1.5">
          <button v-for="a in ALASAN_CEPAT" :key="a" type="button" class="rounded-full border border-slate-300 px-2.5 py-1 text-xs hover:bg-slate-100" @click="alasan = a">{{ a }}</button>
        </div>
        <textarea v-model="alasan" rows="3" class="input" placeholder="Tuliskan alasan membuka kunci..."></textarea>
        <div class="flex gap-2">
          <button class="btn-secondary flex-1" :disabled="aksiLoading" @click="target = null">Batal</button>
          <button class="btn-primary flex-1" :disabled="aksiLoading || !alasanValid(alasan)" @click="bukaKunci">
            {{ aksiLoading ? 'Memproses...' : 'Buka Kunci' }}
          </button>
        </div>
      </div>
    </div>

    <!-- Modal Reset Login -->
    <div v-if="targetReset" class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true">
      <div class="card w-full max-w-sm space-y-3 bg-white p-5">
        <h2 class="text-base font-bold text-slate-900">Reset login {{ targetReset.nama }}?</h2>
        <p class="text-sm text-slate-600">Sesi login siswa dihapus agar dapat masuk dari perangkat lain. Jawaban dan waktu ujian tidak berubah.</p>
        <div class="flex gap-2">
          <button class="btn-secondary flex-1" :disabled="aksiLoading" @click="targetReset = null">Batal</button>
          <button class="btn-primary flex-1" :disabled="aksiLoading" @click="resetLogin">{{ aksiLoading ? 'Memproses...' : 'Ya, Reset' }}</button>
        </div>
      </div>
    </div>
  </StafLayout>
</template>
