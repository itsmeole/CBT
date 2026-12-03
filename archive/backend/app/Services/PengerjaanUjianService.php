<?php

namespace App\Services;

use App\Events\PesertaStatusChanged;
use App\Events\PesertaSubmitted;
use App\Events\UjianDimulai;
use App\Events\WaktuHabis;
use App\Models\BankSoal;
use App\Models\JadwalUjian;
use App\Models\LogAktivitas;
use App\Models\PesertaUjian;
use App\Models\SesiRuang;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Memulai pengerjaan seorang peserta: mengacak urutan soal dan opsi secara deterministik untuk peserta itu.
 */
class PengerjaanUjianService
{
    /** Urutan tipe soal saat siswa mengerjakan ujian. */
    private const URUTAN_TIPE = ['pg', 'pg_kompleks', 'benar_salah', 'menjodohkan', 'essay'];

    /**
     * Waktu selesai pengerjaan: durasi ujian dari waktu mulai, dibatasi jam akhir sesi.
     */
    public function waktuSelesaiSesi(SesiRuang $sesi, JadwalUjian $jadwal, Carbon $waktuMulai): Carbon
    {
        $batasSesi = Carbon::parse(
            $jadwal->tanggal->format('Y-m-d').' '.$sesi->jam_akhir,
            'Asia/Jakarta'
        )->setTimezone($waktuMulai->timezone);

        return $waktuMulai->copy()->addMinutes($jadwal->durasi_menit)->min($batasSesi);
    }

    /** Apakah jam akhir sesi sudah lewat (zona Asia/Jakarta). */
    public function sesiBerakhir(SesiRuang $sesi, JadwalUjian $jadwal, ?Carbon $sekarang = null): bool
    {
        $akhir = Carbon::parse($jadwal->tanggal->format('Y-m-d').' '.$sesi->jam_akhir, 'Asia/Jakarta');

        return ($sekarang ?? Carbon::now('Asia/Jakarta'))->greaterThanOrEqualTo($akhir);
    }

    /**
     * Mengirim otomatis peserta yang waktunya habis (mengerjakan/terkunci). Dipakai penjadwal dan juga dipanggil
     * saat pemantauan/rekap dibuka, sehingga status tetap benar walau cron server belum aktif.
     *
     * @param  array<int, int>|null  $sesiIds  batasi pada sesi tertentu; null = semua
     */
    public function submitKedaluwarsa(?array $sesiIds = null): int
    {
        $pesertaIds = PesertaUjian::query()
            ->whereIn('status', ['mengerjakan', 'terkunci'])
            ->whereNotNull('waktu_selesai')
            ->where('waktu_selesai', '<=', now())
            ->when($sesiIds !== null, fn ($q) => $q->whereIn('sesi_ruang_id', $sesiIds))
            ->pluck('id');

        $auditLog = app(AuditLogService::class);
        $jumlah = 0;
        foreach ($pesertaIds as $pesertaId) {
            $sesiRuangId = DB::transaction(function () use ($pesertaId, $auditLog): ?int {
                $peserta = PesertaUjian::query()->whereKey($pesertaId)->lockForUpdate()->first();

                if (! $peserta || ! in_array($peserta->status, ['mengerjakan', 'terkunci'], true) || ! $peserta->waktu_selesai || $peserta->waktu_selesai->isFuture()) {
                    return null;
                }

                $peserta->update(['status' => 'selesai']);
                $auditLog->record(null, 'ujian.dikirim_otomatis', 'peserta_ujian', (int) $pesertaId, ['alasan' => 'waktu_habis']);

                return $peserta->sesi_ruang_id;
            });

            if ($sesiRuangId) {
                $jumlah++;
                app(PenilaianService::class)->nilaiSekarang((int) $pesertaId);
                event(new PesertaStatusChanged((int) $pesertaId, $sesiRuangId, 'selesai'));
                event(new PesertaSubmitted((int) $pesertaId, $sesiRuangId));
                event(new WaktuHabis((int) $pesertaId));
            }
        }

        return $jumlah;
    }

    /**
     * Versi berkala untuk dipanggil dari permintaan biasa (mis. polling siswa): paling sering sekali tiap 20 detik
     * untuk seluruh server, sehingga ujian tetap ditutup otomatis walau cron/penjadwal belum aktif.
     */
    public function submitKedaluwarsaBerkala(): void
    {
        if (Cache::add('submit-kedaluwarsa-berkala', 1, 20)) {
            $this->submitKedaluwarsa();
        }
    }

    /**
     * Sesi dianggap sudah dimulai bila ada peserta di sesi itu yang sudah mulai, atau operator telah menekan
     * Mulai Serentak (jadwal ini) / Mulai Ruang (sesi ini) pada jendela waktu sesi, walau tidak ada siswa siap
     * di ruang ini saat itu, sehingga siswa yang masuk belakangan tidak terjebak di ruang tunggu.
     */
    public function sesiSudahDimulaiOperator(SesiRuang $sesi, JadwalUjian $jadwal): bool
    {
        if (PesertaUjian::where('sesi_ruang_id', $sesi->id)->whereNotNull('waktu_mulai')->exists()) {
            return true;
        }

        $bukaSesi = Carbon::parse($jadwal->tanggal->format('Y-m-d').' '.$sesi->jam_mulai, 'Asia/Jakarta')
            ->setTimezone(config('app.timezone'));

        return LogAktivitas::query()
            ->where('created_at', '>=', $bukaSesi)
            ->where(fn ($q) => $q
                ->where(fn ($x) => $x->where('aksi', 'ujian.mulai_serentak')->where('target_type', 'jadwal_ujian')->where('target_id', $jadwal->id))
                ->orWhere(fn ($x) => $x->where('aksi', 'ujian.mulai_sesi')->where('target_type', 'sesi_ruang')->where('target_id', $sesi->id)))
            ->exists();
    }

