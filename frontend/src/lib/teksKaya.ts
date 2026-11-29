/**
 * Kunci jawaban dan rubrik essay dulu berupa teks biasa, kini bisa berformat (pangkat, indeks, rumus, tabel).
 * Nilai lama tetap tampil benar: teks biasa di-escape dan baris barunya dipertahankan.
 */

const TAG_FORMAT = /<\/?(?:p|br|strong|em|u|sup|sub|mark|ul|ol|li|table|thead|tbody|tr|td|th|img|span|code|pre|h[1-6])\b/i
const TAG_BERBAHAYA = /<\s*(?:script|iframe|object|embed|style)\b|\son[a-z]+\s*=|javascript:/i

function escapeHtml(teks: string): string {
  return teks.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
}

/** Ubah kunci/rubrik (teks biasa lama atau HTML dari editor) menjadi HTML aman untuk ditampilkan atau disunting. */
export function teksKayaKeHtml(nilai: string | null | undefined): string {
  const teks = nilai ?? ''
  if (teks === '') return ''
  if (TAG_FORMAT.test(teks) && !TAG_BERBAHAYA.test(teks)) return teks
  return escapeHtml(teks).replace(/\r?\n/g, '<br>')
}

/** True bila isi editor benar-benar berisi sesuatu (bukan hanya tag kosong), termasuk gambar atau tabel. */
export function adaIsiTeksKaya(html: string): boolean {
  return html.replace(/<[^>]*>/g, '').replace(/&nbsp;/g, ' ').trim() !== '' || /<(img|audio|table)\b/i.test(html)
}
