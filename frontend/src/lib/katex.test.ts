import { describe, expect, it } from 'vitest'
import { decodeEntitasMath, renderLatex, renderMathInHtml, terapkanArahTeks } from './katex'

describe('renderLatex', () => {
  it('merender formula inline ke html katex', () => {
    const html = renderLatex('E=mc^2', false)
    expect(html).toContain('katex')
  })

  it('merender formula display mode ke html katex', () => {
    const html = renderLatex('\\frac{a}{b}', true)
    expect(html).toContain('katex-display')
  })
})

describe('renderMathInHtml', () => {
  it('mengganti $...$ dengan KaTeX inline', () => {
    const text = 'Hitunglah nilai dari $x + y = 10$ sekarang.'
    const result = renderMathInHtml(text)
    expect(result).toContain('katex')
    expect(result).not.toContain('$x + y = 10$')
  })

  it('mengganti $$...$$ dengan KaTeX display', () => {
    const text = 'Rumus Pythagoras: $$\\sqrt{a^2 + b^2}$$'
    const result = renderMathInHtml(text)
    expect(result).toContain('katex-display')
    expect(result).not.toContain('$$\\sqrt{a^2 + b^2}$$')
  })

  it('mengembalikan teks kosong jika input kosong', () => {
    expect(renderMathInHtml('')).toBe('')
  })

  it('tanda dolar untuk harga tetap tampil apa adanya, bukan rumus', () => {
    for (const teks of ['Harga $5 dan $10 per buah', 'Kurs US$100 setara Rp1.600.000, bukan US$200', 'Biaya ($5) lalu ($6)', '$5']) {
      const hasil = renderMathInHtml(teks)
      expect(hasil).toBe(teks)
      expect(hasil).not.toContain('katex')
    }
  })

  it('\\$ menghasilkan tanda dolar biasa dan tidak membuka rumus', () => {
    const hasil = renderMathInHtml('Bayar \\$5 lalu $x^2$ dan \\$7')
    expect(hasil).toContain('Bayar $5 lalu ')
    expect(hasil).toContain('katex')
    expect(hasil).toContain(' dan $7')
    expect(hasil).not.toContain('\\$')
  })

  it('rumus tetap dikenali berdampingan dengan harga di kalimat yang sama', () => {
    const hasil = renderMathInHtml('Harga $5 naik menjadi $x + 2$ rupiah')
    expect(hasil).toContain('Harga $5 naik menjadi ')
    expect(hasil).toContain('katex')
  })

  it('rumus dengan spasi di dalam pembatas tidak dianggap rumus', () => {
    expect(renderMathInHtml('a $ b $ c')).toBe('a $ b $ c')
  })
})


describe('decodeEntitasMath', () => {
  it('mengembalikan entitas HTML di dalam rumus sebelum dirender', () => {
    expect(decodeEntitasMath('a &lt; b &amp; c &gt; d')).toBe('a < b & c > d')
  })

  it('merender matriks yang pemisah kolomnya tersimpan sebagai &amp;', () => {
    const html = renderMathInHtml(String.raw`$$\begin{matrix} 1 &amp; 2 \\ 3 &amp; 4 \end{matrix}$$`)
    expect(html).toContain('katex-display')
    expect(html).not.toContain('&amp;amp;')
    expect(html).not.toContain('katex-error')
  })
})

describe('terapkanArahTeks', () => {
  it('memecah baris Arab dan Latin dalam satu paragraf agar tiap baris punya arah sendiri', () => {
    const html = terapkanArahTeks('<p>Perhatikan kalimat berikut!<br>هَذَا مَقْصَف نَظِيفٌ.<br>Arti kata ....</p>')
    expect(html).toContain('<span class="baris-bidi" dir="auto">Perhatikan kalimat berikut!</span>')
    expect(html).toContain('<span class="baris-bidi" dir="auto">هَذَا مَقْصَف نَظِيفٌ.</span>')
    expect(html).toContain('<p dir="auto">')
  })

  it('memberi dir="auto" pada setiap blok, kecuali yang sudah punya dir', () => {
    const html = terapkanArahTeks('<p>مرحبا</p><div dir="ltr">x</div><ul><li>كتاب</li></ul>')
    expect(html).toContain('<p dir="auto">')
    expect(html).toContain('<div dir="ltr">')
    expect(html).toContain('<li dir="auto">')
  })

  it('tidak mengubah teks tanpa huruf Arab/Ibrani', () => {
    const asli = '<p>Hitung 2 + 3<br>lalu jumlahkan</p><pre>kode</pre>'
    expect(terapkanArahTeks(asli)).toBe(asli)
  })
})