    /**
     * Peserta yang baru masuk (menunggu) setelah ujian pada sesinya dimulai langsung dimasukkan ke pengerjaan,
     * tanpa menunggu operator menekan Mulai lagi. Sesi dianggap sudah dimulai bila ada peserta lain yang sudah
     * mulai mengerjakan. Mengembalikan true bila peserta dimulai.
     */
    public function mulaiBilaSesiSudahBerjalan(PesertaUjian $peserta): bool
    {
        if ($peserta->status !== 'menunggu') {
            return false;
        }

        $sesi = SesiRuang::with('jadwalUjian.paketSoal.items')->find($peserta->sesi_ruang_id);
        $jadwal = $sesi?->jadwalUjian;
        if (! $sesi || ! $jadwal || ! $this->sesiSudahDimulaiOperator($sesi, $jadwal)) {
            return false;
        }

        $now = Carbon::now();
        $waktuSelesai = $this->waktuSelesaiSesi($sesi, $jadwal, $now);
        $soalIds = $jadwal->soal_snapshot ?? $jadwal->paketSoal?->items->pluck('bank_soal_id')->all() ?? [];
        $soal = BankSoal::with('opsiSoal')->whereIn('id', $soalIds)->get();
        if ($waktuSelesai->lessThanOrEqualTo($now) || $soal->isEmpty()) {
            return false;
        }

        $dimulai = DB::transaction(function () use ($peserta, $soal, $now, $waktuSelesai): bool {
            $terkunci = PesertaUjian::query()->whereKey($peserta->id)->lockForUpdate()->first();
            if (! $terkunci || $terkunci->status !== 'menunggu') {
                return false;
            }

            $this->mulai($terkunci, $soal, $now, $waktuSelesai);
            app(AuditLogService::class)->record(null, 'ujian.mulai_otomatis_terlambat', 'peserta_ujian', $terkunci->id, ['sesi_ruang_id' => $terkunci->sesi_ruang_id]);

            return true;
        });

        if ($dimulai) {
            $peserta->refresh();
            event(new PesertaStatusChanged($peserta->id, $peserta->sesi_ruang_id, 'mengerjakan'));
            event(new UjianDimulai($peserta->id, $waktuSelesai->toIso8601String()));
        }

        return $dimulai;
    }

    /**
     * @param  Collection<int, BankSoal>  $soalCollection  soal beserta relasi opsiSoal
     */
    public function mulai(PesertaUjian $peserta, Collection $soalCollection, Carbon $now, Carbon $waktuSelesai): void
    {
        // Urutan soal: dikelompokkan per tipe (PG, PG kompleks, benar/salah, menjodohkan, essay),
        // lalu diacak di dalam tiap tipe agar siswa tidak mengerjakan tipe yang bercampur.
        $shuffledSoal = collect(self::URUTAN_TIPE)
            ->flatMap(fn (string $tipe) => $soalCollection->where('tipe', $tipe)->shuffle())
            ->values();
        $urutanSoalIds = $shuffledSoal->pluck('id')->values()->toArray();

        // Acak urutan opsi per soal
        $urutanOpsiMap = [];
        foreach ($shuffledSoal as $soal) {
            if ($soal->opsiSoal && $soal->opsiSoal->isNotEmpty()) {
                $mapping = [];
                if ($soal->tipe === 'menjodohkan') {
                    $kiri = $soal->opsiSoal->where('sisi', 'kiri');
                    $kanan = $soal->opsiSoal->where('sisi', 'kanan')->shuffle();
                    $kiriIds = $kiri->map(function ($opsi) use (&$mapping): string {
                        $id = (string) Str::uuid();
                        $mapping[$id] = ['id' => $opsi->id, 'answer' => (string) $opsi->urutan];

                        return $id;
                    })->values()->all();
                    $kananIds = $kanan->map(function ($opsi) use (&$mapping): string {
                        $id = (string) Str::uuid();
                        $mapping[$id] = ['id' => $opsi->id, 'answer' => chr(96 + (int) $opsi->urutan)];

                        return $id;
                    })->values()->all();
                    $urutanOpsiMap[$soal->id] = ['kiri' => $kiriIds, 'kanan' => $kananIds, 'options' => $mapping];
                } else {
                    $order = $soal->opsiSoal->shuffle()->map(function ($opsi) use (&$mapping, $soal): string {
                        $id = (string) Str::uuid();
                        $mapping[$id] = [
                            'id' => $opsi->id,
                            'answer' => $soal->tipe === 'benar_salah'
                                ? (string) $opsi->urutan
                                : chr(64 + (int) $opsi->urutan),
                        ];

                        return $id;
                    })->values()->all();
                    $urutanOpsiMap[$soal->id] = ['order' => $order, 'options' => $mapping];
                }
            }
        }

        $peserta->update([
            'status' => 'mengerjakan',
            'hadir' => true,
            'waktu_mulai' => $now,
            'waktu_selesai' => $waktuSelesai,
            'urutan_soal' => $urutanSoalIds,
            'urutan_opsi' => $urutanOpsiMap,
        ]);
    }
}
