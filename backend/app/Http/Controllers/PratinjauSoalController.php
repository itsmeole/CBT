<?php

namespace App\Http\Controllers;

use App\Models\BankSoal;
use App\Models\GuruMapel;
use App\Models\Mapel;
use App\Models\OpsiSoal;
use App\Services\OtorisasiCbtService;
use App\Services\PenilaianService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Pratinjau tampilan siswa untuk seluruh bank soal sebuah mapel (Operator/Superadmin; Guru hanya mapel yang diampu), tanpa jadwal/peserta.
 * Bentuk keluaran sama dengan `ujian/soal`: kunci, rubrik, dan skor tidak pernah ikut terkirim.
 */
class PratinjauSoalController extends Controller
{
    public function __construct(private readonly OtorisasiCbtService $otorisasi) {}

    public function mapel(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = Mapel::query()
            ->when($user->role === 'guru', fn ($q) => $q->whereIn('id', GuruMapel::where('guru_id', $user->guru?->id ?? 0)->select('mapel_id')))
            ->withCount('bankSoal')
            ->orderBy('nama')
            ->get()
            ->filter(fn (Mapel $m) => $m->bank_soal_count > 0)
            ->map(fn (Mapel $m) => ['id' => $m->id, 'kode' => $m->kode, 'nama' => $m->nama, 'jumlah_soal' => $m->bank_soal_count])
            ->values();

        return response()->json(['data' => $data]);
    }

    public function soal(Request $request): JsonResponse
    {
        $request->validate(['mapel_id' => ['required', 'integer', 'exists:mapel,id']]);

        if ($request->user()->role === 'guru' && ! $this->otorisasi->bolehKelolaMapel($request->user(), $request->integer('mapel_id'))) {
            return response()->json(['error' => ['code' => 'FORBIDDEN', 'message' => 'Anda hanya dapat melihat pratinjau mapel yang Anda ampu.']], 403);
        }

        $hasil = [];
        $nomor = 1;

        BankSoal::with('opsiSoal')->where('mapel_id', $request->integer('mapel_id'))->orderBy('id')->get()
            ->each(function (BankSoal $soal) use (&$hasil, &$nomor): void {
                $opsi = $soal->opsiSoal->sortBy('urutan')->values();
                $format = fn ($daftar) => $daftar->map(fn ($o) => ['id' => $o->id, 'konten' => $o->konten])->values()->all();

                $hasil[] = [
                    'nomor' => $nomor++,
                    'soal_id' => $soal->id,
                    'tipe' => $soal->tipe,
                    'konten' => $soal->konten,
                    'jawaban_benar' => $this->jawabanBenar($soal, $opsi),
                    'opsi' => $soal->tipe === 'menjodohkan'
                        ? ['kiri' => $format($opsi->where('sisi', 'kiri')), 'kanan' => $format($opsi->where('sisi', 'kanan'))]
                        : $format($opsi),
                ];
            });

        return response()->json(['data' => $hasil]);
    }

    /**
     * Kunci dalam bentuk yang sama dengan jawaban di layar (id opsi), agar halaman pratinjau staf dapat
     * memberi umpan balik benar/salah langsung. Hanya untuk staf: tidak pernah dikirim ke siswa.
     *
     * @param  Collection<int, OpsiSoal>  $opsi
     * @return array<int|string, mixed>|string|int|null
     */
    private function jawabanBenar(BankSoal $soal, Collection $opsi): array|string|int|null
    {
        $kunci = $soal->kunci;
        $hurufOpsi = fn ($o): string => chr(64 + (int) $o->urutan);
        $huruf = fn (mixed $v): string => strtoupper(trim(is_array($v) ? (string) reset($v) : (string) $v));

        switch ($soal->tipe) {
            case 'pg':
                return $opsi->first(fn ($o): bool => $hurufOpsi($o) === $huruf($kunci))?->id;

            case 'pg_kompleks':
                $daftar = array_map($huruf, is_array($kunci) ? $kunci : []);

                return $opsi->filter(fn ($o): bool => in_array($hurufOpsi($o), $daftar, true))->pluck('id')->values()->all();

            case 'benar_salah':
                $hasil = [];
                foreach ($opsi as $o) {
                    $bs = PenilaianService::normalisasiBenarSalah(is_array($kunci) ? ($kunci[(string) $o->urutan] ?? null) : null);
                    if ($bs !== null) {
                        $hasil[(string) $o->id] = $bs === 'B' ? 'BENAR' : 'SALAH';
                    }
                }

                return $hasil;

            case 'menjodohkan':
                $kanan = $opsi->where('sisi', 'kanan');
                $hasil = [];
                foreach ($opsi->where('sisi', 'kiri') as $o) {
                    $label = is_array($kunci) ? ($kunci[(string) $o->urutan] ?? null) : null;
                    $pasangan = $label === null ? null : $kanan->first(fn ($k): bool => chr(96 + (int) $k->urutan) === strtolower(trim((string) $label)));
                    if ($pasangan) {
                        $hasil[(string) $o->id] = $pasangan->id;
                    }
                }

                return $hasil;

            default:
                return is_string($kunci) && $kunci !== '' ? $kunci : null;
        }
    }
}
