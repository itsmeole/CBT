import { apiClient, ApiError } from '@/api/client'
import {
  ambilJawabanBerkey,
  ambilLockBerkey,
  antrekanLock,
  hapusJawaban,
  hapusLock
} from './offlineQueue'
import { susunItemAutosave, type PemicuLock } from './ujianKontrak'

export type HasilSinkron = 'ok' | 'offline' | 'terkunci' | 'selesai' | 'ditolak'

/** Fetch keepalive agar permintaan tetap terkirim saat halaman disembunyikan/ditutup (FR-FE-51). */
const KEEPALIVE = { adapter: 'fetch', fetchOptions: { keepalive: true } } as const

/**
 * Kirim sinyal lock seketika; bila gagal karena offline, simpan ke antrean agar dikirim lebih dulu (FR-FE-52).
 * Mengembalikan true bila server sudah mengetahui kunci (atau tidak ada ujian yang perlu dikunci), false bila
 * belum terkirim sehingga pemanggil harus mencoba lagi dan tetap mengunci layar siswa.
 */
export async function kirimLock(pemicu: PemicuLock): Promise<boolean> {
  try {
    await apiClient.post('/ujian/lock', { pemicu }, KEEPALIVE)
    return true
  } catch (error) {
    if (error instanceof ApiError) {
      if (error.isNetworkError) {
        await antrekanLock({ pemicu, waktuMs: Date.now() })
        return false
      }
      // Penolakan 4xx (mis. ujian sudah selesai): tidak ada yang bisa dikunci, berhenti mencoba.
      return error.status !== null && error.status < 500
    }
    return false
  }
}

function klasifikasi(error: unknown): HasilSinkron | 'permanen' {
  if (error instanceof ApiError) {
    if (error.code === 'SESSION_LOCKED') return 'terkunci'
    if (error.code === 'ALREADY_SUBMITTED' || error.code === 'TIME_UP') return 'selesai'
    // Gangguan sementara (jaringan, server, batas laju) atau sesi login terputus (mis. reset login):
    // jawaban dipertahankan dan dikirim ulang.
    if (error.isNetworkError || [401, 408, 429].includes(error.status ?? 0) || (error.status ?? 0) >= 500) return 'offline'
  }
  return 'permanen'
}

let giliran: Promise<unknown> = Promise.resolve()
let pesertaAktif: number | null = null

/** Peserta yang sedang mengerjakan; antrean milik peserta lain tidak ikut dikirim. */
export function setPesertaAktif(pesertaId: number | null): void {
  pesertaAktif = pesertaId
}

/** Jawaban yang masih menunggu dikirim untuk peserta aktif, dari yang terlama. */
export async function antreanPesertaAktif() {
  const semua = await ambilJawabanBerkey()
  return semua
    .filter((j) => pesertaAktif === null || j.item.pesertaId === undefined || j.item.pesertaId === pesertaAktif)
    .sort((a, b) => a.item.clientSeq - b.item.clientSeq)
}

/**
 * Kosongkan antrean: event lock lebih dulu, baru jawaban. Jawaban dihapus hanya setelah server
 * mengonfirmasi tersimpan atau menyatakan ujian sudah selesai; penolakan lain dilaporkan sebagai 'ditolak'.
 *
 * Pengiriman berjalan bergiliran: pemanggil yang datang saat pengiriman lain berlangsung menunggu gilirannya,
 * sehingga hasil 'ok' berarti antrean pada saat dipanggil benar-benar sudah terkirim (penting sebelum submit).
 */
export function kosongkanAntrean(): Promise<HasilSinkron> {
  const hasil = giliran.then(kirimAntrean)
  giliran = hasil.catch(() => {})
  return hasil
}

async function kirimAntrean(): Promise<HasilSinkron> {
  const locks = await ambilLockBerkey()
  if (locks.length > 0) {
    try {
      await apiClient.post('/ujian/lock', { pemicu: locks[0].item.pemicu }, KEEPALIVE)
      await hapusLock(locks.map((l) => l.key))
    } catch (error) {
      const hasil = klasifikasi(error)
      if (hasil === 'offline') return 'offline'
      await hapusLock(locks.map((l) => l.key))
      if (hasil === 'selesai') return 'selesai'
    }
  }

  const jawaban = await antreanPesertaAktif()
  if (jawaban.length === 0) return 'ok'

  try {
    await apiClient.put('/ujian/jawaban', { items: susunItemAutosave(jawaban.map((j) => j.item)) })
    await hapusJawaban(jawaban.map((j) => j.key))
    return 'ok'
  } catch (error) {
    const hasil = klasifikasi(error)
    if (hasil === 'offline') return 'offline'
    // Saat terkunci jawaban dipertahankan agar terkirim setelah pengawas membuka kunci.
    if (hasil === 'terkunci') return 'terkunci'
    // Penolakan lain: jawaban TIDAK dibuang dan tidak boleh dilaporkan tersimpan.
    if (hasil !== 'selesai') return 'ditolak'
    await hapusJawaban(jawaban.map((j) => j.key))
    return 'selesai'
  }
}
