import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'

const { get, post, handlers, leave } = vi.hoisted(() => ({
  get: vi.fn(),
  post: vi.fn(),
  handlers: {} as Record<string, (payload: unknown) => void>,
  leave: vi.fn()
}))

vi.mock('@/api/client', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/api/client')>()
  return { ...actual, apiClient: { get, post } }
})

vi.mock('@/lib/echo', () => {
  const channel = {
    listen(nama: string, cb: (payload: unknown) => void) {
      handlers[nama] = cb
      return channel
    },
    subscribed(cb: () => void) {
      handlers.__subscribed = cb as never
      return channel
    },
    error(cb: () => void) {
      handlers.__error = cb as never
      return channel
    }
  }
  return { getEcho: () => ({ private: () => channel, leave, connector: {} }) }
})

import { useAuthStore } from '@/stores/auth'
vi.mock('@/components/StafLayout.vue', async () => {
  const { defineComponent, h } = await import('vue')
  return { default: defineComponent({ render() { return h('div', this.$slots.default?.()) } }) }
})

import MonitoringPengawasView from './MonitoringPengawasView.vue'

const peserta = [
  { id: 1, user_id: 101, nama: 'Budi', nis: '001', kelas: 'X-1', status: 'mengerjakan', terjawab: 3, jumlah_kunci: 0, sisa_detik: 1200 },
  { id: 2, user_id: 102, nama: 'Citra', nis: '002', kelas: 'X-1', status: 'terkunci', terjawab: 5, jumlah_kunci: 3, sisa_detik: 900 },
  { id: 3, user_id: 103, nama: 'Ani', nis: '003', kelas: 'X-1', status: 'selesai', terjawab: 10, jumlah_kunci: 0, sisa_detik: 0 }
]

function pasang() {
  const pinia = createPinia()
  setActivePinia(pinia)
  useAuthStore().$patch({ user: { id: 9, username: 'op', nama: 'Operator', role: 'operator' } })
  return mount(MonitoringPengawasView, {
    global: { plugins: [pinia] }
  })
}

