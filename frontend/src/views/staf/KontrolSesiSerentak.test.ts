import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'

const { get, post } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))

vi.mock('@/api/client', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/api/client')>()
  return { ...actual, apiClient: { get, post } }
})
vi.mock('vue-router', () => ({ useRouter: () => ({ replace: vi.fn() }) }))
vi.mock('@/components/StafLayout.vue', async () => {
  const { defineComponent, h } = await import('vue')
  return { default: defineComponent({ render() { return h('div', this.$slots.default?.()) } }) }
})

import { useAuthStore } from '@/stores/auth'
import KontrolSesiOperatorView from './KontrolSesiOperatorView.vue'

const kesiapan = {
  jadwal: 'PAS Ganjil',
  total_siap: 3,
  ruang: [
    { sesi_id: 11, ruang: 'Ruang 01', sesi_ke: 1, total: 32, siap: 2, perlu_verifikasi: 1, belum_masuk: 29, sedang_mengerjakan: 0 },
    { sesi_id: 12, ruang: 'Ruang 02', sesi_ke: 1, total: 32, siap: 1, perlu_verifikasi: 0, belum_masuk: 31, sedang_mengerjakan: 0 }
  ]
}

describe('Mulai ujian serentak (operator)', () => {
  beforeEach(() => {
    get.mockReset().mockImplementation((url: string) => {
      if (url === '/jadwal') {
        return Promise.resolve({
          data: {
            data: [{ id: 5, nama: 'PAS Ganjil', tanggal: '2026-12-01', sesi_ruang: [{ id: 11, ruang: { nama: 'Ruang 01' }, sesi_ke: 1 }, { id: 12, ruang: { nama: 'Ruang 02' }, sesi_ke: 1 }] }]
          }
        })
      }
      if (url === '/sesi-ruang/11/peserta') {
        return Promise.resolve({ data: { data: { ruang: { nama: 'Ruang 01' }, jadwal_ujian: { nama: 'PAS Ganjil' }, sesi_ke: 1, peserta_ujian: [] } } })
      }
      if (url === '/jadwal/5/kesiapan-serentak') return Promise.resolve({ data: { data: kesiapan } })
      return Promise.reject(new Error(`URL tak terduga: ${url}`))
    })
    post.mockReset().mockResolvedValue({ data: { message: 'Ujian dimulai serentak untuk 3 peserta di 2 ruang.' } })
  })

  function pasang() {
    const pinia = createPinia()
    setActivePinia(pinia)
    useAuthStore().setUser({ id: 1, username: 'o', nama: 'Operator', role: 'operator' })
    return mount(KontrolSesiOperatorView, { global: { plugins: [pinia] } })
  }

  it('menampilkan kesiapan semua ruang lalu memulai seluruh ruang pada jadwal dengan satu permintaan', async () => {
    const wrapper = pasang()
    await flushPromises()

    await wrapper.find('#btn-mulai-serentak').trigger('click')
    await flushPromises()
    expect(get).toHaveBeenCalledWith('/jadwal/5/kesiapan-serentak')
    const teks = wrapper.text()
    expect(teks).toContain('Ruang 01')
    expect(teks).toContain('Ruang 02')
    expect(teks).toContain('Total siap dimulai')

    await wrapper.find('#btn-konfirmasi-serentak').trigger('click')
    await flushPromises()
    expect(post).toHaveBeenCalledTimes(1)
    expect(post).toHaveBeenCalledWith('/jadwal/5/mulai-serentak')
    expect(wrapper.text()).toContain('dimulai serentak untuk 3 peserta di 2 ruang')
    wrapper.unmount()
  })

  it('mereset login siswa di semua ruang pada jadwal dengan satu permintaan setelah konfirmasi', async () => {
    post.mockResolvedValue({ data: { message: 'Login 64 siswa berhasil direset.' } })
    const wrapper = pasang()
    await flushPromises()

    await wrapper.find('#btn-reset-serentak').trigger('click')
    expect(wrapper.text()).toContain('SEMUA ruang')
    expect(post).not.toHaveBeenCalled()

    await wrapper.findAll('button').find((b) => b.text().includes('Ya, Reset Serentak'))!.trigger('click')
    await flushPromises()
    expect(post).toHaveBeenCalledTimes(1)
    expect(post).toHaveBeenCalledWith('/jadwal/5/reset-login-serentak')
    expect(wrapper.text()).toContain('Login 64 siswa berhasil direset.')
    wrapper.unmount()
  })

  it('tiga jadwal serumpun menjadi satu pilihan sesi dan Mulai Serentak sekali memicu satu permintaan; jam berbeda tetap terpisah', async () => {
    const sesi = (id: number, ruang: string, jam: [string, string], sesiKe = 1) => ({ id, ruang: { nama: ruang }, sesi_ke: sesiKe, jam_mulai: jam[0], jam_akhir: jam[1] })
    const jadwal = (id: number, mapel: string, sesiRuang: ReturnType<typeof sesi>[]) => ({ id, nama: 'PSAS 2026', mapel: { nama: mapel }, tanggal: '2026-12-03', sesi_ruang: sesiRuang })
    get.mockImplementation((url: string) => {
      if (url === '/jadwal') {
        return Promise.resolve({
          data: {
            data: [
              jadwal(5, 'Pancasila Kelas 7', [sesi(11, 'Ruang 22', ['08:00:00', '10:00:00']), sesi(14, 'Ruang 23', ['08:00:00', '10:00:00'])]),
              jadwal(6, 'Pancasila Kelas 8', [sesi(12, 'Ruang 22', ['08:00:00', '10:00:00'])]),
              jadwal(7, 'Pancasila Kelas 9', [sesi(13, 'Ruang 22', ['08:00:00', '10:00:00']), sesi(15, 'Ruang 22', ['10:30:00', '12:00:00'], 2)])
            ]
          }
        })
      }
      if (url === '/sesi-ruang/11/peserta') return Promise.resolve({ data: { data: { ruang: { nama: 'Ruang 22' }, sesi_ke: 1, peserta_ujian: [], sesi_serumpun_ids: [11, 12, 13] } } })
      if (url === '/jadwal/5/kesiapan-serentak') return Promise.resolve({ data: { data: kesiapan } })
      return Promise.reject(new Error(`URL tak terduga: ${url}`))
    })
    const wrapper = pasang()
    await flushPromises()

    const opsi = wrapper.findAll('#select-sesi option').map((o) => o.text())
    expect(opsi).toHaveLength(2)
    expect(opsi[0]).toContain('PSAS 2026 - Sesi 1 (3 mapel)')
    expect(opsi[1]).toContain('Sesi 2')
    expect(wrapper.findAll('#select-sesi-ruang option').map((o) => o.text())).toEqual(['Ruang 22', 'Ruang 23'])

    await wrapper.find('#btn-mulai-serentak').trigger('click')
    await flushPromises()
    await wrapper.find('#btn-konfirmasi-serentak').trigger('click')
    await flushPromises()
    expect(post).toHaveBeenCalledTimes(1)
    expect(post).toHaveBeenCalledWith('/jadwal/5/mulai-serentak')
    wrapper.unmount()
  })

  it('tombol konfirmasi nonaktif bila belum ada siswa siap di ruang mana pun', async () => {
    get.mockImplementation((url: string) => {
      if (url === '/jadwal') return Promise.resolve({ data: { data: [{ id: 5, nama: 'PAS', tanggal: '2026-12-01', sesi_ruang: [{ id: 11, ruang: { nama: 'R1' }, sesi_ke: 1 }] }] } })
      if (url === '/sesi-ruang/11/peserta') return Promise.resolve({ data: { data: { ruang: { nama: 'R1' }, sesi_ke: 1, peserta_ujian: [] } } })
      if (url === '/jadwal/5/kesiapan-serentak') return Promise.resolve({ data: { data: { ...kesiapan, total_siap: 0, ruang: [] } } })
      return Promise.reject(new Error(url))
    })
    const wrapper = pasang()
    await flushPromises()
    await wrapper.find('#btn-mulai-serentak').trigger('click')
    await flushPromises()

    expect(wrapper.find('#btn-konfirmasi-serentak').attributes('disabled')).toBeDefined()
    expect(post).not.toHaveBeenCalled()
    wrapper.unmount()
  })
})
