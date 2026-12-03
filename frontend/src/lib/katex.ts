import katex from 'katex'

const cache = new Map<string, string>()

/**
 * Render LaTeX ke HTML KaTeX. Hasil di-cache di memori per ekspresi (NFR-FE-04).
 * Ekspresi yang tidak valid ditampilkan apa adanya sebagai teks (tidak melempar error ke UI).
 */
export function renderLatex(latex: string, displayMode = false): string {
  const key = `${displayMode ? 'd' : 'i'}:${latex}`
  const cached = cache.get(key)
  if (cached !== undefined) return cached

  const html = katex.renderToString(latex, {
    displayMode,
    throwOnError: false,
    output: 'htmlAndMathml',
    // Cegah perintah berbahaya seperti \href ke URL luar.
    trust: false
  })
  cache.set(key, html)
  return html
}

/**
 * Konten soal disanitasi di BE sehingga `&`, `<`, `>` di dalam rumus tersimpan sebagai entitas HTML.
 * KaTeX membutuhkan karakter aslinya (mis. `&` pemisah kolom matriks).
 */
export function decodeEntitasMath(math: string): string {
  return math.replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&')
}

const HURUF_RTL = /[֐-ࣿיִ-﷿ﹰ-﻿]/

/**
 * Arah tulis tiap paragraf ditentukan sendiri-sendiri: `dir="auto"` pada pembungkus hanya melihat huruf pertama
 * seluruh soal, sehingga baris Arab setelah kalimat Latin tetap rata kiri. Di sini setiap blok mendapat `dir="auto"`,
 * dan paragraf bertulisan Arab/Ibrani yang dipisah `<br>` dipecah per baris agar tiap baris mengikuti hurufnya sendiri.
 */
export function terapkanArahTeks(html: string): string {
  if (!HURUF_RTL.test(html)) return html

  const pecahBaris = html.replace(/<p(\s[^>]*)?>([\s\S]*?)<\/p>/gi, (utuh, atribut: string | undefined, isi: string) => {
    if (!/<br\s*\/?>/i.test(isi) || !HURUF_RTL.test(isi)) return utuh
    const baris = isi
      .split(/<br\s*\/?>/i)
      .map((b) => `<span class="baris-bidi" dir="auto">${b.trim() === '' ? '&#8203;' : b}</span>`)
      .join('')
    return `<p${atribut ?? ''}>${baris}</p>`
  })

  return pecahBaris.replace(/<(p|div|li|h[1-6]|blockquote)(\s[^>]*)?>/gi, (utuh, tag: string, atribut: string | undefined) =>
    /\sdir\s*=/i.test(atribut ?? '') ? utuh : `<${tag}${atribut ?? ''} dir="auto">`
  )
}

/**
 * Render semua rumus math inline ($...$) dan display ($$...$$) di dalam string HTML/teks,
 * serta memastikan path media relatif (/storage/...) mengarah ke backend host.
 */
export function renderMathInHtml(content: string): string {
  if (!content) return ''
  let result = terapkanArahTeks(content)

  // Normalisasi path relatif gambar/audio /storage/ ke backend host jika diperlukan
  const apiBase = (import.meta.env.VITE_API_BASE_URL || '').replace(/\/api\/v1\/?$/, '')
  if (apiBase) {
    result = result.replace(/<img([^>]+)src=["']\/(storage\/[^"']+)["']/gi, `<img$1src="${apiBase}/$2"`)
    result = result.replace(/<audio([^>]+)src=["']\/(storage\/[^"']+)["']/gi, `<audio$1src="${apiBase}/$2"`)
  }

  // `\$` adalah tanda dolar biasa (bukan pembuka rumus). Disimpan sementara agar tidak ikut dipasangkan.
  result = result.replace(/\\\$/g, DOLAR_BIASA)

  // 1. Display math: $$...$$
  result = result.replace(/\$\$([\s\S]+?)\$\$/g, (_, math) => {
    return renderLatex(pulihkanDolar(decodeEntitasMath(math), true).trim(), true)
  })
  // 2. Inline math: $...$ — pembuka harus langsung diikuti isi, penutup langsung setelah isi dan tidak
  // diikuti angka. Teks seperti "harga $5 dan $10" atau "US$100" dengan demikian tidak dianggap rumus.
  result = result.replace(/\$([^\s$](?:[^$]*?[^\s$])?)\$(?!\d)/g, (_, math) => {
    return renderLatex(pulihkanDolar(decodeEntitasMath(math), true).trim(), false)
  })

  return pulihkanDolar(result, false)
}

const DOLAR_BIASA = ''

/** Kembalikan `\$`: di dalam rumus tetap `\$` (dolar literal LaTeX), di teks biasa menjadi `$`. */
function pulihkanDolar(teks: string, dalamRumus: boolean): string {
  return teks.split(DOLAR_BIASA).join(dalamRumus ? '\\$' : '$')
}


