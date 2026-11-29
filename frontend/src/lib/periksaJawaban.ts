export type StatusButir = 'benar' | 'sebagian' | 'salah' | 'kosong' | 'menunggu_koreksi'

/** Label dan warna lencana status butir pada halaman periksa jawaban. */
export function tampilanStatus(status: StatusButir | string): { teks: string; kelas: string } {
  switch (status) {
    case 'benar':
      return { teks: 'Benar', kelas: 'bg-emerald-100 text-emerald-800' }
    case 'sebagian':
      return { teks: 'Sebagian benar', kelas: 'bg-amber-100 text-amber-800' }
    case 'salah':
      return { teks: 'Salah', kelas: 'bg-red-100 text-red-800' }
    case 'menunggu_koreksi':
      return { teks: 'Menunggu koreksi', kelas: 'bg-sky-100 text-sky-800' }
    default:
      return { teks: 'Tidak dijawab', kelas: 'bg-slate-200 text-slate-700' }
  }
}

/** Kunci/jawaban benar-salah tersimpan sebagai B/S. */
export function labelBenarSalah(nilai: string | null | undefined): string {
  if (nilai === 'B') return 'Benar'
  if (nilai === 'S') return 'Salah'
  return 'Kosong'
}

/** Butir yang layak dicek ulang guru: salah, kosong, atau skor tersimpan tidak cocok dengan hitung ulang. */
export function perluPerhatian(butir: { status: string; tidak_sinkron: boolean }): boolean {
  return butir.tidak_sinkron || butir.status === 'salah' || butir.status === 'kosong' || butir.status === 'sebagian'
}
