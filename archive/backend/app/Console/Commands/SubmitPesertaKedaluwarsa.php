<?php

namespace App\Console\Commands;

use App\Services\PengerjaanUjianService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('app:submit-peserta-kedaluwarsa')]
#[Description('Submit peserta ujian yang waktu servernya telah habis.')]
class SubmitPesertaKedaluwarsa extends Command
{
    public function handle(PengerjaanUjianService $layanan): int
    {
        $layanan->submitKedaluwarsa();

        return self::SUCCESS;
    }
}
