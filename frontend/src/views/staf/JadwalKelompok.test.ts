import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'

const { get, post } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))

vi.mock('@/api/client', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/api/client')>()
  return { ...actual, apiClient: { get, post } }
})
vi.mock('vue-router', () => ({ useRoute: () => ({ query: { tab: 'jadwal' } }), useRouter: () => ({ replace: vi.fn() }) }))
vi.mock('@/components/StafLayout.vue', async () => {
  const { defineComponent, h } = await import('vue')
  return { default: defineComponent({ render() { return h('div', this.$slots.default?.()) } }) }
})

import { useAuthStore } from '@/stores/auth'
import JadwalView from './JadwalView.vue'

const ruang22 = { id: 22, nama: 'Ruang 22', kapasitas: 32 }
const sesi = (id: number, ruang = ruang22, jam: [string, string] = ['08:00:00', '10:00:00'], pengawas = 'Bu Ani') => ({
  id, ruang_id: ruang.id, ruang, sesi_ke: 1, jam_mulai: jam[0], jam_akhir: jam[1], peserta_ujian_count: 10,
  token_ujian: { kode: 'ABC123' }, pengawas_sesi: [{ guru_id: 1, guru: { user: { name: pengawas } } }]
})
const jadwal = (id: number, mapel: string, sesiRuang: ReturnType<typeof sesi>[], nama = 'PSAS 2026') => ({
  id, nama, tanggal: '2026-12-03T00:00:00.000000Z', durasi_menit: 90, tahun_ajaran_id: 1, mapel: { nama: mapel }, paket_soal: { nama: `Paket ${mapel}` }, sesi_ruang: sesiRuang
})

describe('Daftar jadwal dikelompokkan', () => {
  beforeEach(() => {
    get.mockReset().mockImplementation((url: string) => {
      if (url === '/jadwal') {
        return Promise.resolve({
          data: {
            data: [
              jadwal(1, 'Pancasila 7', [sesi(11), sesi(14, { id: 23, nama: 'Ruang 23', kapasitas: 32 })]),
              jadwal(2, 'Pancasila 8', [sesi(12)]),
              jadwal(3, 'Pancasila 9', [sesi(13), sesi(15, ruang22, ['10:30:00', '12:00:00'])]),
              jadwal(4, 'IPA', [sesi(16)], 'UTS IPA')
            ]
          }
        })
      }
      return Promise.resolve({ data: { data: [] } })
    })
  })

  function pasang() {
    const pinia = createPinia()
    setActivePinia(pinia)
    useAuthStore().setUser({ id: 1, username: 'op', nama: 'Operator', role: 'operator' })
    return mount(JadwalView, { global: { plugins: [pinia] } })
  }

  it('menyatukan jadwal sekegiatan dalam satu kartu dan sesi serumpun dalam satu kartu ruang', async () => {
    const wrapper = pasang()
    await flushPromises()

    await wrapper.find('#pilih-kelompok-jadwal').setValue('__semua')
    const kelompok = wrapper.findAll('[data-kelompok]')
    expect(kelompok).toHaveLength(2)
    const psas = kelompok.find((k) => k.text().includes('PSAS 2026'))!
    expect(psas.text()).toContain('3 jadwal')
    // Ruang 22 jam 08:00 dipakai tiga mapel -> satu kartu; ditambah Ruang 23 dan Ruang 22 jam 10:30.
    expect(psas.findAll('[data-ruang-kelompok]')).toHaveLength(3)
    const kartu = psas.findAll('[data-ruang-kelompok]').find((k) => k.text().includes('3 mapel'))!
    expect(kartu.text()).toContain('Pancasila 7, Pancasila 8, Pancasila 9')
    expect(kartu.text()).toContain('Bu Ani')
    expect(kartu.text()).toContain('ABC123')
    expect(kartu.text()).toContain('30')
    wrapper.unmount()
  })

  it('dropdown memilih kegiatan yang ditampilkan; bawaannya kegiatan teratas', async () => {
    const wrapper = pasang()
    await flushPromises()

    const pilih = wrapper.find('#pilih-kelompok-jadwal')
    expect(pilih.findAll('option')).toHaveLength(3)
    expect(wrapper.findAll('[data-kelompok]')).toHaveLength(1)
    await pilih.setValue('__semua')
    expect(wrapper.findAll('[data-kelompok]')).toHaveLength(2)
    const ipa = pilih.findAll('option').find((o) => o.text().includes('UTS IPA'))!
    await pilih.setValue(ipa.element.value)
    expect(wrapper.findAll('[data-kelompok]')).toHaveLength(1)
    expect(wrapper.find('[data-kelompok]').text()).toContain('UTS IPA')
    expect(wrapper.text()).not.toContain('Ringkas')
    wrapper.unmount()
  })
})