describe('MonitoringPengawasView', () => {
  beforeEach(() => {
    get.mockReset().mockImplementation((url: string) => {
      if (url === '/pengawasan/sesi') {
        return Promise.resolve({
          data: {
            data: [
              { id: 7, jadwal_id: 3, jadwal: 'UTS', mapel: 'IPA', ruang: 'Lab 1', tanggal: '2026-11-10', sesi_ke: 1, ditugaskan: true, kelompok: '2026-11-10|08:00|10:00', kelompok_jadwal: ['UTS'], kelompok_mapel: ['IPA'] },
              { id: 8, jadwal_id: 3, jadwal: 'UTS', mapel: 'IPA', ruang: 'Lab 2', tanggal: '2026-11-10', sesi_ke: 2, ditugaskan: false, kelompok: '2026-11-10|10:30|12:00', kelompok_jadwal: ['UTS'], kelompok_mapel: ['IPA'] }
            ]
          }
        })
      }
      if (url === '/sesi-ruang/8/monitoring') {
        return Promise.resolve({ data: { data: { sesi: { id: 8, jadwal: 'UTS', mapel: 'IPA', ruang: 'Lab 2' }, peserta: [{ ...peserta[0], id: 9, nama: 'Eka', sesi_ke: 2 }] } } })
      }
      if (url === '/pengawasan/sesi/7/monitoring-kelompok') {
        return Promise.resolve({
          data: {
            data: {
              jadwal: { id: 3, nama: 'UTS', mapel: 'IPA' },
              ruang: [{ id: 1, nama: 'Lab 1' }, { id: 2, nama: 'Lab 2' }],
              peserta: [
                { id: 1, user_id: 101, nama: 'Budi', nis: '001', kelas: 'X-1', ruang: 'Lab 1', sesi_ke: 1, status: 'mengerjakan', terjawab: 3, jumlah_kunci: 0, sisa_detik: 1200 },
                { id: 4, user_id: 104, nama: 'Dewi', nis: '004', kelas: 'X-2', ruang: 'Lab 2', sesi_ke: 2, status: 'terkunci', terjawab: 2, jumlah_kunci: 1, sisa_detik: 800 }
              ]
            }
          }
        })
      }
      if (url === '/lock-threshold') return Promise.resolve({ data: { data: { ambang_kunci: 3 } } })
      if (url === '/sesi-ruang/7/monitoring') {
        return Promise.resolve({ data: { data: { sesi: { id: 7, jadwal: 'UTS', mapel: 'IPA', ruang: 'Lab 1' }, peserta } } })
      }
      return Promise.reject(new Error(`URL tak terduga: ${url}`))
    })
    post.mockReset().mockResolvedValue({ data: {} })
    leave.mockReset()
    Object.keys(handlers).forEach((k) => delete handlers[k])
  })

  it('menampilkan siswa terkunci paling atas dan peringatan melebihi ambang', async () => {
    const wrapper = pasang()
    await flushPromises()

    const kartu = wrapper.findAll('li')
    expect(kartu).toHaveLength(3)
    expect(kartu[0].text()).toContain('Citra')
    expect(kartu[0].text()).toContain('Terkunci')
    expect(kartu[0].text()).toContain('melewati ambang')
    expect(kartu[0].text()).toContain('Buka Kunci')
    expect(kartu[2].text()).toContain('Ani')
    expect(wrapper.vm).toBeTruthy()
    wrapper.unmount()
  })

  it('status Realtime baru tampil setelah langganan channel berhasil; gagal berarti polling', async () => {
    const wrapper = pasang()
    await flushPromises()
    expect(wrapper.text()).toContain('Menyambung...')
    expect(wrapper.text()).not.toContain('Langsung')

    ;(handlers.__subscribed as unknown as () => void)()
    await flushPromises()
    expect(wrapper.text()).toContain('Langsung')

    ;(handlers.__error as unknown as () => void)()
    await flushPromises()
    expect(wrapper.text()).toContain('Pembaruan berkala')
    wrapper.unmount()
  })

  it('event realtime mengunci siswa, menaikkan kartunya, dan memunculkan alert', async () => {
    const wrapper = pasang()
    await flushPromises()
    expect(wrapper.find('[role="alert"]').exists()).toBe(false)

    handlers['.PesertaLocked']({ peserta_id: 1, jumlah_kunci: 1, status: 'terkunci' })
    await flushPromises()

    expect(wrapper.find('[role="alert"]').text()).toContain('terkunci')
    expect(wrapper.findAll('li').map((li) => li.text()).filter((t) => t.includes('Terkunci'))).toHaveLength(2)
    wrapper.unmount()
  })

  it('buka kunci mewajibkan alasan minimal 5 karakter dan memiliki alasan cepat', async () => {
    const wrapper = pasang()
    await flushPromises()
    await wrapper.findAll('button').find((b) => b.text() === 'Buka Kunci')!.trigger('click')

    const kirim = () => wrapper.findAll('button').filter((b) => b.text().includes('Buka Kunci')).at(-1)!
    expect(kirim().attributes('disabled')).toBeDefined()

    await wrapper.find('textarea').setValue('abc')
    expect(kirim().attributes('disabled')).toBeDefined()

    await wrapper.findAll('button').find((b) => b.text() === 'Panggilan masuk')!.trigger('click')
    expect(kirim().attributes('disabled')).toBeUndefined()
    await kirim().trigger('click')
    await flushPromises()

    expect(post).toHaveBeenCalledWith('/peserta/2/unlock', { alasan: 'Panggilan masuk' })
    expect(wrapper.text()).toContain('Kunci Citra dibuka')
    wrapper.unmount()
  })

  it('cakupan semua ruang memantau satu kelompok jam dan dapat disaring per kelas dan ruang', async () => {
    const wrapper = pasang()
    await flushPromises()
    expect(wrapper.text()).toContain('tugas Anda')

    // Sesi = satu kelompok jam; Ruang hanya memuat ruang pada kelompok itu.
    expect(wrapper.findAll('#pilih-sesi option')).toHaveLength(2)
    expect(wrapper.findAll('#pilih-ruang option').map((o) => o.text())).toEqual(['Lab 1'])
    await wrapper.find('#pilih-sesi').setValue('2026-11-10|10:30|12:00')
    await flushPromises()
    expect(wrapper.findAll('#pilih-ruang option').map((o) => o.text())).toEqual(['Lab 2'])
    expect(get).toHaveBeenCalledWith('/sesi-ruang/8/monitoring')
    await wrapper.find('#pilih-sesi').setValue('2026-11-10|08:00|10:00')
    await flushPromises()

    await wrapper.find('#pilih-cakupan').setValue('jadwal')
    await flushPromises()
    expect(get).toHaveBeenCalledWith('/pengawasan/sesi/7/monitoring-kelompok')
    expect((wrapper.find('#pilih-sesi').element as HTMLSelectElement).value).toBe('2026-11-10|08:00|10:00')
    expect(wrapper.findAll('li')).toHaveLength(2)
    expect(wrapper.text()).toContain('Lab 2')

    await wrapper.find('#filter-kelas').setValue('X-2')
    expect(wrapper.findAll('li')).toHaveLength(1)
    expect(wrapper.find('li').text()).toContain('Dewi')

    await wrapper.find('#filter-kelas').setValue('')
    await wrapper.find('#filter-ruang').setValue('Lab 1')
    expect(wrapper.findAll('li')).toHaveLength(1)
    expect(wrapper.find('li').text()).toContain('Budi')

    // Aksi untuk ruang lain tetap tersedia (buka kunci siswa terkunci di Lab 2).
    await wrapper.find('#filter-ruang').setValue('')
    await wrapper.findAll('button').find((b) => b.text() === 'Buka Kunci')!.trigger('click')
    await wrapper.find('textarea').setValue('Salah sentuh layar')
    await wrapper.findAll('button').filter((b) => b.text().includes('Buka Kunci')).at(-1)!.trigger('click')
    await flushPromises()
    expect(post).toHaveBeenCalledWith('/peserta/4/unlock', { alasan: 'Salah sentuh layar' })
    wrapper.unmount()
  })

  it('tiga jadwal serumpun menjadi satu opsi sesi dan satu daftar ruang tanpa duplikat', async () => {
    const asli = get.getMockImplementation()!
    const kunci = '2026-12-03|08:00|10:00'
    const baris = (id: number, jadwalId: number, mapel: string, ruang: string) => ({
      id, jadwal_id: jadwalId, jadwal: 'PSAS 2026', mapel, ruang, tanggal: '2026-12-03', sesi_ke: 1, ditugaskan: false,
      kelompok: kunci, kelompok_jadwal: ['PSAS 2026'], kelompok_mapel: ['Pancasila Kelas 7', 'Pancasila Kelas 8', 'Pancasila Kelas 9']
    })
    get.mockImplementation((url: string) => {
      if (url === '/pengawasan/sesi') {
        return Promise.resolve({
          data: {
            data: [
              baris(31, 1, 'Pancasila Kelas 9', 'Ruang 22'),
              baris(32, 2, 'Pancasila Kelas 8', 'Ruang 22'),
              baris(33, 3, 'Pancasila Kelas 7', 'Ruang 22'),
              baris(34, 3, 'Pancasila Kelas 7', 'Ruang 23'),
              { id: 40, jadwal_id: 4, jadwal: 'PSAS 2026', mapel: 'IPA', ruang: 'Ruang 22', tanggal: '2026-12-03', sesi_ke: 2, ditugaskan: false, kelompok: '2026-12-03|10:30|12:00', kelompok_jadwal: ['PSAS 2026'], kelompok_mapel: ['IPA'] }
            ]
          }
        })
      }
      if (url === '/sesi-ruang/31/monitoring') {
        return Promise.resolve({ data: { data: { sesi: { id: 31, jadwal: 'PSAS 2026', mapel: 'Pancasila Kelas 9', ruang: 'Ruang 22', sesi_ids: [31, 32, 33] }, peserta } } })
      }
      return asli(url)
    })
    const wrapper = pasang()
    await flushPromises()

    const opsi = wrapper.findAll('#pilih-sesi option').map((o) => o.text())
    expect(opsi).toHaveLength(2)
    expect(opsi[0]).toContain('PSAS 2026 - Sesi 1 (3 mapel)')
    expect(opsi[1]).toContain('IPA')
    expect(wrapper.findAll('#pilih-ruang option').map((o) => o.text())).toEqual(['Ruang 22', 'Ruang 23'])
    expect(wrapper.text()).toContain('3 mapel')
    wrapper.unmount()
  })

  it('menggabungkan mapel yang diujikan bersamaan di satu ruang, berlangganan semua sesi, dan memberi label mapel', async () => {
    const asli = get.getMockImplementation()!
    get.mockImplementation((url: string) => {
      if (url === '/sesi-ruang/7/monitoring') {
        return Promise.resolve({
          data: {
            data: {
              sesi: { id: 7, jadwal: 'UTS', mapel: 'IPA', ruang: 'Lab 1', sesi_ids: [7, 70] },
              peserta: [
                { ...peserta[0], mapel: 'IPA' },
                { ...peserta[1], id: 20, nama: 'Dewi', mapel: 'Matematika' }
              ]
            }
          }
        })
      }
      return asli(url)
    })
    const wrapper = pasang()
    await flushPromises()

    expect(wrapper.findAll('li')).toHaveLength(2)
    expect(wrapper.text()).toContain('Matematika')
    expect(wrapper.text()).toContain('IPA')
    wrapper.unmount()
  })

  it('reset login memanggil endpoint dengan ID akun siswa', async () => {
    const wrapper = pasang()
    await flushPromises()
    await wrapper.findAll('button').find((b) => b.text() === 'Reset Login')!.trigger('click')
    await wrapper.findAll('button').find((b) => b.text() === 'Ya, Reset')!.trigger('click')
    await flushPromises()

    // Kartu pertama (Citra, id 2) -> user_id 102
    expect(post).toHaveBeenCalledWith('/auth/reset-login/102')
    wrapper.unmount()
  })
})
