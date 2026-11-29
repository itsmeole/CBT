import { acakPenempatan, type PetaPenempatan, type RuangKapasitas } from './penempatan'

/** Pemetaan tetap: id siswa -> id ruang (siswa tanpa entri belum dipetakan). */
export type PetaRuang = PetaPenempatan

export interface SiswaRingkas {
  id: number
  kelas_id: number
}

/** Jumlah siswa di tiap ruang. */
export function hitungTerisi(peta: PetaRuang): Record<number, number> {
  const hasil: Record<number, number> = {}
  for (const ruangId of Object.values(peta)) hasil[ruangId] = (hasil[ruangId] ?? 0) + 1
  return hasil
}

/** Jumlah siswa per kelas di satu ruang, untuk ringkasan pada kartu ruang. */
export function ringkasKelasDiRuang(peta: PetaRuang, siswa: readonly SiswaRingkas[], ruangId: number): Record<number, number> {
  const hasil: Record<number, number> = {}
  for (const s of siswa) {
    if (peta[s.id] === ruangId) hasil[s.kelas_id] = (hasil[s.kelas_id] ?? 0) + 1
  }
  return hasil
}

export interface HasilAcakPemetaan {
  /** Pemetaan baru untuk siswa yang diacak (belum digabung dengan yang sudah ada). */
  peta: PetaRuang
  error?: string
}

/**
 * Acak siswa dari kelas terpilih ke ruang terpilih sebatas kursi yang masih kosong.
 * `timpa`: pemetaan siswa kelas terpilih diabaikan (dianggap kosong) sehingga seluruh kelas diacak ulang.
 * Tanpa `timpa`, hanya siswa yang belum punya ruang yang diacak.
 */
export function acakPemetaan(
  siswa: readonly SiswaRingkas[],
  kelasIds: readonly number[],
  ruang: readonly RuangKapasitas[],
  petaSekarang: PetaRuang,
  timpa: boolean,
  rng: () => number = Math.random
): HasilAcakPemetaan {
  const kelas = new Set(kelasIds)
  const sasaran = siswa.filter((s) => kelas.has(s.kelas_id) && (timpa || petaSekarang[s.id] === undefined))
  const diacak = new Set(sasaran.map((s) => s.id))

  // Kursi terpakai oleh siswa yang tidak ikut diacak.
  const terisi: Record<number, number> = {}
  for (const [siswaId, ruangId] of Object.entries(petaSekarang)) {
    if (!diacak.has(Number(siswaId))) terisi[ruangId] = (terisi[ruangId] ?? 0) + 1
  }
  const sisa = ruang.map((r) => ({ ...r, kapasitas: Math.max(0, r.kapasitas - (terisi[r.id] ?? 0)) }))

  if (sasaran.length === 0) return { peta: {}, error: 'Tidak ada siswa yang perlu diacak pada kelas terpilih.' }
  return acakPenempatan(
    sasaran.map((s) => s.id),
    sisa,
    rng
  )
}

/** Ruang tempat siswa lain berada (untuk keterangan saat siswa tidak bisa dipilih di ruang ini). */
export function ruangLain(peta: PetaRuang, siswaId: number, ruangIniId: number): number | null {
  const ruangId = peta[siswaId]
  return ruangId !== undefined && ruangId !== ruangIniId ? ruangId : null
}

export interface HasilRentang {
  nomor: number[]
  error?: string
}

/**
 * Urai rentang nomor absen, mis. "1-12, 15, 20-25", menjadi daftar nomor unik terurut.
 * Pemisah boleh koma, titik koma, atau spasi; rentang ditulis dengan tanda strip.
 */
export function uraiRentang(teks: string, maks: number): HasilRentang {
  const bagian = teks
    .replace(/[–—]/g, '-')
    .split(/[,;\s]+/)
    .filter((b) => b !== '')
  if (bagian.length === 0) return { nomor: [], error: 'Isi rentang nomor absen, contoh: 1-12 atau 1-10, 15.' }
  if (maks <= 0) return { nomor: [], error: 'Belum ada siswa pada kelas ini.' }

  const hasil = new Set<number>()
  for (const b of bagian) {
    const cocok = /^(\d+)(?:-(\d+))?$/.exec(b)
    if (!cocok) return { nomor: [], error: `Format "${b}" tidak dikenali. Gunakan angka atau rentang seperti 1-12.` }
    const awal = Number(cocok[1])
    const akhir = cocok[2] === undefined ? awal : Number(cocok[2])
    if (awal > akhir) return { nomor: [], error: `Rentang "${b}" terbalik: angka awal harus lebih kecil.` }
    if (awal < 1 || akhir > maks) return { nomor: [], error: `Nomor absen harus antara 1 dan ${maks}.` }
    for (let n = awal; n <= akhir; n++) hasil.add(n)
  }
  return { nomor: [...hasil].sort((a, b) => a - b) }
}
