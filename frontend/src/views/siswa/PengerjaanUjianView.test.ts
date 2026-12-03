import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'

const { get, put, post, replace } = vi.hoisted(() => ({
  get: vi.fn(),
  put: vi.fn(),
  post: vi.fn(),
  replace: vi.fn()
}))

vi.mock('@/api/client', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/api/client')>()
  return { ...actual, apiClient: { get, put, post } }
})

vi.mock('vue-router', () => ({ useRouter: () => ({ replace }) }))

import { ApiError } from '@/api/client'
import { useUjianStore } from '@/stores/ujian'
import { ambilJawaban, antrekanJawaban, bersihkanSemua } from '@/lib/offlineQueue'
import PengerjaanUjianView from './PengerjaanUjianView.vue'

function responsGet(url: string) {
  if (url === '/time') return Promise.resolve({ data: { time: Date.now() } })
  if (url === '/ujian/state') {
    return Promise.resolve({
      data: { data: { status: 'mengerjakan', waktu_selesai_ms: Date.now() + 3_600_000, jawaban_tersimpan: {} } }
    })
  }
  if (url === '/ujian/soal') {
    return Promise.resolve({
      data: {
        data: [
          { nomor: 1, soal_id: 11, tipe: 'pg', konten: '<p>2+2?</p>', opsi: [{ id: 'a1', konten: 'tiga' }, { id: 'a2', konten: 'empat' }] }
        ]
      }
    })
  }
  return Promise.reject(new Error(`URL tak terduga: ${url}`))
}

const jumlahSubmit = () => post.mock.calls.filter(([url]) => url === '/ujian/submit').length

function setVisibility(state: 'hidden' | 'visible') {
  Object.defineProperty(document, 'visibilityState', { value: state, configurable: true })
}

async function pasang(): Promise<VueWrapper> {
  const wrapper = mount(PengerjaanUjianView, { global: { plugins: [createPinia()] } })
  await flushPromises()
  return wrapper
}

