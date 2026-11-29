<script setup lang="ts">
import TabelMemuat from '@/components/TabelMemuat.vue'
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import StafLayout from '@/components/StafLayout.vue'
import { apiClient } from '@/api/client'
import { renderMathInHtml } from '@/lib/katex'
import { teksKayaKeHtml } from '@/lib/teksKaya'
import { labelBenarSalah, perluPerhatian, tampilanStatus } from '@/lib/periksaJawaban'

interface PesertaRingkas {
  peserta_id: number
  nama_siswa: string | null
  nis: string | null
  kelas: string | null
  status: string
  status_nilai: string | null
  total: string | null
  maksimal: string | null
  nilai_akhir: string | null
}
interface Rincian {
  label: string
  konten: string
  dipilih?: boolean
  kunci?: boolean | string | null
  jawaban?: string | null
  benar?: boolean
}
interface Butir {
  nomor: number
  soal_id: number
  tipe: string
  konten: string
  rincian: Rincian[]
  jawaban_teks: string | null
  kunci_teks: string | null
  rubrik: string | null
  catatan: string | null
  skor: string
  skor_tersimpan: string | null
  skor_maksimal: string
  status: string
  tidak_sinkron: boolean
}
interface Detail {
  peserta: PesertaRingkas
  ringkasan: Record<string, number>
  butir: Butir[]
}
interface Opsi {
  id: number
  label: string
}

const jadwalOpsi = ref<Opsi[]>([])
const kelasOpsi = ref<Opsi[]>([])
const jadwalId = ref<number | null>(null)
const kelasId = ref<number | ''>('')
const daftar = ref<PesertaRingkas[]>([])
const detail = ref<Detail | null>(null)
const hanyaPerhatian = ref(false)
const loading = ref(false)
const loadingDetail = ref(false)
const errorMessage = ref('')

const butirTampil = computed(() => (detail.value?.butir ?? []).filter((b) => !hanyaPerhatian.value || perluPerhatian(b)))

async function muatPilihan() {
  try {
    const [jadwal, kelas] = await Promise.all([apiClient.get('/jadwal'), apiClient.get('/kelas')])
    jadwalOpsi.value = (jadwal.data.data ?? []).map((j: { id: number; nama: string; mapel?: { nama: string } }) => ({
      id: j.id,
      label: `${j.nama}${j.mapel ? ` - ${j.mapel.nama}` : ''}`
    }))
    kelasOpsi.value = (kelas.data.data ?? []).map((k: { id: number; nama: string }) => ({ id: k.id, label: k.nama }))
    jadwalId.value = jadwalOpsi.value[0]?.id ?? null
  } catch (err) {
    errorMessage.value = err instanceof Error ? err.message : 'Gagal memuat pilihan.'
  }
}

const INTERVAL_MS = 30_000
const otomatis = ref(true)
const diperbarui = ref('')
let timer: ReturnType<typeof setInterval> | null = null

function catatWaktu() {
  diperbarui.value = new Date().toLocaleTimeString('id-ID')
}

/** `senyap`: muat ulang tanpa kerangka pemuatan dan tanpa mengosongkan tampilan (dipakai penyegaran otomatis). */
async function muatDaftar(senyap = false) {
  if (!senyap) detail.value = null
  if (!jadwalId.value) return
  if (!senyap) loading.value = true
  errorMessage.value = ''
  try {
    const res = await apiClient.get('/periksa-jawaban', {
      params: { jadwal_id: jadwalId.value, ...(kelasId.value !== '' ? { kelas_id: kelasId.value } : {}) }
    })
    daftar.value = res.data.data ?? []
    catatWaktu()
  } catch (err) {
    if (!senyap) daftar.value = []
    errorMessage.value = err instanceof Error ? err.message : 'Gagal memuat daftar peserta.'
  } finally {
    loading.value = false
  }
}

async function bukaDetail(pesertaId: number, senyap = false) {
  if (!senyap) loadingDetail.value = true
  errorMessage.value = ''
  try {
    const res = await apiClient.get(`/periksa-jawaban/${pesertaId}`)
    detail.value = res.data.data
    if (!senyap) hanyaPerhatian.value = false
    catatWaktu()
  } catch (err) {
    errorMessage.value = err instanceof Error ? err.message : 'Gagal memuat jawaban siswa.'
  } finally {
    loadingDetail.value = false
  }
}

