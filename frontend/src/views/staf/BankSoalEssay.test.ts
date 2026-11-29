import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'

const { get, post, put } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn() }))

vi.mock('@/api/client', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/api/client')>()
  return { ...actual, apiClient: { get, post, put, delete: vi.fn() } }
})
vi.mock('vue-router', () => ({ useRoute: () => ({ query: {} }), useRouter: () => ({ replace: vi.fn() }) }))
vi.mock('@/components/StafLayout.vue', async () => {
  const { defineComponent, h } = await import('vue')
  return { default: defineComponent({ render() { return h('div', this.$slots.default?.()) } }) }
})

import { useAuthStore } from '@/stores/auth'
import BankSoalView from './BankSoalView.vue'
import RichEditor from '@/components/RichEditor.vue'

const essay = { id: 5, mapel_id: 1, guru_id: 1, tipe: 'essay', konten: '<p>Jelaskan fotosintesis</p>', kunci: 'Kunci lama', rubrik: 'Rubrik lama', opsi_soal: [] }

async function bukaEdit() {
  const pinia = createPinia()
  setActivePinia(pinia)
  useAuthStore().setUser({ id: 1, username: 'op', nama: 'Operator', role: 'operator' })
  const wrapper = mount(BankSoalView, { global: { plugins: [pinia] } })
  await flushPromises()
  await wrapper.find('button[aria-label="Ubah Butir Soal"]').trigger('click')
  await flushPromises()
  return wrapper
}

const simpan = async (wrapper: Awaited<ReturnType<typeof bukaEdit>>) => {
  await wrapper.findAll('form').find((f) => f.text().includes('Simpan Perubahan'))!.trigger('submit')
  await flushPromises()
}

describe('Bank soal: essay', () => {
  beforeEach(() => {
    get.mockReset().mockImplementation((url: string) => {
      if (url === '/mapel') return Promise.resolve({ data: { data: [{ id: 1, kode: 'BIO', nama: 'Biologi' }] } })
      if (url === '/bank-soal') return Promise.resolve({ data: { data: [essay] } })
      return Promise.resolve({ data: { data: [] } })
    })
    put.mockReset().mockResolvedValue({ data: {} })
    post.mockReset().mockResolvedValue({ data: {} })
  })

  const editorDengan = (wrapper: Awaited<ReturnType<typeof bukaEdit>>, isi: string) =>
    wrapper.findAllComponents(RichEditor).find((e) => e.props('modelValue') === isi)!

  it('memuat kunci dan rubrik lama pada editor berformat, lalu mengirim kunci dengan pangkat saat disimpan', async () => {
    const wrapper = await bukaEdit()
    await flushPromises()
    expect(editorDengan(wrapper, 'Kunci lama')).toBeTruthy()
    expect(editorDengan(wrapper, 'Rubrik lama')).toBeTruthy()

    editorDengan(wrapper, 'Kunci lama').vm.$emit('update:modelValue', '<p>Luas 5 m<sup>2</sup></p>')
    await flushPromises()
    await simpan(wrapper)

    expect(put).toHaveBeenCalledWith('/bank-soal/5', expect.objectContaining({ tipe: 'essay', kunci: '<p>Luas 5 m<sup>2</sup></p>', rubrik: 'Rubrik lama' }))
    wrapper.unmount()
  })

  it('menolak simpan bila kunci jawaban dikosongkan (editor hanya berisi tag kosong)', async () => {
    const wrapper = await bukaEdit()
    await flushPromises()
    editorDengan(wrapper, 'Kunci lama').vm.$emit('update:modelValue', '<p></p>')
    await flushPromises()
    await simpan(wrapper)

    expect(put).not.toHaveBeenCalled()
    expect(wrapper.text()).toContain('Kunci jawaban essay wajib diisi')
    wrapper.unmount()
  })
})
