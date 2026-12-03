<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { apiClient } from '@/api/client'
import MenjodohkanPasang from '@/components/MenjodohkanPasang.vue'
import StafLayout from '@/components/StafLayout.vue'
import { renderMathInHtml } from '@/lib/katex'
import { normalisasiSoal, sudahDijawab, type NilaiJawaban, type SoalUjian } from '@/lib/ujianKontrak'

/**
 * Pratinjau tampilan siswa untuk seluruh bank soal sebuah mapel, berbentuk kuis interaktif untuk staf: pilihan yang
 * sesuai kunci berwarna hijau, yang salah merah, sehingga guru dapat memastikan kunci sudah diatur dengan benar.
 * Jawaban hanya di memori halaman ini dan tidak pernah dikirim ke server.
 */
interface MapelPratinjau {
  id: number
  kode: string
  nama: string
  jumlah_soal: number
}

const daftarMapel = ref<MapelPratinjau[]>([])
const mapelId = ref<number | null>(null)
const soalList = ref<SoalUjian[]>([])
const currentIndex = ref(0)
const answers = ref<Record<number, NilaiJawaban | undefined>>({})
const loading = ref(true)
const errorMessage = ref('')
const showNav = ref(false)
/** Kunci per soal (dalam id opsi), dari server. Hanya untuk pratinjau staf. */
// eslint-disable-next-line @typescript-eslint/no-explicit-any
const kunciSoal = ref<Record<number, any>>({})
/** Soal non-PG yang sudah diperiksa lewat tombol "Periksa Jawaban". PG langsung diperiksa saat dipilih. */
const diperiksa = ref<Record<number, boolean>>({})

const currentSoal = computed(() => soalList.value[currentIndex.value])
const kunci = computed(() => (currentSoal.value ? kunciSoal.value[currentSoal.value.soalId] : undefined))
const periksaAktif = computed(() => !!currentSoal.value && !!diperiksa.value[currentSoal.value.soalId])

const sama = (a: unknown, b: unknown) => String(a) === String(b)
const pilihanKompleks = (id: number): (string | number)[] => {
  const j = answers.value[id]
  return Array.isArray(j) ? j : []
}
const petaJawaban = (id: number): Record<string, string | number> => {
  const j = answers.value[id]
  return j && typeof j === 'object' && !Array.isArray(j) ? j : {}
}
const kunciKompleks = (): (string | number)[] => (Array.isArray(kunci.value) ? kunci.value : [])
const kunciPeta = (): Record<string, string | number> =>
  kunci.value && typeof kunci.value === 'object' && !Array.isArray(kunci.value) ? kunci.value : {}

function pilihPg(id: number | string) {
  if (currentSoal.value) answers.value[currentSoal.value.soalId] = id
}
function togglePgKompleks(id: number | string) {
  if (!currentSoal.value) return
  const sid = currentSoal.value.soalId
  const arr = [...pilihanKompleks(sid)]
  const idx = arr.findIndex((v) => sama(v, id))
  if (idx >= 0) arr.splice(idx, 1)
  else arr.push(id)
  answers.value[sid] = arr
}
function setBenarSalah(id: number | string, val: 'BENAR' | 'SALAH') {
  if (!currentSoal.value) return
  const sid = currentSoal.value.soalId
  answers.value[sid] = { ...petaJawaban(sid), [String(id)]: val }
}
function setPasangan(peta: Record<string, string | number>) {
  if (currentSoal.value) answers.value[currentSoal.value.soalId] = peta
}
function onEssayInput(e: Event) {
  if (currentSoal.value) answers.value[currentSoal.value.soalId] = (e.target as HTMLTextAreaElement).value
}

function periksa() {
  if (currentSoal.value) diperiksa.value = { ...diperiksa.value, [currentSoal.value.soalId]: true }
}
function ulangi() {
  if (!currentSoal.value) return
  const id = currentSoal.value.soalId
  diperiksa.value = { ...diperiksa.value, [id]: false }
  answers.value = { ...answers.value, [id]: undefined }
}

