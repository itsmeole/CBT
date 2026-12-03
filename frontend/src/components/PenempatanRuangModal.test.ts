import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

const { get, post, del } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), del: vi.fn() }))

vi.mock('@/api/client', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/api/client')>()
  return { ...actual, apiClient: { get, post, delete: del } }
})

import PenempatanRuangModal from './PenempatanRuangModal.vue'
import PengawasSesiModal from './PengawasSesiModal.vue'

const jadwal = { id: 9, nama: 'UTS IPA', tanggal: '2026-11-10', tahun_ajaran_id: 1 }

const siswa = (id: number, kelasId: number, nama: string) => ({
  id,
  nis: String(1000 + id),
  kelas_id: kelasId,
  kelas: { nama: kelasId === 1 ? '7A' : '7B' },
  user: { name: nama }
})

function mockData(sesiAda: unknown[] = [], pemetaan: { siswa_id: number; ruang_id: number }[] | null = null) {
  const petaDefault = [
    { siswa_id: 1, ruang_id: 10 },
    { siswa_id: 2, ruang_id: 10 },
    { siswa_id: 3, ruang_id: 11 },
    { siswa_id: 4, ruang_id: 11 },
    { siswa_id: 5, ruang_id: 10 },
    { siswa_id: 6, ruang_id: 11 }
  ]
  get.mockImplementation((url: string) => {
    if (url === '/kelas') {
      return Promise.resolve({ data: { data: [{ id: 1, nama: '7A', tahun_ajaran_id: 1 }, { id: 2, nama: '7B', tahun_ajaran_id: 1 }, { id: 3, nama: '9Z', tahun_ajaran_id: 2 }] } })
    }
    if (url === '/siswa') {
      return Promise.resolve({
        data: { data: [siswa(1, 1, 'Ani'), siswa(2, 1, 'Budi'), siswa(3, 1, 'Citra'), siswa(4, 1, 'Dedi'), siswa(5, 2, 'Eka'), siswa(6, 2, 'Fani')] }
      })
    }
    if (url === '/ruang') {
      return Promise.resolve({ data: { data: [{ id: 10, kode: 'R-1', nama: 'R1', kapasitas: 4 }, { id: 11, nama: 'R2', kapasitas: 4 }] } })
    }
    if (url === '/pemetaan-ruang') return Promise.resolve({ data: { data: pemetaan ?? petaDefault } })
    if (url === '/jadwal/9/penempatan') return Promise.resolve({ data: { data: { sesi: sesiAda } } })
    return Promise.reject(new Error(`URL tak terduga: ${url}`))
  })
}

const centang = async (wrapper: ReturnType<typeof mount>, label: string) => {
  const kotak = wrapper.findAll('label').find((l) => l.text().startsWith(label))!
  await kotak.find('input[type="checkbox"]').setValue(true)
}
const tombol = (wrapper: ReturnType<typeof mount>, teks: string) => wrapper.findAll('button').find((b) => b.text().includes(teks))!

