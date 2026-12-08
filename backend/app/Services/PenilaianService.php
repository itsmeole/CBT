<?php

namespace App\Services;

use App\Jobs\ProsesPenilaianPeserta;
use App\Models\BankSoal;
use App\Models\JadwalUjian;
use App\Models\JawabanSiswa;
use App\Models\Nilai;
use App\Models\PesertaUjian;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class PenilaianService
{
    /**
     * Bentuk baku jawaban/kunci benar-salah: 'B' atau 'S' (null bila tidak dikenali).
     * Menerima B/S, BENAR/SALAH, TRUE/FALSE, dan 1/0 agar data lama maupun input dari tempat berbeda tetap sebanding.
     */
    public static function normalisasiBenarSalah(mixed $nilai): ?string
    {
        if (is_bool($nilai)) {
            return $nilai ? 'B' : 'S';
        }
        $teks = strtoupper(trim((string) $nilai));

        return match ($teks) {
            'B', 'BENAR', 'TRUE', '1' => 'B',
            'S', 'SALAH', 'FALSE', '0' => 'S',
            default => null,
        };
    }

    /**
     * @param  int|null  $jumlahOpsi  Jumlah opsi soal (dipakai PG kompleks untuk menghitung pengecoh);
     *                                bila null diperkirakan dari huruf opsi tertinggi pada kunci dan jawaban.
     */
    public function hitungSkorSoal(string $tipe, mixed $jawaban, mixed $kunci, string|int|float $bobot, ?int $jumlahOpsi = null): string
    {
        $bobotSatuan = $this->keSatuanDesimal($bobot);
        if ($bobotSatuan <= 0) {
            return '0.00';
        }

        switch ($tipe) {
            case 'pg':
                if ($jawaban === null || $jawaban === '' || $kunci === null || $kunci === '') {
                    return '0.00';
                }

                return (string) $jawaban === (string) $kunci ? $this->dariSatuanDesimal($bobotSatuan) : '0.00';

            case 'pg_kompleks':
                return $this->dariSatuanDesimal($this->hitungPgKompleks($jawaban, $kunci, $bobotSatuan, $jumlahOpsi));

            case 'benar_salah':
                if (! is_array($jawaban) || ! is_array($kunci) || $kunci === []) {
                    return '0.00';
                }

                $benar = 0;
                foreach ($kunci as $key => $expected) {
                    $dijawab = self::normalisasiBenarSalah($jawaban[$key] ?? null);
                    if ($dijawab !== null && $dijawab === self::normalisasiBenarSalah($expected)) {
                        $benar++;
                    }
                }

                return $this->dariSatuanDesimal($this->hitungBagian($bobotSatuan, $benar, count($kunci)));

            case 'menjodohkan':
                if (! is_array($jawaban) || ! is_array($kunci) || $kunci === []) {
                    return '0.00';
                }

                $pasanganBenar = 0;
                foreach ($kunci as $premis => $expectedRespons) {
                    if (isset($jawaban[$premis]) && (string) $jawaban[$premis] === (string) $expectedRespons) {
                        $pasanganBenar++;
                    }
                }

                return $this->dariSatuanDesimal($this->hitungBagian($bobotSatuan, $pasanganBenar, count($kunci)));

            case 'essay':
                $nilaiManual = is_numeric($jawaban) ? $this->keSatuanDesimal($jawaban) : 0;

                return $this->dariSatuanDesimal(min($bobotSatuan, max(0, $nilaiManual)));

            default:
                return '0.00';
        }
    }

    /**
     * Poin maksimal setiap butir soal pada sebuah jadwal.
     *
     * Mode `total_tipe`: bobot tipe adalah jatah total tipe itu dan dibagi rata ke semua butir bertipe sama
     * (sisa pembulatan 0,01 poin dibagikan ke butir berurutan id terkecil), sehingga jumlah seluruhnya tepat
     * sama dengan jumlah bobot. Mode `per_butir` (jadwal lama): setiap butir bernilai bobot tipenya.
     *
     * @param  iterable<BankSoal>  $soalList
     * @return array<int, string> id soal => poin maksimal (mis. "6.67")
     */
    public function bobotPerSoal(JadwalUjian $jadwal, iterable $soalList): array
    {
        $bobotSnapshot = $jadwal->bobot_snapshot ?? [];
        $perTipe = [];
        foreach ($soalList as $soal) {
            $perTipe[$soal->tipe][] = (int) $soal->id;
        }

        $hasil = [];
        foreach ($perTipe as $tipe => $ids) {
            sort($ids);
            $bobot = $this->keSatuanDesimal($bobotSnapshot[$tipe] ?? '1.00');
            if (($jadwal->bobot_mode ?? 'per_butir') === 'total_tipe') {
                $jumlah = count($ids);
                $dasar = intdiv($bobot, $jumlah);
                $sisa = $bobot % $jumlah;
                foreach ($ids as $urutan => $id) {
                    $hasil[$id] = $this->dariSatuanDesimal($dasar + ($urutan < $sisa ? 1 : 0));
                }
            } else {
                foreach ($ids as $id) {
                    $hasil[$id] = $this->dariSatuanDesimal($bobot);
                }
            }
        }

        return $hasil;
    }

    /**
     * Hitung nilai peserta yang sudah selesai saat itu juga, tanpa bergantung pada worker antrean. Bila gagal,
     * kesalahan dilaporkan dan penilaian diantrekan sebagai cadangan, sehingga pengumpulan ujian tidak ikut gagal.
     */
    public function nilaiSekarang(int $pesertaId): bool
    {
        try {
            DB::transaction(function () use ($pesertaId): void {
                $peserta = PesertaUjian::query()->whereKey($pesertaId)->lockForUpdate()->first();
                if ($peserta && $peserta->status === 'selesai') {
                    $this->nilaiPeserta($peserta);
                }
            });

            return true;
        } catch (\Throwable $e) {
            report($e);
            ProsesPenilaianPeserta::dispatch($pesertaId)->afterCommit();

            return false;
        }
    }

    /**
     * Pulihkan peserta berstatus selesai yang belum punya nilai (mis. penilaian tertahan di antrean).
     *
     * @param  array<int, int>  $sesiIds
     */
    public function nilaiYangBelumDihitung(array $sesiIds): int
    {
        $pesertaIds = PesertaUjian::query()
            ->whereIn('sesi_ruang_id', $sesiIds)
            ->where('status', 'selesai')
            ->whereDoesntHave('nilai')
            ->pluck('id');

        return $pesertaIds->filter(fn (int $id): bool => $this->nilaiSekarang($id))->count();
    }

    public function nilaiPeserta(PesertaUjian $peserta): Nilai
    {
        $jadwal = $peserta->sesiRuang->jadwalUjian;
        $soalIds = $jadwal->soal_snapshot
            ?? $jadwal->paketSoal->items()->pluck('bank_soal_id')->all();
        $soalList = BankSoal::whereIn('id', $soalIds)->withCount('opsiSoal')->get();
        $bobotPerSoal = $this->bobotPerSoal($jadwal, $soalList);
        $tipeSoal = ['pg', 'pg_kompleks', 'benar_salah', 'menjodohkan', 'essay'];
        $skorPerTipe = array_fill_keys($tipeSoal, 0);
        $maksimalPerTipe = $skorPerTipe;
        $adaEssayBelumKoreksi = false;
        $jawabanMap = $peserta->jawaban()->get()->keyBy('bank_soal_id');

        foreach ($soalList as $soal) {
            $tipe = $soal->tipe;
            $bobot = $bobotPerSoal[$soal->id];
            $bobotSatuan = $this->keSatuanDesimal($bobot);
            $maksimalPerTipe[$tipe] += $bobotSatuan;
            $jawabanRecord = $jawabanMap->get($soal->id);

            if ($tipe === 'essay') {
                if (! $jawabanRecord) {
                    $jawabanRecord = JawabanSiswa::create([
                        'peserta_ujian_id' => $peserta->id,
                        'bank_soal_id' => $soal->id,
                        'jawaban' => null,
                        'client_seq' => 0,
                        'skor' => '0.00',
                    ]);
                    $jawabanMap->put($soal->id, $jawabanRecord);
                }

                if ($jawabanRecord && $jawabanRecord->dikoreksi_oleh !== null) {
                    $skor = $this->keSatuanDesimal($jawabanRecord->skor);
                } else {
                    $skor = 0;
                    $adaEssayBelumKoreksi = true;
                }
            } else {
                $skor = $this->keSatuanDesimal($this->hitungSkorSoal(
                    $tipe,
                    $jawabanRecord?->jawaban,
                    $soal->kunci,
                    $bobot,
                    (int) $soal->opsi_soal_count
                ));

                if ($jawabanRecord) {
                    $jawabanRecord->skor = $this->dariSatuanDesimal($skor);
                    $jawabanRecord->save();
                }
            }

            $skorPerTipe[$tipe] += $skor;
        }

        $totalSkor = array_sum($skorPerTipe);
        $totalMaksimal = array_sum($maksimalPerTipe);
        $nilaiAkhir = $totalMaksimal > 0
            ? $this->dariSatuanDesimal($this->hitungBagian($totalSkor * 10000, 1, $totalMaksimal))
            : '0.00';
        $skorPerTipeDesimal = array_map(fn (int $skor): string => $this->dariSatuanDesimal($skor), $skorPerTipe);

        return Nilai::updateOrCreate(
            ['peserta_ujian_id' => $peserta->id],
            [
                'skor_per_tipe' => $skorPerTipeDesimal,
                'total' => $this->dariSatuanDesimal($totalSkor),
                'maksimal' => $this->dariSatuanDesimal($totalMaksimal),
                'nilai_akhir' => $nilaiAkhir,
                'status' => $adaEssayBelumKoreksi ? 'menunggu_koreksi' : 'final',
            ]
        );
    }

    /**
     * Siapkan peta soal dan bobot per jadwal dalam jumlah query konstan (menghindari N+1 di monitoring).
     *
     * @param  iterable<JadwalUjian>  $jadwalList
     * @return array<int, array{soal: \Illuminate\Support\Collection<int, BankSoal>, bobot: array<int, string>}>
     */
    public function siapkanKonteksPenilaianJadwal(iterable $jadwalList): array
    {
        $unik = [];
        foreach ($jadwalList as $jadwal) {
            if ($jadwal instanceof JadwalUjian) {
                $unik[$jadwal->id] = $jadwal;
            }
        }

        if ($unik === []) {
            return [];
        }

        $soalIdsPerJadwal = [];
        $semuaSoalIds = [];
        $tanpaSnapshot = [];

        foreach ($unik as $jadwalId => $jadwal) {
            if (is_array($jadwal->soal_snapshot) && $jadwal->soal_snapshot !== []) {
                $ids = array_map('intval', $jadwal->soal_snapshot);
                $soalIdsPerJadwal[$jadwalId] = $ids;
                foreach ($ids as $id) {
                    $semuaSoalIds[$id] = true;
                }
            } else {
                $tanpaSnapshot[] = $jadwal;
            }
        }

        if ($tanpaSnapshot !== []) {
            $paketIds = array_values(array_unique(array_filter(array_map(
                fn (JadwalUjian $j): ?int => $j->paket_soal_id,
                $tanpaSnapshot
            ))));
            $itemsByPaket = $paketIds !== []
                ? DB::table('paket_soal_items')
                    ->whereIn('paket_soal_id', $paketIds)
                    ->get(['paket_soal_id', 'bank_soal_id'])
                    ->groupBy('paket_soal_id')
                : collect();

            foreach ($tanpaSnapshot as $jadwal) {
                $ids = $itemsByPaket->get($jadwal->paket_soal_id, collect())
                    ->pluck('bank_soal_id')
                    ->map(fn ($id): int => (int) $id)
                    ->all();
                $soalIdsPerJadwal[$jadwal->id] = $ids;
                foreach ($ids as $id) {
                    $semuaSoalIds[$id] = true;
                }
            }
        }

        $soalById = $semuaSoalIds !== []
            ? BankSoal::query()
                ->whereIn('id', array_keys($semuaSoalIds))
                ->withCount('opsiSoal')
                ->get()
                ->keyBy('id')
            : collect();

        $konteks = [];
        foreach ($unik as $jadwalId => $jadwal) {
            $soalList = collect($soalIdsPerJadwal[$jadwalId] ?? [])
                ->map(fn (int $id) => $soalById->get($id))
                ->filter()
                ->values();
            $konteks[$jadwalId] = [
                'soal' => $soalList,
                'bobot' => $this->bobotPerSoal($jadwal, $soalList),
            ];
        }

        return $konteks;
    }

    /**
     * Hitung nilai sementara peserta secara read-only (tidak mengubah database) berdasarkan jawaban yang sudah masuk.
     *
     * @param  iterable<BankSoal>  $soalList
     * @param  array<int, string>  $bobotPerSoal
     */
    public function hitungNilaiSementara(PesertaUjian $peserta, iterable $soalList, array $bobotPerSoal): string
    {
        $jawabanMap = $peserta->relationLoaded('jawaban')
            ? $peserta->jawaban->keyBy('bank_soal_id')
            : $peserta->jawaban()->get()->keyBy('bank_soal_id');

        $totalSkor = 0;
        $totalMaksimal = 0;

        foreach ($soalList as $soal) {
            $tipe = $soal->tipe;
            $bobot = $bobotPerSoal[$soal->id] ?? '0.00';
            $bobotSatuan = $this->keSatuanDesimal($bobot);
            $totalMaksimal += $bobotSatuan;
            $jawabanRecord = $jawabanMap->get($soal->id);

            if ($tipe === 'essay') {
                $skor = ($jawabanRecord && $jawabanRecord->dikoreksi_oleh !== null)
                    ? $this->keSatuanDesimal($jawabanRecord->skor)
                    : 0;
            } else {
                $skor = $this->keSatuanDesimal($this->hitungSkorSoal(
                    $tipe,
                    $jawabanRecord?->jawaban,
                    $soal->kunci,
                    $bobot,
                    (int) ($soal->opsi_soal_count ?? 0)
                ));
            }

            $totalSkor += $skor;
        }

        return $totalMaksimal > 0
            ? $this->dariSatuanDesimal($this->hitungBagian($totalSkor * 10000, 1, $totalMaksimal))
            : '0.00';
    }

    /**
     * Peserta yang tidak pernah memulai ujian (belum masuk atau hanya menunggu) dan sesinya sudah berakhir
     * dinilai 0 pada rekap, tanpa membuat catatan nilai. Mengembalikan null bila peserta tidak termasuk kelompok ini.
     *
     * @return array{total: string, maksimal: string, nilai_akhir: string}|null
     */
    public function nilaiTidakMengerjakan(PesertaUjian $peserta, ?string $maksimal = null, ?Carbon $sekarang = null): ?array
    {
        if ($peserta->nilai !== null || ! in_array($peserta->status, ['belum_login', 'menunggu'], true)) {
            return null;
        }

        $sesi = $peserta->sesiRuang;
        $jadwal = $sesi?->jadwalUjian;
        if (! $sesi || ! $jadwal) {
            return null;
        }

        $akhir = Carbon::parse($jadwal->tanggal->format('Y-m-d').' '.$sesi->jam_akhir, 'Asia/Jakarta');
        if (($sekarang ?? Carbon::now('Asia/Jakarta'))->lessThan($akhir)) {
            return null;
        }

        return ['total' => '0.00', 'maksimal' => $maksimal ?? $this->maksimalJadwal($jadwal), 'nilai_akhir' => '0.00'];
    }

    public function maksimalJadwal(JadwalUjian $jadwal): string
    {
        $soalIds = $jadwal->soal_snapshot ?? $jadwal->paketSoal?->items()->pluck('bank_soal_id')->all() ?? [];
        $bobot = $this->bobotPerSoal($jadwal, BankSoal::whereIn('id', $soalIds)->get());

        return $this->dariSatuanDesimal(array_sum(array_map(fn (string $b): int => $this->keSatuanDesimal($b), $bobot)));
    }

    public function nilaiKeSatuanDesimal(string|int|float $nilai): int
    {
        return $this->keSatuanDesimal($nilai);
    }

    private function keSatuanDesimal(string|int|float $nilai): int
    {
        $nilai = trim((string) $nilai);
        if (! preg_match('/^(-?)(\d+)(?:\.(\d+))?$/', $nilai, $bagian)) {
            return 0;
        }

        $desimal = str_pad(substr($bagian[3] ?? '', 0, 2), 2, '0');
        $satuan = ((int) $bagian[2] * 100) + (int) $desimal;
        if (isset($bagian[3][2]) && (int) $bagian[3][2] >= 5) {
            $satuan++;
        }

        return ($bagian[1] ?? '') === '-' ? -$satuan : $satuan;
    }

    private function dariSatuanDesimal(int $satuan): string
    {
        $tanda = $satuan < 0 ? '-' : '';
        $satuan = abs($satuan);

        return sprintf('%s%d.%02d', $tanda, intdiv($satuan, 100), $satuan % 100);
    }

    /**
     * Nilai sebagian PG kompleks: max(0, benar/jumlah_kunci − salah/jumlah_pengecoh) × bobot (satuan 0,01).
     * Rumus dihitung dengan bilangan bulat: (benar×pengecoh − salah×kunci) / (kunci×pengecoh).
     */
    private function hitungPgKompleks(mixed $jawaban, mixed $kunci, int $bobotSatuan, ?int $jumlahOpsi): int
    {
        if (! is_array($jawaban) || ! is_array($kunci) || $jawaban === [] || $kunci === []) {
            return 0;
        }

        $normal = fn (mixed $v): string => strtoupper(trim((string) $v));
        $dipilih = array_values(array_unique(array_map($normal, $jawaban)));
        $kunciList = array_values(array_unique(array_map($normal, $kunci)));

        if ($jumlahOpsi === null) {
            $tertinggi = 0;
            foreach (array_merge($dipilih, $kunciList) as $label) {
                if (preg_match('/^[A-Z]$/', $label)) {
                    $tertinggi = max($tertinggi, ord($label) - 64);
                }
            }
            $jumlahOpsi = $tertinggi;
        }

        $jumlahKunci = count($kunciList);
        $benar = count(array_intersect($dipilih, $kunciList));
        $salah = count($dipilih) - $benar;
        $pengecoh = max(1, $jumlahOpsi - $jumlahKunci);

        $pembilang = $benar * $pengecoh - $salah * $jumlahKunci;

        return $this->hitungBagian($bobotSatuan, $pembilang, $jumlahKunci * $pengecoh);
    }

    private function hitungBagian(int $jumlahSatuan, int $pembilang, int $penyebut): int
    {
        if ($penyebut <= 0 || $pembilang <= 0) {
            return 0;
        }

        $hasil = $jumlahSatuan * $pembilang;
        $satuan = intdiv($hasil, $penyebut);
        if (($hasil % $penyebut) * 2 >= $penyebut) {
            $satuan++;
        }

        return $satuan;
    }
}