/** Warna opsi PG: begitu ada jawaban, opsi kunci hijau dan pilihan yang salah merah. */
function kelasPg(id: number | string): string {
  const sid = currentSoal.value!.soalId
  const adaJawaban = answers.value[sid] !== undefined
  const benar = kunci.value !== null && kunci.value !== undefined && sama(kunci.value, id)
  if (adaJawaban && benar) return 'border-emerald-600 bg-emerald-50 font-semibold'
  if (adaJawaban && sama(answers.value[sid], id)) return 'border-red-600 bg-red-50 font-semibold'
  return 'border-slate-200 bg-white hover:bg-slate-50'
}
function badgePg(id: number | string): string {
  const k = kelasPg(id)
  if (k.includes('emerald')) return 'border-emerald-600 bg-emerald-600 text-white'
  if (k.includes('red')) return 'border-red-600 bg-red-600 text-white'
  return 'border-slate-300 text-slate-600'
}
function kelasKompleks(id: number | string): string {
  const dipilih = pilihanKompleks(currentSoal.value!.soalId).some((v) => sama(v, id))
  const benar = kunciKompleks().some((v) => sama(v, id))
  if (!periksaAktif.value) return dipilih ? 'border-brand-600 bg-brand-50/70 font-semibold' : 'border-slate-200 bg-white hover:bg-slate-50'
  if (dipilih && benar) return 'border-emerald-600 bg-emerald-50 font-semibold'
  if (dipilih) return 'border-red-600 bg-red-50 font-semibold'
  if (benar) return 'border-emerald-500 border-dashed bg-white'
  return 'border-slate-200 bg-white'
}
function kelasBenarSalah(opsiId: number | string, pilihan: 'BENAR' | 'SALAH'): string {
  const dipilih = petaJawaban(currentSoal.value!.soalId)[String(opsiId)] === pilihan
  const kunciBs = kunciPeta()[String(opsiId)]
  if (periksaAktif.value && dipilih) return kunciBs === pilihan ? 'border-emerald-600 bg-emerald-600 text-white' : 'border-red-600 bg-red-600 text-white'
  if (periksaAktif.value && kunciBs === pilihan) return 'border-emerald-500 border-dashed bg-white text-emerald-700'
  if (dipilih) return 'border-brand-600 bg-brand-600 text-white'
  return 'border-slate-300 bg-white text-slate-700'
}

/** Rincian benar/salah tiap pasangan menjodohkan setelah diperiksa. */
const rincianPasangan = computed(() => {
  const soal = currentSoal.value
  if (!soal || soal.tipe !== 'menjodohkan') return []
  const k = kunciPeta()
  const j = petaJawaban(soal.soalId)
  const teksKanan = (id: unknown) => soal.kanan.find((x) => sama(x.id, id))?.konten ?? ''
  return soal.kiri.map((kiri) => {
    const dijawab = j[String(kiri.id)]
    const kunciId = k[String(kiri.id)]
    return {
      id: kiri.id,
      kiri: kiri.konten,
      dijawab: dijawab === undefined ? null : teksKanan(dijawab),
      kunci: kunciId === undefined ? null : teksKanan(kunciId),
      benar: dijawab !== undefined && kunciId !== undefined && sama(dijawab, kunciId)
    }
  })
})
const jumlahBenarPasangan = computed(() => rincianPasangan.value.filter((r) => r.benar).length)

function ke(idx: number) {
  if (idx >= 0 && idx < soalList.value.length) {
    currentIndex.value = idx
    showNav.value = false
    window.scrollTo({ top: 0 })
  }
}