describe('PengerjaanUjianView', () => {
  beforeEach(async () => {
    setActivePinia(createPinia())
    get.mockReset().mockImplementation(responsGet)
    put.mockReset().mockResolvedValue({ data: { status: 'saved' } })
    post.mockReset().mockResolvedValue({ data: {} })
    replace.mockReset()
    setVisibility('visible')
    await bersihkanSemua()
  })

  afterEach(() => {
    vi.useRealTimers()
    setVisibility('visible')
  })

  it('memuat soal dari kontrak BE dan menampilkan pilihan', async () => {
    const wrapper = await pasang()
    expect(wrapper.text()).toContain('2+2?')
    expect(wrapper.text()).toContain('empat')
    wrapper.unmount()
  })

  it('sisa waktu ujian sebelumnya tidak menyerahkan ujian baru yang statusnya belum termuat', async () => {
    vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval', 'Date'] })
    const pinia = createPinia()
    setActivePinia(pinia)
    // Ujian sesi pertama sudah berakhir; aplikasi tidak dimuat ulang sebelum masuk ujian berikutnya.
    useUjianStore().terapkanStateServer({ status: 'mengerjakan', waktuSelesaiMs: Date.now() - 60_000 })
    get.mockImplementation((url: string) => (url === '/ujian/state' ? new Promise(() => {}) : responsGet(url)))

    const wrapper = mount(PengerjaanUjianView, { global: { plugins: [pinia] } })
    await vi.advanceTimersByTimeAsync(5_000)
    await flushPromises()

    expect(jumlahSubmit()).toBe(0)
    wrapper.unmount()
  })

  it('jam perangkat yang kecepatan tidak mengakhiri ujian ketika server menyatakan waktu masih ada', async () => {
    vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval', 'Date'] })
    const serverSekarang = Date.now() - 7_200_000
    let waktuGagal = true
    get.mockImplementation((url: string) => {
      // GET /time pertama gagal, sehingga jam perangkat (2 jam lebih cepat) sempat dipakai apa adanya.
      if (url === '/time') {
        if (waktuGagal) {
          waktuGagal = false
          return Promise.reject(new ApiError('NETWORK_ERROR', 'Tidak ada koneksi', null))
        }
        return Promise.resolve({ data: { time: serverSekarang } })
      }
      return url === '/ujian/state'
        ? Promise.resolve({ data: { data: { peserta_id: 5, status: 'mengerjakan', waktu_selesai_ms: serverSekarang + 3_600_000, jawaban_tersimpan: {} } } })
        : responsGet(url)
    })
    post.mockImplementation((url: string) =>
      url === '/ujian/submit' ? Promise.reject(new ApiError('WAKTU_BELUM_HABIS', 'Waktu ujian masih tersisa.', 409)) : Promise.resolve({ data: {} })
    )

    const wrapper = await pasang()
    await vi.advanceTimersByTimeAsync(3_000)
    await flushPromises()

    expect(post).toHaveBeenCalledWith('/ujian/submit', { alasan: 'waktu_habis', peserta_id: 5 })
    expect(post.mock.calls.filter(([url]) => url === '/ujian/submit')).toHaveLength(1)
    expect(replace).not.toHaveBeenCalledWith({ name: 'siswa-selesai' })
    expect(wrapper.text()).toContain('2+2?')
    expect(wrapper.text()).toMatch(/0(0:59|1:00):\d{2}/)
    wrapper.unmount()
  })

  it('autosave mengirim payload items dengan soal_id, jawaban id opsi, dan client_seq', async () => {
    const wrapper = await pasang()
    await wrapper.findAll('div.cursor-pointer')[1].trigger('click')
    await vi.waitFor(() => expect(put).toHaveBeenCalledTimes(1), { timeout: 2000 })

    const [url, body] = put.mock.calls[0]
    expect(url).toBe('/ujian/jawaban')
    expect(body.items).toHaveLength(1)
    expect(body.items[0]).toMatchObject({ soal_id: 11, jawaban: 'a2' })
    expect(body.items[0].client_seq).toBeGreaterThan(0)
    await vi.waitFor(() => expect(wrapper.text()).toContain('Tersimpan'))
    wrapper.unmount()
  })

  it('saat jaringan putus tampil Offline, lalu terkirim ulang dan kembali Tersimpan', async () => {
    put.mockRejectedValueOnce(new ApiError('NETWORK_ERROR', 'Tidak ada koneksi', null))
    const wrapper = await pasang()
    await wrapper.findAll('div.cursor-pointer')[0].trigger('click')
    await vi.waitFor(() => expect(wrapper.text()).toContain('Tanpa koneksi'), { timeout: 2000 })

    window.dispatchEvent(new Event('online'))
    await vi.waitFor(() => expect(put).toHaveBeenCalledTimes(2), { timeout: 2000 })
    await vi.waitFor(() => expect(wrapper.text()).toContain('Tersimpan'))
    expect(put.mock.calls[1][1].items[0]).toMatchObject({ soal_id: 11, jawaban: 'a1' })
    wrapper.unmount()
  })

  it('tidak menyerahkan ujian selama jawaban gagal terkirim, sehingga jawaban tidak hilang', async () => {
    put.mockRejectedValue(new ApiError('SERVER_ERROR', 'Server sibuk', 500))
    const wrapper = await pasang()
    await wrapper.findAll('div.cursor-pointer')[1].trigger('click')
    await vi.waitFor(() => expect(put).toHaveBeenCalled(), { timeout: 2000 })

    const kumpulkan = () => (wrapper.vm as unknown as { submitExam: () => Promise<void> }).submitExam()
    await kumpulkan()
    expect(jumlahSubmit()).toBe(0)
    expect(wrapper.text()).toContain('belum terkirim')

    put.mockResolvedValue({ data: { status: 'saved' } })
    await kumpulkan()
    expect(put.mock.calls.at(-1)?.[1].items[0]).toMatchObject({ soal_id: 11, jawaban: 'a2' })
    expect(jumlahSubmit()).toBe(1)
    wrapper.unmount()
  })

  it('submit menunggu autosave yang sedang berjalan lalu mengirim jawaban yang menyusul', async () => {
    let selesaikan: (v: unknown) => void = () => {}
    put.mockImplementationOnce(() => new Promise((resolve) => (selesaikan = resolve)))
    const wrapper = await pasang()
    await wrapper.findAll('div.cursor-pointer')[0].trigger('click')
    await vi.waitFor(() => expect(put).toHaveBeenCalledTimes(1), { timeout: 2000 })
    await wrapper.findAll('div.cursor-pointer')[1].trigger('click')

    const kumpul = (wrapper.vm as unknown as { submitExam: () => Promise<void> }).submitExam()
    await new Promise((resolve) => setTimeout(resolve, 50))
    expect(jumlahSubmit()).toBe(0)

    selesaikan({ data: { status: 'saved' } })
    await kumpul
    expect(put.mock.calls[1][1].items[0]).toMatchObject({ soal_id: 11, jawaban: 'a2' })
    expect(jumlahSubmit()).toBe(1)
    wrapper.unmount()
  })

  it('jawaban yang belum terkirim tetap tampil dan dikirim setelah halaman dimuat ulang', async () => {
    await antrekanJawaban({ soalId: '11', jawaban: 'a2', clientSeq: 9, waktuMs: 1 })
    const wrapper = await pasang()
    expect(wrapper.text()).toContain('No. 1')
    expect(wrapper.find('[role="progressbar"]').attributes('aria-valuenow')).toBe('1')
    await vi.waitFor(() => expect(put).toHaveBeenCalledTimes(1), { timeout: 2000 })
    expect(put.mock.calls[0][1].items[0]).toMatchObject({ soal_id: 11, jawaban: 'a2', client_seq: 9 })
    wrapper.unmount()
  })

  it('antrean milik peserta lain pada perangkat yang sama tidak ikut dikirim', async () => {
    get.mockImplementation((url: string) =>
      url === '/ujian/state'
        ? Promise.resolve({ data: { data: { peserta_id: 7, status: 'mengerjakan', waktu_selesai_ms: Date.now() + 3_600_000, jawaban_tersimpan: {} } } })
        : responsGet(url)
    )
    await antrekanJawaban({ soalId: '99', jawaban: 'x', clientSeq: 1, waktuMs: 1, pesertaId: 3 })
    const wrapper = await pasang()
    await wrapper.findAll('div.cursor-pointer')[1].trigger('click')
    await vi.waitFor(() => expect(put).toHaveBeenCalledTimes(1), { timeout: 2000 })
    expect(put.mock.calls[0][1].items.map((i: { soal_id: number }) => i.soal_id)).toEqual([11])
    await vi.waitFor(async () => expect((await ambilJawaban()).map((a) => a.soalId)).toEqual(['99']))
    wrapper.unmount()
  })

  it('jawaban tidak dibuang saat sesi login terputus', async () => {
    put.mockRejectedValue(new ApiError('UNAUTHENTICATED', 'Silakan login terlebih dahulu.', 401))
    const wrapper = await pasang()
    await wrapper.findAll('div.cursor-pointer')[1].trigger('click')
    await vi.waitFor(() => expect(put).toHaveBeenCalled(), { timeout: 2000 })
    await flushPromises()
    expect(await ambilJawaban()).toHaveLength(1)
    wrapper.unmount()
  })

  it('jawaban yang ditolak server tidak dibuang dan tidak diaku tersimpan', async () => {
    put.mockRejectedValue(new ApiError('VALIDATION_ERROR', 'Jawaban memuat soal yang tidak termasuk dalam ujian Anda.', 422))
    const wrapper = await pasang()
    await wrapper.findAll('div.cursor-pointer')[1].trigger('click')
    await vi.waitFor(() => expect(wrapper.text()).toContain('Belum tersimpan'), { timeout: 2000 })
    await (wrapper.vm as unknown as { submitExam: () => Promise<void> }).submitExam()

    expect(jumlahSubmit()).toBe(0)
    expect(await ambilJawaban()).toHaveLength(1)
    wrapper.unmount()
  })

  it('meninggalkan halaman mengirim sinyal lock dan menampilkan overlay terkunci dengan timer tetap tampil', async () => {
    const wrapper = await pasang()
    setVisibility('hidden')
    document.dispatchEvent(new Event('visibilitychange'))
    await flushPromises()

    expect(post).toHaveBeenCalledWith('/ujian/lock', { pemicu: 'visibilitychange' }, expect.objectContaining({ fetchOptions: { keepalive: true } }))
    expect(wrapper.text()).toContain('Ujian terkunci, hubungi pengawas')
    expect(wrapper.find('[role="alertdialog"]').text()).toMatch(/\d{2}:\d{2}:\d{2}/)
    wrapper.unmount()
  })

  it('tidak mengirim lock berulang kali dan menolak perubahan jawaban saat terkunci', async () => {
    const wrapper = await pasang()
    setVisibility('hidden')
    document.dispatchEvent(new Event('visibilitychange'))
    window.dispatchEvent(new Event('blur'))
    await flushPromises()
    expect(post.mock.calls.filter(([url]) => url === '/ujian/lock')).toHaveLength(1)

    await wrapper.findAll('div.cursor-pointer')[1].trigger('click')
    await new Promise((resolve) => setTimeout(resolve, 600))
    expect(put).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('lock yang gagal karena offline diantrekan dan dikirim sebelum jawaban saat online', async () => {
    post.mockRejectedValueOnce(new ApiError('NETWORK_ERROR', 'Tidak ada koneksi', null))
    const wrapper = await pasang()
    setVisibility('hidden')
    document.dispatchEvent(new Event('visibilitychange'))
    await flushPromises()
    await vi.waitFor(() => expect(post).toHaveBeenCalledTimes(1))

    window.dispatchEvent(new Event('online'))
    await vi.waitFor(() => expect(post).toHaveBeenCalledTimes(2), { timeout: 2000 })
    expect(post.mock.calls[1][0]).toBe('/ujian/lock')
    wrapper.unmount()
  })

  it('kunci yang belum sampai ke server tidak terbuka sendiri saat kembali ke halaman (kasus iPhone)', async () => {
    // Permintaan kunci hilang saat aplikasi browser ditinggalkan, sehingga server masih menjawab "mengerjakan".
    let serverTerkunci = false
    post.mockReset()
    post.mockRejectedValueOnce(new ApiError('NETWORK_ERROR', 'Tidak ada koneksi', null))
    post.mockImplementation((url: string) => {
      if (url === '/ujian/lock') serverTerkunci = true
      return Promise.resolve({ data: {} })
    })
    get.mockImplementation((url: string) =>
      url === '/ujian/state'
        ? Promise.resolve({ data: { data: { status: serverTerkunci ? 'terkunci' : 'mengerjakan', waktu_selesai_ms: Date.now() + 3_600_000, jawaban_tersimpan: {} } } })
        : responsGet(url)
    )
    const wrapper = await pasang()
    setVisibility('hidden')
    document.dispatchEvent(new Event('visibilitychange'))
    await flushPromises()
    expect(wrapper.text()).toContain('Ujian terkunci, hubungi pengawas')

    // Kembali ke halaman: kunci dikirim ulang (kini berhasil), layar tetap terkunci.
    setVisibility('visible')
    document.dispatchEvent(new Event('visibilitychange'))
    await flushPromises()
    await vi.waitFor(() => expect(serverTerkunci).toBe(true))
    expect(wrapper.text()).toContain('Ujian terkunci, hubungi pengawas')
    wrapper.unmount()
  })
})