function segarkan(senyap = true) {
  if (detail.value) return bukaDetail(detail.value.peserta.peserta_id, true)
  return muatDaftar(senyap)
}

function aturTimer() {
  if (timer) clearInterval(timer)
  timer = null
  if (otomatis.value) {
    timer = setInterval(() => {
      if (document.visibilityState === 'visible') void segarkan(true)
    }, INTERVAL_MS)
  }
}

function barisKelas(r: Rincian, tipe: string): string {
  if (tipe === 'pg' || tipe === 'pg_kompleks') {
    if (r.dipilih && r.kunci) return 'border-emerald-300 bg-emerald-50'
    if (r.dipilih) return 'border-red-300 bg-red-50'
    if (r.kunci) return 'border-amber-300 bg-amber-50'
  }
  return 'border-slate-200 bg-white'
}

watch([jadwalId, kelasId], () => muatDaftar())
watch(otomatis, aturTimer)
onMounted(() => {
  void muatPilihan()
  aturTimer()
})
onBeforeUnmount(() => {
  if (timer) clearInterval(timer)
})
</script>

<template>
  <StafLayout>
    <div class="space-y-4">
      <div>
        <h1 class="text-2xl font-bold tracking-tight text-slate-900">Periksa Jawaban Siswa</h1>
        <p class="text-sm text-slate-500">
          Lihat jawaban setiap siswa berdampingan dengan kunci dan skornya. Cocok untuk memastikan penilaian berjalan benar.
        </p>
      </div>

      <div v-if="errorMessage" class="rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-700" role="alert">{{ errorMessage }}</div>

      <div class="flex flex-wrap items-center gap-3 text-xs text-slate-600">
        <label class="flex items-center gap-2 font-medium">
          <input v-model="otomatis" type="checkbox" class="h-4 w-4" />
          Segarkan otomatis tiap 30 detik
        </label>
        <button type="button" class="font-semibold text-brand-600" @click="segarkan(false)">Segarkan sekarang</button>
        <span v-if="diperbarui" role="status">Diperbarui {{ diperbarui }}</span>
      </div>

      <div v-if="!detail" class="card grid gap-3 bg-white p-4 sm:grid-cols-2">
        <label class="text-xs font-semibold text-slate-600">
          Jadwal ujian
          <select v-model="jadwalId" class="input mt-1">
            <option v-for="j in jadwalOpsi" :key="j.id" :value="j.id">{{ j.label }}</option>
          </select>
        </label>
        <label class="text-xs font-semibold text-slate-600">
          Kelas (opsional)
          <select v-model="kelasId" class="input mt-1">
            <option value="">Semua kelas yang diampu</option>
            <option v-for="k in kelasOpsi" :key="k.id" :value="k.id">{{ k.label }}</option>
          </select>
        </label>
      </div>

      <!-- Daftar peserta -->
      <div v-if="!detail" class="card overflow-x-auto bg-white">
        <table class="w-full min-w-[640px] text-left text-sm">
          <thead class="border-b border-slate-200 bg-slate-50 text-xs text-slate-500">
            <tr>
              <th class="px-3 py-2">Nama</th>
              <th class="px-3 py-2">NIS</th>
              <th class="px-3 py-2">Kelas</th>
              <th class="px-3 py-2">Status</th>
              <th class="px-3 py-2">Nilai</th>
              <th class="px-3 py-2"></th>
            </tr>
          </thead>
          <tbody>
            <TabelMemuat v-if="loading" :kolom="6" :baris="5" />
            <template v-else>
              <tr v-for="p in daftar" :key="p.peserta_id" class="border-b border-slate-100">
                <td class="px-3 py-2 font-semibold text-slate-900">{{ p.nama_siswa }}</td>
                <td class="px-3 py-2 text-slate-600">{{ p.nis }}</td>
                <td class="px-3 py-2 text-slate-600">{{ p.kelas }}</td>
                <td class="px-3 py-2 text-xs capitalize text-slate-600">{{ p.status }}</td>
                <td class="px-3 py-2 tabular-nums">{{ p.nilai_akhir ?? '-' }}</td>
                <td class="px-3 py-2 text-right">
                  <button class="btn-secondary !min-h-0 !py-1 text-xs" :disabled="loadingDetail" @click="bukaDetail(p.peserta_id)">Periksa</button>
                </td>
              </tr>
              <tr v-if="daftar.length === 0">
                <td colspan="6" class="px-3 py-8 text-center text-slate-500">Belum ada peserta yang mengerjakan.</td>
              </tr>
            </template>
          </tbody>
        </table>
      </div>

      <!-- Detail jawaban -->
      <template v-else>
        <div class="card flex flex-wrap items-center justify-between gap-3 bg-white p-4">
          <div>
            <button class="mb-1 text-xs font-semibold text-brand-600" @click="detail = null">&larr; Kembali ke daftar</button>
            <p class="text-lg font-bold text-slate-900">{{ detail.peserta.nama_siswa }}</p>
            <p class="text-xs text-slate-500">NIS {{ detail.peserta.nis }} &middot; Kelas {{ detail.peserta.kelas }}</p>
          </div>
          <div class="text-right">
            <p class="text-xs text-slate-500">Nilai akhir</p>
            <p class="text-2xl font-bold tabular-nums text-slate-900">{{ detail.peserta.nilai_akhir ?? '-' }}</p>
            <p class="text-xs text-slate-500">Skor {{ detail.peserta.total ?? '-' }} / {{ detail.peserta.maksimal ?? '-' }}</p>
          </div>
        </div>

        <div class="flex flex-wrap items-center gap-2 text-xs font-semibold">
          <span class="rounded-full bg-emerald-100 px-2.5 py-1 text-emerald-800">Benar {{ detail.ringkasan.benar }}</span>
          <span class="rounded-full bg-amber-100 px-2.5 py-1 text-amber-800">Sebagian {{ detail.ringkasan.sebagian }}</span>
          <span class="rounded-full bg-red-100 px-2.5 py-1 text-red-800">Salah {{ detail.ringkasan.salah }}</span>
          <span class="rounded-full bg-slate-200 px-2.5 py-1 text-slate-700">Kosong {{ detail.ringkasan.kosong }}</span>
          <span v-if="detail.ringkasan.menunggu_koreksi" class="rounded-full bg-sky-100 px-2.5 py-1 text-sky-800">Menunggu koreksi {{ detail.ringkasan.menunggu_koreksi }}</span>
          <label class="ml-auto flex items-center gap-2 font-medium text-slate-600">
            <input v-model="hanyaPerhatian" type="checkbox" class="h-4 w-4" />
            Hanya butir yang perlu dicek
          </label>
        </div>

        <div
          v-if="detail.ringkasan.tidak_sinkron > 0"
          class="rounded-xl border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900"
          role="alert"
        >
          <strong>{{ detail.ringkasan.tidak_sinkron }} butir</strong> punya skor tersimpan yang berbeda dari hasil hitung ulang. Skor "hitung ulang" dipakai
          sebagai acuan di halaman ini; periksa penilaian siswa ini bila nilai akhir terasa janggal.
        </div>

        <div v-for="b in butirTampil" :key="b.soal_id" class="card space-y-3 bg-white p-4">
          <div class="flex flex-wrap items-center gap-2">
            <span class="rounded-md bg-brand-50 px-2 py-0.5 text-xs font-bold text-brand-700">#{{ b.nomor }}</span>
            <span class="text-xs uppercase text-slate-500">{{ b.tipe.replace('_', ' ') }}</span>
            <span class="rounded-full px-2 py-0.5 text-xs font-semibold" :class="tampilanStatus(b.status).kelas">{{ tampilanStatus(b.status).teks }}</span>
            <span class="ml-auto text-xs tabular-nums text-slate-600">
              Skor <strong>{{ b.skor }}</strong> / {{ b.skor_maksimal }}
              <span v-if="b.tidak_sinkron" class="ml-1 rounded bg-amber-100 px-1.5 py-0.5 font-semibold text-amber-800">tersimpan: {{ b.skor_tersimpan }}</span>
            </span>
          </div>

          <div class="konten-soal text-sm text-slate-800" dir="auto" v-html="renderMathInHtml(b.konten)"></div>

          <!-- PG & PG kompleks -->
          <ul v-if="b.tipe === 'pg' || b.tipe === 'pg_kompleks'" class="space-y-1.5">
            <li v-for="r in b.rincian" :key="r.label" class="flex items-start gap-2 rounded-lg border p-2 text-sm" :class="barisKelas(r, b.tipe)">
              <span class="w-5 shrink-0 font-bold text-slate-700">{{ r.label }}.</span>
              <div class="konten-soal min-w-0 flex-1" dir="auto" v-html="renderMathInHtml(r.konten)"></div>
              <span v-if="r.dipilih" class="shrink-0 rounded bg-slate-800 px-1.5 py-0.5 text-[11px] font-semibold text-white">Dipilih siswa</span>
              <span v-if="r.kunci" class="shrink-0 rounded bg-emerald-600 px-1.5 py-0.5 text-[11px] font-semibold text-white">Kunci</span>
            </li>
          </ul>

          <!-- Benar / Salah -->
          <ul v-else-if="b.tipe === 'benar_salah'" class="space-y-1.5">
            <li
              v-for="r in b.rincian"
              :key="r.label"
              class="rounded-lg border p-2 text-sm"
              :class="r.benar ? 'border-emerald-300 bg-emerald-50' : 'border-red-300 bg-red-50'"
            >
              <div class="flex items-start gap-2">
                <span class="w-5 shrink-0 font-bold text-slate-700">{{ r.label }}.</span>
                <div class="konten-soal min-w-0 flex-1" dir="auto" v-html="renderMathInHtml(r.konten)"></div>
              </div>
              <p class="mt-1 pl-7 text-xs text-slate-700">
                Jawaban siswa: <strong>{{ labelBenarSalah(r.jawaban as string | null) }}</strong> &middot; Kunci:
                <strong>{{ labelBenarSalah(r.kunci as string | null) }}</strong>
              </p>
            </li>
          </ul>

          <!-- Menjodohkan -->
          <div v-else-if="b.tipe === 'menjodohkan'" class="overflow-x-auto">
            <table class="w-full min-w-[480px] text-left text-sm">
              <thead class="text-xs text-slate-500">
                <tr>
                  <th class="px-2 py-1">Pernyataan</th>
                  <th class="px-2 py-1">Jawaban siswa</th>
                  <th class="px-2 py-1">Kunci</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="r in b.rincian" :key="r.label" :class="r.benar ? 'bg-emerald-50' : 'bg-red-50'">
                  <td class="konten-soal px-2 py-1.5" dir="auto" v-html="renderMathInHtml(r.konten)"></td>
                  <td class="konten-soal px-2 py-1.5" dir="auto" v-html="renderMathInHtml(r.jawaban ?? '<em>Kosong</em>')"></td>
                  <td class="konten-soal px-2 py-1.5" dir="auto" v-html="renderMathInHtml(String(r.kunci ?? ''))"></td>
                </tr>
              </tbody>
            </table>
          </div>

          <!-- Essay -->
          <div v-else-if="b.tipe === 'essay'" class="space-y-2 text-sm">
            <div>
              <p class="text-xs font-semibold text-slate-500">Jawaban siswa</p>
              <p class="whitespace-pre-wrap rounded-lg border border-slate-200 bg-slate-50 p-2" dir="auto">{{ b.jawaban_teks || '(kosong)' }}</p>
            </div>
            <div v-if="b.kunci_teks">
              <p class="text-xs font-semibold text-slate-500">Kunci</p>
              <div class="konten-soal rounded-lg border border-emerald-200 bg-emerald-50 p-2" dir="auto" v-html="renderMathInHtml(teksKayaKeHtml(b.kunci_teks))"></div>
            </div>
            <div v-if="b.rubrik" class="konten-soal text-xs text-slate-500" dir="auto"><span class="font-semibold">Rubrik:</span> <span v-html="renderMathInHtml(teksKayaKeHtml(b.rubrik))"></span></div>
            <p v-if="b.catatan" class="text-xs text-slate-600">Catatan koreksi: {{ b.catatan }}</p>
          </div>
        </div>

        <p v-if="butirTampil.length === 0" class="rounded-xl border border-slate-200 bg-white p-6 text-center text-sm text-slate-500">
          Tidak ada butir yang perlu dicek.
        </p>
      </template>
    </div>
  </StafLayout>
</template>
