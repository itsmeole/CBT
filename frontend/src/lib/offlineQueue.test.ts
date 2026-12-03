import { describe, expect, it, vi } from 'vitest'
import { reactive } from 'vue'

const { tersimpan } = vi.hoisted(() => ({ tersimpan: [] as unknown[] }))

// Tiruan IndexedDB yang, seperti aslinya, menyalin data dengan structured clone.
vi.mock('idb', () => ({
  openDB: () =>
    Promise.resolve({
      add: async (_nama: string, item: unknown) => void tersimpan.push(structuredClone(item)),
      getAll: async () => tersimpan,
      getAllKeys: async () => tersimpan.map((_, i) => i + 1)
    })
}))

import { ambilJawaban, antrekanJawaban } from './offlineQueue'

describe('offlineQueue', () => {
  it('menyimpan jawaban berbentuk objek/array reaktif ke IndexedDB, bukan hanya di memori', async () => {
    const jawaban = reactive<Record<number, unknown>>({ 1: ['a', 'b'], 2: { x: 'BENAR' } })

    await antrekanJawaban({ soalId: '1', jawaban: jawaban[1], clientSeq: 1, waktuMs: 1 })
    await antrekanJawaban({ soalId: '2', jawaban: jawaban[2], clientSeq: 2, waktuMs: 2 })

    expect(tersimpan).toHaveLength(2)
    expect((await ambilJawaban()).map((a) => a.jawaban)).toEqual([['a', 'b'], { x: 'BENAR' }])
  })
})
