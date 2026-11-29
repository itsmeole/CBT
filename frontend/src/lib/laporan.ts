import { apiClient, ApiError } from '@/api/client'
import type { Role } from '@/types/auth'
import { unduhBlob } from './download'

const MIME_XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'

export type JenisLaporan = 'daftar-hadir' | 'daftar-hadir-semua' | 'rekap-nilai' | 'daftar-hadir-ruang'

export const LABEL_LAPORAN: Record<JenisLaporan, string> = {
  'daftar-hadir': 'Daftar Hadir',
  'daftar-hadir-semua': 'Daftar Hadir Semua Ruang',
  'rekap-nilai': 'Rekap Nilai',
  'daftar-hadir-ruang': 'Daftar Hadir dari Pemetaan Ruangan (tanpa jadwal)'
}

/** Diminta per jadwal ujian, per sesi ruang (selaras validasi BE), atau langsung dari pemetaan ruangan. */
export function basisLaporan(jenis: JenisLaporan): 'jadwal' | 'sesi' | 'pemetaan' {
  if (jenis === 'daftar-hadir-ruang') return 'pemetaan'
  return jenis === 'rekap-nilai' || jenis === 'daftar-hadir-semua' ? 'jadwal' : 'sesi'
}

/** Kartu peserta hanya Operator/Superadmin; scope sisanya ditegakkan server (pengawas/guru pengampu). */
export function jenisUntukRole(role: Role | null): JenisLaporan[] {
  if (role === 'operator' || role === 'superadmin') return ['daftar-hadir', 'daftar-hadir-semua', 'rekap-nilai', 'daftar-hadir-ruang']
  if (role === 'guru') return ['daftar-hadir', 'rekap-nilai']
  return []
}

export interface ParameterLaporan {
  jadwal_id?: number
  sesi_ruang_id?: number
  kelas_id?: number
}

/** BE menolak parameter yang tidak relevan (`prohibited`), jadi hanya kirim yang sesuai jenis. */
export function susunBodyLaporan(jenis: JenisLaporan, param: ParameterLaporan): ParameterLaporan {
  const body: ParameterLaporan = {}
  if (basisLaporan(jenis) === 'jadwal') body.jadwal_id = param.jadwal_id
  else body.sesi_ruang_id = param.sesi_ruang_id
  if (param.kelas_id) body.kelas_id = param.kelas_id
  return body
}

export async function ajukanLaporan(jenis: JenisLaporan, param: ParameterLaporan): Promise<number> {
  const res = await apiClient.post(`/laporan-pdf/${jenis}`, susunBodyLaporan(jenis, param))
  return res.data.data.id as number
}

export interface OpsiTunggu {
  intervalMs?: number
  maksPercobaan?: number
  onPercobaan?: (ke: number) => void
}

/**
 * Pantau job dokumen sampai selesai lalu kembalikan Blob (Excel).
 * BE: 202 = masih diproses, 409 = gagal, 200 = file xlsx.
 */
export async function tungguLaporan(id: number, opsi: OpsiTunggu = {}): Promise<Blob> {
  const { intervalMs = 1500, maksPercobaan = 80, onPercobaan } = opsi
  for (let ke = 1; ke <= maksPercobaan; ke++) {
    onPercobaan?.(ke)
    const res = await apiClient.get(`/laporan-pdf/${id}`, {
      responseType: 'blob',
      validateStatus: (s) => s === 200 || s === 202 || s === 409
    })
    if (res.status === 200) return new Blob([res.data], { type: MIME_XLSX })
    if (res.status === 409) throw new ApiError('REPORT_FAILED', 'Pembuatan dokumen gagal. Coba ajukan ulang.', 409)
    await new Promise((resolve) => setTimeout(resolve, intervalMs))
  }
  throw new ApiError('REPORT_TIMEOUT', 'Dokumen belum selesai dibuat. Pastikan worker antrean `reports` berjalan.', null)
}

export interface ParameterDaftarHadirRuang {
  tahun_ajaran_id: number
  ruang_id?: number
  judul?: string
  tanggal?: string
}

/** Daftar hadir per ruang dari pemetaan ruangan: Excel langsung dibuat server, tanpa jadwal/sesi. */
export function susunParamDaftarHadirRuang(param: ParameterDaftarHadirRuang): ParameterDaftarHadirRuang {
  const hasil: ParameterDaftarHadirRuang = { tahun_ajaran_id: param.tahun_ajaran_id }
  if (param.ruang_id) hasil.ruang_id = param.ruang_id
  if (param.judul?.trim()) hasil.judul = param.judul.trim()
  if (param.tanggal) hasil.tanggal = param.tanggal
  return hasil
}

export async function cetakDaftarHadirRuang(param: ParameterDaftarHadirRuang): Promise<void> {
  const res = await apiClient.get('/pemetaan-ruang/daftar-hadir', {
    params: susunParamDaftarHadirRuang(param),
    responseType: 'blob'
  })
  unduhBlob(new Blob([res.data], { type: MIME_XLSX }), 'daftar-hadir-ruang.xlsx')
}

export async function cetakLaporan(jenis: JenisLaporan, param: ParameterLaporan, opsi?: OpsiTunggu): Promise<void> {
  const id = await ajukanLaporan(jenis, param)
  const blob = await tungguLaporan(id, opsi)
  unduhBlob(blob, `${jenis}.xlsx`)
}