describe('PenempatanRuangModal', () => {
  beforeEach(() => {
    get.mockReset()
    post.mockReset().mockResolvedValue({ data: {} })
    del.mockReset().mockResolvedValue({ data: {} })
  })

  it('hanya menawarkan kelas pada tahun ajaran jadwal', async () => {
    mockData()
    const wrapper = mount(PenempatanRuangModal, { props: { jadwal } })
    await flushPromises()
    const teks = wrapper.text()
    expect(teks).toContain('7A')
    expect(teks).toContain('7B')
    expect(teks).not.toContain('9Z')
    wrapper.unmount()
  })

  it('menempatkan peserta sesuai pemetaan ruangan tanpa memilih ruang lagi', async () => {
    mockData()
    const wrapper = mount(PenempatanRuangModal, { props: { jadwal } })
    await flushPromises()
    expect(tombol(wrapper, 'Simpan Penempatan').attributes('disabled')).toBeDefined()

    await centang(wrapper, '7A')
    await centang(wrapper, '7B')
    expect(wrapper.text()).toContain('R-1 · R1: 3/4')
    expect(wrapper.text()).toContain('R2: 3/4')
    expect(tombol(wrapper, 'Simpan Penempatan').attributes('disabled')).toBeUndefined()

    await tombol(wrapper, 'Simpan Penempatan').trigger('click')
    await flushPromises()

    const [url, body] = post.mock.calls[0]
    expect(url).toBe('/jadwal/9/penempatan')
    expect(body).toMatchObject({ sesi_ke: 1, jam_mulai: '08:00', jam_akhir: '09:30' })
    const peta = Object.fromEntries(body.penempatan.flatMap((b: { ruang_id: number; siswa_ids: number[] }) => b.siswa_ids.map((id) => [id, b.ruang_id])))
    expect(peta).toEqual({ 1: 10, 2: 10, 5: 10, 3: 11, 4: 11, 6: 11 })
    expect(wrapper.emitted('saved')).toBeTruthy()
    wrapper.unmount()
  })

  it('memblokir penyimpanan bila ada siswa yang belum dipetakan dan menawarkan jalan ke pemetaan', async () => {
    mockData([], [{ siswa_id: 1, ruang_id: 10 }])
    const wrapper = mount(PenempatanRuangModal, { props: { jadwal } })
    await flushPromises()
    await centang(wrapper, '7A')

    expect(wrapper.find('[role="alert"]').text()).toContain('3 siswa belum dipetakan ke ruang')
    expect(tombol(wrapper, 'Simpan Penempatan').attributes('disabled')).toBeDefined()
    await tombol(wrapper, 'Buka Pemetaan Ruangan').trigger('click')
    expect(wrapper.emitted('ke-pemetaan')).toBeTruthy()
    expect(post).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('siswa yang sudah ditempatkan tidak dihitung lagi dan reset memanggil endpoint', async () => {
    mockData([{ id: 1, sesi_ke: 1, peserta: [{ siswa_id: 1 }, { siswa_id: 2 }] }])
    const wrapper = mount(PenempatanRuangModal, { props: { jadwal } })
    await flushPromises()
    expect(wrapper.text()).toContain('sudah memiliki 1 sesi ruang')
    await centang(wrapper, '7A')
    expect(wrapper.text()).toContain('(2 siswa)')

    await tombol(wrapper, 'Reset Penempatan').trigger('click')
    await tombol(wrapper, 'Ya, reset').trigger('click')
    await flushPromises()
    expect(del).toHaveBeenCalledWith('/jadwal/9/penempatan')
    wrapper.unmount()
  })

  it('menawarkan penambahan siswa baru ke sesi yang sudah ada tanpa reset', async () => {
    // Siswa 1 dan 2 sudah jadi peserta; siswa 3 dan 4 (kelas sama) baru ditambahkan belakangan.
    mockData([{ id: 1, sesi_ke: 1, peserta: [{ siswa_id: 1 }, { siswa_id: 2 }] }])
    post.mockResolvedValue({ data: { data: { ditambahkan: 2, dilewati: [{ nama: 'Eka', alasan: 'R1 sudah penuh' }] } } })
    const wrapper = mount(PenempatanRuangModal, { props: { jadwal } })
    await flushPromises()

    expect(wrapper.text()).toContain('2 siswa baru')
    await wrapper.find('#btn-tambah-siswa-baru').trigger('click')
    await flushPromises()

    expect(post).toHaveBeenCalledWith('/jadwal/9/penempatan/sinkron')
    expect(del).not.toHaveBeenCalled()
    expect(wrapper.text()).toContain('2 siswa ditambahkan ke sesi yang sudah ada')
    expect(wrapper.text()).toContain('Eka (R1 sudah penuh)')
    wrapper.unmount()
  })

  it('tidak menampilkan penawaran siswa baru bila semua siswa kelas itu sudah menjadi peserta', async () => {
    mockData([{ id: 1, sesi_ke: 1, peserta: [{ siswa_id: 1 }, { siswa_id: 2 }, { siswa_id: 3 }, { siswa_id: 4 }, { siswa_id: 5 }, { siswa_id: 6 }] }])
    const wrapper = mount(PenempatanRuangModal, { props: { jadwal } })
    await flushPromises()
    expect(wrapper.find('#btn-tambah-siswa-baru').exists()).toBe(false)
    wrapper.unmount()
  })

  it('menampilkan pesan error dari server saat menyimpan', async () => {
    mockData()
    post.mockRejectedValue(new Error('Ruang R1 sudah dipakai ujian lain pada jam yang bertabrakan.'))
    const wrapper = mount(PenempatanRuangModal, { props: { jadwal } })
    await flushPromises()
    await centang(wrapper, '7A')
    await tombol(wrapper, 'Simpan Penempatan').trigger('click')
    await flushPromises()
    expect(wrapper.find('[role="alert"]').text()).toContain('sudah dipakai ujian lain')
    expect(wrapper.emitted('saved')).toBeFalsy()
    wrapper.unmount()
  })

  it('pilih semua pada kelas mencentang semuanya, klik lagi mengosongkan', async () => {
    mockData()
    const wrapper = mount(PenempatanRuangModal, { props: { jadwal } })
    await flushPromises()

    const semuaKelas = wrapper.find('input[aria-label="Pilih semua kelas"]')
    await semuaKelas.setValue(true)
    const centangKelas = wrapper.findAll('section[aria-label="Pilih kelas"] input[type="checkbox"]').filter((i) => i.attributes('aria-label') === undefined)
    expect(centangKelas).toHaveLength(2) // hanya kelas pada tahun ajaran jadwal
    expect(centangKelas.every((i) => (i.element as HTMLInputElement).checked)).toBe(true)

    await semuaKelas.setValue(false)
    expect(centangKelas.every((i) => !(i.element as HTMLInputElement).checked)).toBe(true)
    wrapper.unmount()
  })
})

describe('PengawasSesiModal', () => {
  const sesi = { id: 5, ruang: 'R1', sesi_ke: 1, jam_mulai: '08:00', jam_akhir: '09:30', pengawas_ids: [1] }

  beforeEach(() => {
    get.mockReset().mockResolvedValue({ data: { data: [{ id: 1, user: { name: 'Bu Ani' } }, { id: 2, user: { name: 'Pak Budi' } }] } })
    post.mockReset().mockResolvedValue({ data: {} })
  })

  it('menyimpan daftar pengawas terpilih per sesi', async () => {
    const wrapper = mount(PengawasSesiModal, { props: { sesi, judul: 'UTS IPA - IPA' } })
    await flushPromises()
    const budi = wrapper.findAll('label').find((l) => l.text().includes('Pak Budi'))!
    await budi.find('input').setValue(true)
    await wrapper.findAll('button').find((b) => b.text().includes('Simpan Pengawas'))!.trigger('click')
    await flushPromises()

    expect(post).toHaveBeenCalledWith('/sesi-ruang/5/pengawas', { guru_ids: [1, 2] })
    expect(wrapper.emitted('saved')).toBeTruthy()
    wrapper.unmount()
  })

  it('menyampaikan pesan server (jumlah sesi mapel yang ikut) saat tersimpan dan menjelaskan berlaku untuk semua mapel di ruang', async () => {
    post.mockResolvedValue({ data: { message: 'Pengawas berhasil diplot ke 3 sesi mapel di ruang ini.' } })
    const wrapper = mount(PengawasSesiModal, { props: { sesi, judul: 'UTS IPA - IPA' } })
    await flushPromises()
    expect(wrapper.text()).toContain('Cukup diisi sekali')
    await wrapper.findAll('button').find((b) => b.text().includes('Simpan Pengawas'))!.trigger('click')
    await flushPromises()
    expect(wrapper.emitted('saved')![0]).toEqual(['Pengawas berhasil diplot ke 3 sesi mapel di ruang ini.'])
    wrapper.unmount()
  })

  it('menampilkan bentrok pengawas dari server tanpa menutup modal', async () => {
    post.mockRejectedValue(new Error('Pengawas Bu Ani sudah bertugas di R2 (Matematika, 09:00-10:30) pada waktu yang bertabrakan.'))
    const wrapper = mount(PengawasSesiModal, { props: { sesi, judul: 'UTS IPA - IPA' } })
    await flushPromises()
    await wrapper.findAll('button').find((b) => b.text().includes('Simpan Pengawas'))!.trigger('click')
    await flushPromises()
    expect(wrapper.find('[role="alert"]').text()).toContain('bertabrakan')
    expect(wrapper.emitted('saved')).toBeFalsy()
    wrapper.unmount()
  })
})
