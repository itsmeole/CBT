import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

const { get, post } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))

vi.mock('@/api/client', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/api/client')>()
  return { ...actual, apiClient: { get, post, delete: vi.fn() } }
})

import PemetaanRuangan from './PemetaanRuangan.vue'

const siswa = (id: number, nama: string, kelasId = 1) => ({ id, nis: String(2000 + id), kelas_id: kelasId, user: { name: nama } })

function mockData(pemetaan: { siswa_id: number; ruang_id: number }[] = []) {
  get.mockImplementation((url: string) => {
    if (url === '/tahun-ajaran') return Promise.resolve({ data: { data: [{ id: 1, nama: '2026/2027', semester: 1, aktif: true }] } })
    if (url === '/kelas') return Promise.resolve({ data: { data: [{ id: 1, nama: '7A', tahun_ajaran_id: 1 }] } })
    if (url === '/siswa') {
      return Promise.resolve({ data: { data: [siswa(1, 'Ani'), siswa(2, 'Budi'), siswa(3, 'Citra'), siswa(4, 'Dedi'), siswa(5, 'Eka')] } })
    }
    if (url === '/ruang') return Promise.resolve({ data: { data: [{ id: 10, kode: 'R-1', nama: 'Lab 1', kapasitas: 4 }, { id: 11, nama: 'Lab 2', kapasitas: 4 }] } })
    if (url === '/pemetaan-ruang') return Promise.resolve({ data: { data: pemetaan } })
    return Promise.reject(new Error(`URL tak terduga: ${url}`))
  })
}

const tombol = (wrapper: ReturnType<typeof mount>, teks: string) => wrapper.findAll('button').find((b) => b.text().trim() === teks)!

describe('PemetaanRuangan', () => {
  beforeEach(() => {
    get.mockReset()
    post.mockReset().mockResolvedValue({ data: {} })
  })

  it('mencentang siswa lewat rentang nomor absen dan melewati siswa yang sudah di ruang lain', async () => {
    mockData([{ siswa_id: 3, ruang_id: 11 }])
    const wrapper = mount(PemetaanRuangan)
    await flushPromises()

    await wrapper.findAll('button').find((b) => b.text().includes('Lab 1'))!.trigger('click')
    await wrapper.find('#rentang-absen').setValue('1-4')
    await tombol(wrapper, 'Centang').trigger('click')

    expect(wrapper.text()).toContain('Terpilih 3 / 4 kursi')
    expect(wrapper.text()).toContain('3 siswa dicentang; 1 dilewati karena sudah di ruang lain')

    await tombol(wrapper, 'Simpan').trigger('click')
    await flushPromises()
    const body = post.mock.calls[0][1]
    expect(body.pemetaan).toEqual([{ ruang_id: 10, siswa_ids: [1, 2, 4] }])
    wrapper.unmount()
  })

  it('melepas centang dengan rentang dan menolak rentang di luar jumlah siswa', async () => {
    mockData([{ siswa_id: 1, ruang_id: 10 }, { siswa_id: 2, ruang_id: 10 }])
    const wrapper = mount(PemetaanRuangan)
    await flushPromises()

    await wrapper.findAll('button').find((b) => b.text().includes('Lab 1'))!.trigger('click')
    expect(wrapper.text()).toContain('Terpilih 2 / 4 kursi')

    await wrapper.find('#rentang-absen').setValue('1-2')
    await tombol(wrapper, 'Lepas centang').trigger('click')
    expect(wrapper.text()).toContain('Terpilih 0 / 4 kursi')

    await wrapper.find('#rentang-absen').setValue('1-9')
    await tombol(wrapper, 'Centang').trigger('click')
    expect(wrapper.text()).toContain('Nomor absen harus antara 1 dan 5')
    expect(wrapper.text()).toContain('Terpilih 0 / 4 kursi')
    wrapper.unmount()
  })

  it('tidak bisa disimpan bila rentang melebihi kapasitas ruang', async () => {
    mockData()
    const wrapper = mount(PemetaanRuangan)
    await flushPromises()

    await wrapper.findAll('button').find((b) => b.text().includes('Lab 1'))!.trigger('click')
    await wrapper.find('#rentang-absen').setValue('1-5')
    await tombol(wrapper, 'Centang').trigger('click')

    expect(wrapper.text()).toContain('melebihi kapasitas')
    expect(tombol(wrapper, 'Simpan').attributes('disabled')).toBeDefined()
    wrapper.unmount()
  })
})
