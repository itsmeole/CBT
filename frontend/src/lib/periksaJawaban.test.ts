import { describe, expect, it } from 'vitest'
import { labelBenarSalah, perluPerhatian, tampilanStatus } from './periksaJawaban'

describe('periksaJawaban', () => {
  it('memberi label status butir', () => {
    expect(tampilanStatus('benar').teks).toBe('Benar')
    expect(tampilanStatus('sebagian').teks).toBe('Sebagian benar')
    expect(tampilanStatus('menunggu_koreksi').teks).toBe('Menunggu koreksi')
    expect(tampilanStatus('kosong').teks).toBe('Tidak dijawab')
  })

  it('menerjemahkan B/S menjadi Benar/Salah', () => {
    expect(labelBenarSalah('B')).toBe('Benar')
    expect(labelBenarSalah('S')).toBe('Salah')
    expect(labelBenarSalah(null)).toBe('Kosong')
  })

  it('menandai butir yang perlu dicek', () => {
    expect(perluPerhatian({ status: 'benar', tidak_sinkron: false })).toBe(false)
    expect(perluPerhatian({ status: 'benar', tidak_sinkron: true })).toBe(true)
    expect(perluPerhatian({ status: 'salah', tidak_sinkron: false })).toBe(true)
    expect(perluPerhatian({ status: 'menunggu_koreksi', tidak_sinkron: false })).toBe(false)
  })
})
