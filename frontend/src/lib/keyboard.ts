/**
 * Menutup keyboard layar saat siswa mengetuk area kosong. Di HP, keyboard hanya menutup bila kolom ketik
 * kehilangan fokus, dan itu tidak terjadi otomatis ketika halaman diketuk.
 */

const BISA_DIKETIK = 'input:not([type="checkbox"]):not([type="radio"]):not([type="button"]), textarea, [contenteditable="true"]'
const INTERAKTIF = 'input, textarea, select, button, a, label, summary, [contenteditable="true"], [role="button"]'

/** Ketukan (bukan geser/scroll) yang jatuh di luar elemen interaktif harus menutup keyboard. */
export function perluTutupKeyboard(target: EventTarget | null, aktif: Element | null, geser: number): boolean {
  if (geser > 10) return false
  if (!(aktif instanceof HTMLElement) || !aktif.matches(BISA_DIKETIK)) return false
  return !(target instanceof Element && target.closest(INTERAKTIF))
}

/** Pasang pendengar ketukan pada dokumen; mengembalikan fungsi untuk melepasnya. */
export function pasangTutupKeyboardSaatKetuk(): () => void {
  let awal: { x: number; y: number } | null = null
  const turun = (e: PointerEvent) => {
    awal = { x: e.clientX, y: e.clientY }
  }
  const naik = (e: PointerEvent) => {
    const geser = awal ? Math.hypot(e.clientX - awal.x, e.clientY - awal.y) : 0
    awal = null
    if (perluTutupKeyboard(e.target, document.activeElement, geser)) (document.activeElement as HTMLElement).blur()
  }
  document.addEventListener('pointerdown', turun, { passive: true })
  document.addEventListener('pointerup', naik, { passive: true })
  return () => {
    document.removeEventListener('pointerdown', turun)
    document.removeEventListener('pointerup', naik)
  }
}