async function muatSoal() {
  soalList.value = []
  answers.value = {}
  diperiksa.value = {}
  kunciSoal.value = {}
  currentIndex.value = 0
  errorMessage.value = ''
  if (!mapelId.value) return
  loading.value = true
  try {
    const res = await apiClient.get('/pratinjau/soal', { params: { mapel_id: mapelId.value } })
    const mentah = res.data.data ?? []
    soalList.value = normalisasiSoal(mentah)
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    kunciSoal.value = Object.fromEntries(mentah.map((m: any) => [m.soal_id, m.jawaban_benar]))
  } catch (err) {
    errorMessage.value = err instanceof Error ? err.message : 'Gagal memuat soal.'
  } finally {
    loading.value = false
  }
}

onMounted(async () => {
  try {
    const res = await apiClient.get('/pratinjau/mapel')
    daftarMapel.value = res.data.data ?? []
    mapelId.value = daftarMapel.value[0]?.id ?? null
  } catch (err) {
    errorMessage.value = err instanceof Error ? err.message : 'Gagal memuat daftar mapel.'
  } finally {
    loading.value = false
  }
})

watch(mapelId, () => void muatSoal())
</script>

<template>
  <StafLayout>
  <div class="mx-auto max-w-xl space-y-3 text-slate-800">
    <div>
      <h1 class="text-2xl font-bold tracking-tight text-slate-900">Pratinjau Soal</h1>
      <p class="text-xs text-slate-500">Coba soal seperti siswa dan pastikan kunci jawaban sudah benar.</p>
    </div>
    <header class="overflow-hidden rounded-xl border border-amber-300 bg-amber-50">
      <div class="flex flex-wrap items-center gap-2 px-3 py-2">
        <span class="rounded bg-amber-500 px-2 py-0.5 text-xs font-bold text-white">PRATINJAU</span>
        <select
          id="pratinjau-mapel"
          v-model="mapelId"
          class="input !min-h-0 flex-1 py-1 text-sm"
          aria-label="Mata pelajaran"
        >
          <option v-for="m in daftarMapel" :key="m.id" :value="m.id">{{ m.kode }} — {{ m.nama }} ({{ m.jumlah_soal }} soal)</option>
        </select>
        <button v-if="soalList.length" class="btn-secondary !min-h-0 px-3 py-1 text-xs" @click="showNav = true">
          No. {{ currentIndex + 1 }} / {{ soalList.length }}
        </button>
      </div>
      <p class="px-3 pb-1.5 text-center text-[11px] text-amber-800">Pratinjau interaktif: hijau = sesuai kunci, merah = salah. Jawaban tidak disimpan.</p>
    </header>

    <div v-if="loading" class="p-10 text-center text-sm text-slate-500">Memuat soal...</div>
    <div v-else-if="errorMessage" class="mx-auto max-w-xl p-4">
      <div class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-700" role="alert">{{ errorMessage }}</div>
    </div>
    <div v-else-if="!daftarMapel.length" class="p-10 text-center text-sm text-slate-500">Belum ada soal di bank soal.</div>

    <main v-else-if="currentSoal">
      <div class="card space-y-4 bg-white p-4 sm:p-5">
        <div class="flex items-center gap-2 border-b border-slate-100 pb-3">
          <span class="flex h-7 min-w-7 items-center justify-center rounded-md bg-brand-600 px-1.5 text-xs font-bold tabular-nums text-white">{{ currentIndex + 1 }}</span>
          <span class="rounded bg-slate-100 px-2 py-0.5 text-xs font-bold uppercase text-slate-700">{{ currentSoal.tipe.replace('_', ' ') }}</span>
        </div>

        <div class="konten-soal prose prose-base max-w-none text-[16px] leading-relaxed text-slate-800" dir="auto" v-html="renderMathInHtml(currentSoal.konten)"></div>

        <div v-if="currentSoal.tipe === 'pg'" class="space-y-2 pt-2">
          <div
            v-for="(opsi, oIdx) in currentSoal.opsi"
            :key="opsi.id"
            class="flex min-h-touch cursor-pointer items-center gap-3 rounded-xl border p-3.5 transition-all"
            :class="kelasPg(opsi.id)"
            @click="pilihPg(opsi.id)"
          >
            <div class="flex h-7 w-7 shrink-0 items-center justify-center rounded-md border text-xs font-bold" :class="badgePg(opsi.id)">
              {{ String.fromCharCode(65 + oIdx) }}
            </div>
            <div class="konten-soal flex-1 text-[16px]" dir="auto" v-html="renderMathInHtml(opsi.konten)"></div>
          </div>
        </div>

        <div v-if="currentSoal.tipe === 'pg_kompleks'" class="space-y-2 pt-2">
          <p class="text-xs font-semibold italic text-slate-500">Pilih satu atau lebih jawaban yang benar. Memilih opsi yang salah akan mengurangi nilai.</p>
          <div
            v-for="(opsi, oIdx) in currentSoal.opsi"
            :key="opsi.id"
            class="flex min-h-touch cursor-pointer items-center gap-3 rounded-xl border p-3.5 transition-all"
            :class="kelasKompleks(opsi.id)"
            @click="togglePgKompleks(opsi.id)"
          >
            <input type="checkbox" :checked="pilihanKompleks(currentSoal.soalId).some((v) => sama(v, opsi.id))" class="pointer-events-none h-5 w-5 shrink-0 rounded text-brand-600" />
            <span class="shrink-0 text-xs font-bold text-slate-500">{{ String.fromCharCode(65 + oIdx) }}.</span>
            <div class="konten-soal flex-1 text-[16px]" dir="auto" v-html="renderMathInHtml(opsi.konten)"></div>
          </div>
          <p v-if="periksaAktif" class="text-[11px] text-slate-500">Garis putus hijau = opsi kunci yang belum Anda pilih.</p>
        </div>

        <div v-if="currentSoal.tipe === 'benar_salah'" class="space-y-3 pt-2">
          <p class="text-xs font-semibold italic text-slate-500">Tentukan nilai kebenaran untuk tiap pernyataan:</p>
          <div v-for="opsi in currentSoal.opsi" :key="opsi.id" class="space-y-2 rounded-xl border border-slate-200 bg-slate-50 p-3">
            <div class="konten-soal text-[15px] font-medium text-slate-800" dir="auto" v-html="renderMathInHtml(opsi.konten)"></div>
            <div class="flex gap-2">
              <button type="button" class="min-h-touch flex-1 rounded-lg border py-2 text-xs font-bold" :class="kelasBenarSalah(opsi.id, 'BENAR')" @click="setBenarSalah(opsi.id, 'BENAR')">Benar</button>
              <button type="button" class="min-h-touch flex-1 rounded-lg border py-2 text-xs font-bold" :class="kelasBenarSalah(opsi.id, 'SALAH')" @click="setBenarSalah(opsi.id, 'SALAH')">Salah</button>
            </div>
          </div>
        </div>

        <div v-if="currentSoal.tipe === 'menjodohkan'" class="pt-2">
          <MenjodohkanPasang :kiri="currentSoal.kiri ?? []" :kanan="currentSoal.kanan ?? []" :model-value="petaJawaban(currentSoal.soalId)" @update:model-value="setPasangan" />
        </div>

        <div v-if="currentSoal.tipe === 'essay'" class="space-y-2 pt-2">
          <label class="block text-xs font-semibold text-slate-500">Tuliskan jawaban lengkap Anda di bawah ini:</label>
          <textarea :value="(answers[currentSoal.soalId] as string) ?? ''" rows="6" placeholder="Ketik uraian jawaban di sini..." class="input select-text p-3 text-[16px] leading-relaxed" @input="onEssayInput"></textarea>
        </div>

        <!-- Umpan balik: PG langsung saat dipilih; tipe lain lewat tombol Periksa -->
        <div v-if="currentSoal.tipe !== 'pg'" class="space-y-2 pt-1">
          <div v-if="periksaAktif && currentSoal.tipe === 'menjodohkan'" class="space-y-1.5 rounded-xl border border-slate-200 p-3 text-sm">
            <p class="text-xs font-bold text-slate-600">Hasil: {{ jumlahBenarPasangan }} dari {{ rincianPasangan.length }} pasangan benar</p>
            <div v-for="r in rincianPasangan" :key="r.id" class="rounded-lg border p-2" :class="r.benar ? 'border-emerald-500 bg-emerald-50' : 'border-red-500 bg-red-50'">
              <div class="konten-soal font-medium" dir="auto" v-html="renderMathInHtml(r.kiri)"></div>
              <div v-if="r.dijawab" class="konten-soal text-xs text-slate-600" dir="auto" v-html="'Jawaban: ' + renderMathInHtml(r.dijawab)"></div>
              <div v-else class="text-xs italic text-slate-500">Belum dipasangkan</div>
              <div v-if="!r.benar && r.kunci" class="konten-soal text-xs font-semibold text-emerald-700" dir="auto" v-html="'Kunci: ' + renderMathInHtml(r.kunci)"></div>
            </div>
          </div>
          <div v-if="periksaAktif && currentSoal.tipe === 'essay'" class="rounded-xl border border-emerald-300 bg-emerald-50 p-3 text-sm text-slate-800">
            <p class="mb-1 text-xs font-bold text-emerald-700">Kunci jawaban</p>
            <div v-if="typeof kunci === 'string'" class="konten-soal" dir="auto" v-html="renderMathInHtml(kunci)"></div>
            <p v-else class="text-xs italic text-slate-500">Kunci essay belum diisi pada soal ini.</p>
          </div>
          <button v-if="!periksaAktif" type="button" class="btn-primary !min-h-touch w-full text-sm" @click="periksa">Periksa Jawaban</button>
          <button v-else type="button" class="btn-secondary !min-h-touch w-full text-sm" @click="ulangi">Coba Lagi</button>
        </div>
        <div v-else-if="answers[currentSoal.soalId] !== undefined" class="pt-1">
          <button type="button" class="btn-secondary !min-h-touch w-full text-sm" @click="ulangi">Coba Lagi</button>
        </div>
      </div>
    </main>
    <div v-else-if="mapelId" class="p-10 text-center text-sm text-slate-500">Mapel ini belum memiliki soal.</div>

    <footer v-if="currentSoal">
      <div class="flex items-center justify-between gap-2">
        <button class="btn-secondary !min-h-touch flex-1 text-sm" :disabled="currentIndex === 0" @click="ke(currentIndex - 1)">Sebelumnya</button>
        <button class="btn-primary !min-h-touch flex-1 text-sm" :disabled="currentIndex >= soalList.length - 1" @click="ke(currentIndex + 1)">Selanjutnya</button>
      </div>
    </footer>

    <div v-if="showNav" class="fixed inset-0 z-50 flex items-end justify-center bg-black/50 p-2 sm:items-center sm:p-4">
      <div class="card max-h-[85vh] w-full max-w-md overflow-y-auto rounded-t-2xl bg-white p-4 sm:rounded-2xl">
        <div class="mb-3 flex items-center justify-between border-b pb-2">
          <h3 class="text-sm font-bold text-slate-800">Daftar Nomor Soal</h3>
          <button class="rounded-lg p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-600" aria-label="Tutup" @click="showNav = false">✕</button>
        </div>
        <div class="grid grid-cols-5 gap-2.5">
          <button
            v-for="(soal, idx) in soalList"
            :key="soal.soalId"
            class="flex h-11 w-full items-center justify-center rounded-xl text-xs font-bold"
            :class="[currentIndex === idx ? 'ring-2 ring-brand-500 ring-offset-2' : '', sudahDijawab(answers[soal.soalId]) ? 'bg-brand-600 text-white' : 'bg-slate-100 text-slate-700 hover:bg-slate-200']"
            @click="ke(idx)"
          >
            {{ idx + 1 }}
          </button>
        </div>
      </div>
    </div>
  </div>
  </StafLayout>
</template>
