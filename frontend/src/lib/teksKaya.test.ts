import { describe, expect, it } from 'vitest'
import { adaIsiTeksKaya, teksKayaKeHtml } from './teksKaya'

describe('teksKaya', () => {
  it('teks biasa lama di-escape dan barisnya dipertahankan', () => {
    expect(teksKayaKeHtml('a. 12 Ω\nb. x < 5')).toBe('a. 12 Ω<br>b. x &lt; 5')
  })

  it('HTML berformat dari editor (pangkat, indeks) dipakai apa adanya', () => {
    expect(teksKayaKeHtml('<p>5 m<sup>2</sup></p>')).toBe('<p>5 m<sup>2</sup></p>')
  })

  it('HTML yang memuat skrip atau penanganan peristiwa di-escape, bukan dijalankan', () => {
    expect(teksKayaKeHtml('<p>x</p><script>alert(1)</script>')).not.toContain('<script')
    expect(teksKayaKeHtml('<p onclick="x()">x</p>')).not.toContain('<p onclick')
  })

  it('editor yang hanya berisi tag kosong dianggap kosong, gambar atau tabel dianggap isi', () => {
    expect(adaIsiTeksKaya('<p></p>')).toBe(false)
    expect(adaIsiTeksKaya('<p>&nbsp;</p>')).toBe(false)
    expect(adaIsiTeksKaya('<p>5 m<sup>2</sup></p>')).toBe(true)
    expect(adaIsiTeksKaya('<img src="/x.png">')).toBe(true)
  })
})
