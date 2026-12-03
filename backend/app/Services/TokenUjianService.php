<?php

namespace App\Services;

use App\Models\SesiRuang;
use App\Models\TokenUjian;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

class TokenUjianService
{
    /**
     * Sesi lain yang memakai ruang, tanggal, dan jam yang sama (mis. beberapa mapel/tingkat diujikan bersamaan
     * di satu ruang), termasuk sesi itu sendiri. Mereka berbagi satu token agar pengawas cukup satu kode per ruang.
     *
     * @return Collection<int, SesiRuang>
     */
    public function sesiSerumpun(SesiRuang $sesi): Collection
    {
        $tanggal = $sesi->jadwalUjian?->tanggal;
        if (! $tanggal) {
            return new Collection([$sesi]);
        }

        return SesiRuang::query()
            ->where('ruang_id', $sesi->ruang_id)
            ->where('jam_mulai', $sesi->jam_mulai)
            ->where('jam_akhir', $sesi->jam_akhir)
            ->whereHas('jadwalUjian', fn ($q) => $q->whereDate('tanggal', $tanggal))
            ->get();
    }

    /**
     * Buat token aktif untuk sesi ruang. Bila sesi serumpun sudah punya token aktif, kodenya dipakai bersama.
     */
    public function buat(SesiRuang $sesi, User $pembuat): TokenUjian
    {
        $kodeBersama = TokenUjian::query()
            ->where('aktif', true)
            ->whereIn('sesi_ruang_id', $this->sesiSerumpun($sesi)->pluck('id')->reject(fn ($id) => $id === $sesi->id))
            ->latest('id')
            ->value('kode');

        return TokenUjian::create([
            'sesi_ruang_id' => $sesi->id,
            'kode' => $kodeBersama ?? $this->kodeUnik(),
            'aktif' => true,
            'dibuat_oleh' => $pembuat->id,
        ]);
    }

    /**
     * Ganti token: kode lama dinonaktifkan di semua sesi serumpun dan satu kode baru dipakai bersama.
     * Mengembalikan token baru milik $sesi.
     */
    public function buatBaru(SesiRuang $sesi, User $pembuat): TokenUjian
    {
        $sesiIds = $this->sesiSerumpun($sesi)->pluck('id')->push($sesi->id)->unique();
        TokenUjian::whereIn('sesi_ruang_id', $sesiIds)->update(['aktif' => false]);

        $kode = $this->kodeUnik();
        $milikSesi = null;
        foreach ($sesiIds as $id) {
            $token = TokenUjian::create(['sesi_ruang_id' => $id, 'kode' => $kode, 'aktif' => true, 'dibuat_oleh' => $pembuat->id]);
            if ($id === $sesi->id) {
                $milikSesi = $token;
            }
        }

        return $milikSesi;
    }

    /**
     * Token 6 karakter huruf kapital dan angka tanpa karakter ambigu (0, O, 1, I).
     */
    public function kodeUnik(): string
    {
        $karakter = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
        do {
            $kode = '';
            for ($i = 0; $i < 6; $i++) {
                $kode .= $karakter[random_int(0, strlen($karakter) - 1)];
            }
        } while (TokenUjian::where('kode', $kode)->where('aktif', true)->exists());

        return $kode;
    }
}
