import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

const { get, post, put } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn() }))

vi.mock('@/api/client', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/api/client')>()
  return { ...actual, apiClient: { get, post, put, delete: vi.fn() } }
})

import PratinjauSoalView from './PratinjauSoalView.vue'

const soal = [
  { nomor: 1, soal_id: 1, tipe: 'pg', konten: '<p>Soal satu</p>', opsi: [{ id: 1, konten: 'Opsi A' }, { id: 2, konten: 'Opsi B' }] },
  { nomor: 2, soal_id: 2, tipe: 'essay', konten: '<p>Soal dua</p>', opsi: [] }
]

describe('Pratinjau soal', () => {
  beforeEach(() => {
    get.mockReset().mockImplementation((url: string) => {
      if (url === '/pratinjau/mapel') return Promise.resolve({ data: { data: [{ id: 7, kode: 'MTK', nama: 'Matematika', jumlah_soal: 2 }] } })
      return Promise.resolve({ data: { data: soal } })
    })
    post.mockReset()
    put.mockReset()
  })

  it('memuat soal mapel pertama dalam tampilan siswa dan bisa berpindah nomor tanpa menyimpan apa pun', async () => {
    const wrapper = mount(PratinjauSoalView)
    await flushPromises()

    expect(get).toHaveBeenCalledWith('/pratinjau/soal', { params: { mapel_id: 7 } })
    expect(wrapper.text()).toContain('Soal satu')
    expect(wrapper.text()).toContain('Opsi B')

    await wrapper.findAll('div.cursor-pointer')[1]!.trigger('click')
    const buttons = wrapper.findAll('footer button')
    await buttons[1]!.trigger('click')
    expect(wrapper.text()).toContain('Soal dua')
    expect(wrapper.find('textarea').exists()).toBe(true)

    expect(post).not.toHaveBeenCalled()
    expect(put).not.toHaveBeenCalled()
  })
})
