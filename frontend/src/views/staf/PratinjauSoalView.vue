<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { apiClient } from '@/api/client'
import MenjodohkanPasang from '@/components/MenjodohkanPasang.vue'
import { renderMathInHtml } from '@/lib/katex'
import { normalisasiSoal, sudahDijawab, type NilaiJawaban, type SoalUjian } from '@/lib/ujianKontrak'

/**
 * Pratinjau tampilan siswa untuk seluruh bank soal sebuah mapel. Tidak ada di menu; dibuka lewat alamat /pratinjau.
 * Murni hanya-lihat: jawaban hanya di memori halaman ini dan tidak pernah dikirim ke server.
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

const currentSoal = computed(() => soalList.value[currentIndex.value])

const sama = (a: unknown, b: unknown) => String(a) === String(b)
const pilihanKompleks = (id: number): (string | number)[] => {
  const j = answers.value[id]
  return Array.isArray(j) ? j : []
}
const petaJawaban = (id: number): Record<string, string | number> => {
  const j = answers.value[id]
  return j && typeof j === 'object' && !Array.isArray(j) ? j : {}
}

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
  currentIndex.value = 0
  errorMessage.value = ''
  if (!mapelId.value) return
  loading.value = true
  try {
    const res = await apiClient.get('/pratinjau/soal', { params: { mapel_id: mapelId.value } })
    soalList.value = normalisasiSoal(res.data.data ?? [])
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
  <div class="min-h-screen bg-slate-100 pb-24 text-slate-800">
    <header class="sticky top-0 z-40 border-b border-amber-300 bg-amber-50">
      <div class="mx-auto flex max-w-xl flex-wrap items-center gap-2 px-3 py-2">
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
      <p class="px-3 pb-1.5 text-center text-[11px] text-amber-800">Tampilan sisi siswa, hanya untuk dilihat. Jawaban tidak disimpan.</p>
    </header>

    <div v-if="loading" class="p-10 text-center text-sm text-slate-500">Memuat soal...</div>
    <div v-else-if="errorMessage" class="mx-auto max-w-xl p-4">
      <div class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-700" role="alert">{{ errorMessage }}</div>
    </div>
    <div v-else-if="!daftarMapel.length" class="p-10 text-center text-sm text-slate-500">Belum ada soal di bank soal.</div>

    <main v-else-if="currentSoal" class="mx-auto max-w-xl p-4 sm:p-6">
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
            :class="sama(answers[currentSoal.soalId], opsi.id) ? 'border-brand-600 bg-brand-50/70 font-semibold' : 'border-slate-200 bg-white hover:bg-slate-50'"
            @click="pilihPg(opsi.id)"
          >
            <div class="flex h-7 w-7 shrink-0 items-center justify-center rounded-md border text-xs font-bold" :class="sama(answers[currentSoal.soalId], opsi.id) ? 'border-brand-600 bg-brand-600 text-white' : 'border-slate-300 text-slate-600'">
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
            :class="pilihanKompleks(currentSoal.soalId).some((v) => sama(v, opsi.id)) ? 'border-brand-600 bg-brand-50/70 font-semibold' : 'border-slate-200 bg-white hover:bg-slate-50'"
            @click="togglePgKompleks(opsi.id)"
          >
            <input type="checkbox" :checked="pilihanKompleks(currentSoal.soalId).some((v) => sama(v, opsi.id))" class="pointer-events-none h-5 w-5 shrink-0 rounded text-brand-600" />
            <span class="shrink-0 text-xs font-bold text-slate-500">{{ String.fromCharCode(65 + oIdx) }}.</span>
            <div class="konten-soal flex-1 text-[16px]" dir="auto" v-html="renderMathInHtml(opsi.konten)"></div>
          </div>
        </div>

        <div v-if="currentSoal.tipe === 'benar_salah'" class="space-y-3 pt-2">
          <p class="text-xs font-semibold italic text-slate-500">Tentukan nilai kebenaran untuk tiap pernyataan:</p>
          <div v-for="opsi in currentSoal.opsi" :key="opsi.id" class="space-y-2 rounded-xl border border-slate-200 bg-slate-50 p-3">
            <div class="konten-soal text-[15px] font-medium text-slate-800" dir="auto" v-html="renderMathInHtml(opsi.konten)"></div>
            <div class="flex gap-2">
              <button type="button" class="min-h-touch flex-1 rounded-lg border py-2 text-xs font-bold" :class="petaJawaban(currentSoal.soalId)[String(opsi.id)] === 'BENAR' ? 'border-emerald-600 bg-emerald-600 text-white' : 'border-slate-300 bg-white text-slate-700'" @click="setBenarSalah(opsi.id, 'BENAR')">Benar</button>
              <button type="button" class="min-h-touch flex-1 rounded-lg border py-2 text-xs font-bold" :class="petaJawaban(currentSoal.soalId)[String(opsi.id)] === 'SALAH' ? 'border-red-600 bg-red-600 text-white' : 'border-slate-300 bg-white text-slate-700'" @click="setBenarSalah(opsi.id, 'SALAH')">Salah</button>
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
      </div>
    </main>
    <div v-else-if="mapelId" class="p-10 text-center text-sm text-slate-500">Mapel ini belum memiliki soal.</div>

    <footer v-if="currentSoal" class="fixed inset-x-0 bottom-0 z-40 border-t border-slate-200 bg-white/95 p-3 backdrop-blur">
      <div class="mx-auto flex max-w-xl items-center justify-between gap-2">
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
</template>
