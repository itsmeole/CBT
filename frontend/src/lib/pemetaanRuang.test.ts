import { describe, expect, it } from 'vitest'
import { uraiRentang, acakPemetaan, hitungTerisi, ringkasKelasDiRuang, ruangLain } from './pemetaanRuang'

const siswa = [
  { id: 1, kelas_id: 10 },
  { id: 2, kelas_id: 10 },
  { id: 3, kelas_id: 10 },
  { id: 4, kelas_id: 20 }
]

describe('pemetaanRuang', () => {
  it('menghitung isi ruang dan ringkasan per kelas', () => {
    const peta = { 1: 100, 2: 100, 4: 200 }
    expect(hitungTerisi(peta)).toEqual({ 100: 2, 200: 1 })
    expect(ringkasKelasDiRuang(peta, siswa, 100)).toEqual({ 10: 2 })
  })

  it('mengacak hanya siswa yang belum punya ruang dan menghormati sisa kursi', () => {
    const peta = { 1: 100 }
    const ruang = [
      { id: 100, kapasitas: 2 },
      { id: 200, kapasitas: 5 }
    ]
    const hasil = acakPemetaan(siswa, [10], ruang, peta, false, () => 0.5)
    expect(hasil.error).toBeUndefined()
    expect(Object.keys(hasil.peta).map(Number).sort()).toEqual([2, 3])
    expect(Object.values(hasil.peta).filter((r) => r === 100).length).toBeLessThanOrEqual(1)
  })

  it('mode timpa mengacak ulang seluruh kelas terpilih tanpa menyentuh kelas lain', () => {
    const peta = { 1: 100, 2: 100, 3: 100, 4: 100 }
    const ruang = [
      { id: 100, kapasitas: 4 },
      { id: 200, kapasitas: 4 }
    ]
    const hasil = acakPemetaan(siswa, [10], ruang, peta, true, () => 0.1)
    expect(Object.keys(hasil.peta).map(Number).sort()).toEqual([1, 2, 3])
  })

  it('melaporkan kekurangan kursi dan tidak ada siswa untuk diacak', () => {
    const penuh = acakPemetaan(siswa, [10], [{ id: 100, kapasitas: 1 }], {}, false)
    expect(penuh.error).toContain('kurang')
    const kosong = acakPemetaan(siswa, [10], [{ id: 100, kapasitas: 9 }], { 1: 100, 2: 100, 3: 100 }, false)
    expect(kosong.error).toContain('Tidak ada siswa')
  })

  it('mengenali siswa yang sudah berada di ruang lain', () => {
    expect(ruangLain({ 1: 200 }, 1, 100)).toBe(200)
    expect(ruangLain({ 1: 100 }, 1, 100)).toBeNull()
    expect(ruangLain({}, 1, 100)).toBeNull()
  })

  it('menguraikan rentang nomor absen', () => {
    expect(uraiRentang('1-3, 5', 10).nomor).toEqual([1, 2, 3, 5])
    expect(uraiRentang('3-1', 10).error).toContain('terbalik')
    expect(uraiRentang('2 4;6–7', 10).nomor).toEqual([2, 4, 6, 7])
    expect(uraiRentang('1-11', 10).error).toContain('antara 1 dan 10')
    expect(uraiRentang('0', 10).error).toContain('antara 1 dan 10')
    expect(uraiRentang('a-b', 10).error).toContain('tidak dikenali')
    expect(uraiRentang('  ', 10).error).toContain('Isi rentang')
    expect(uraiRentang('1', 0).error).toContain('Belum ada siswa')
    expect(uraiRentang('2-3, 3', 10).nomor).toEqual([2, 3])
  })
})
