<?php

namespace Tests\Feature;

use App\Models\BankSoal;
use App\Models\Guru;
use App\Models\Mapel;
use App\Models\User;
use App\Services\WordSoalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;
use ZipArchive;

/**
 * Format teks di dokumen Word (pangkat, indeks, sorotan, huruf kode) dibawa ke soal sebagai HTML.
 */
class WordFormatTest extends TestCase
{
    use RefreshDatabase;

    private function buatDocx(string $bodyXml): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'fmt').'.docx';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8"?>'
            .'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"'
            .' xmlns:m="http://schemas.openxmlformats.org/officeDocument/2006/math"><w:body>'.$bodyXml.'</w:body></w:document>');
        $zip->close();

        return new UploadedFile($path, 'soal.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', null, true);
    }

    private function p(string ...$run): string
    {
        return '<w:p>'.implode('', $run).'</w:p>';
    }

    private function r(string $teks, string $properti = ''): string
    {
        return '<w:r>'.($properti === '' ? '' : '<w:rPr>'.$properti.'</w:rPr>').'<w:t xml:space="preserve">'.$teks.'</w:t></w:r>';
    }

    /** @return array<string, mixed> */
    private function preview(string $bodyXml): array
    {
        $file = $this->buatDocx($bodyXml);
        $hasil = (new WordSoalService)->preview($file);
        @unlink($file->getRealPath());

        return $hasil;
    }

    private function soalPg(string $teksXml, string ...$opsiXml): string
    {
        $isi = $this->p($this->r('[SOAL]')).$this->p($this->r('TIPE: PG')).$teksXml;
        foreach ($opsiXml as $i => $xml) {
            $isi .= $xml;
        }

        return $isi.$this->p($this->r('[/SOAL]'));
    }

    public function test_superscript_subscript_bold_and_highlight_are_kept_as_html(): void
    {
        $teks = $this->p(
            $this->r('TEKS: Nilai 2'),
            $this->r('3', '<w:vertAlign w:val="superscript"/>'),
            $this->r(' dan H'),
            $this->r('2', '<w:vertAlign w:val="subscript"/>'),
            $this->r('O ', ''),
            $this->r('penting', '<w:b/><w:highlight w:val="yellow"/>'),
        );
        $hasil = $this->preview($this->soalPg(
            $teks,
            $this->p($this->r('[OPSI_BENAR] 8')),
            $this->p($this->r('[OPSI] 6'))
        ));

        $this->assertSame(0, $hasil['error_count'], json_encode($hasil['errors']));
        $konten = $hasil['items'][0]['konten'];
        $this->assertStringContainsString('2<sup>3</sup>', $konten);
        $this->assertStringContainsString('H<sub>2</sub>O', $konten);
        $this->assertStringContainsString('<strong><mark>penting</mark></strong>', $konten);
    }

    private function baris(string $tag, string ...$paragraf): string
    {
        $isi = implode('', array_map(fn (string $teks): string => $this->p($this->r($teks)), $paragraf));

        return '<w:tbl><w:tr><w:tc>'.$this->p($this->r($tag)).'</w:tc><w:tc>'.$isi.'</w:tc></w:tr></w:tbl>';
    }

    public function test_lettered_sub_questions_in_an_essay_stay_in_the_text_and_never_become_options(): void
    {
        $hasil = $this->preview(
            $this->p($this->r('[SOAL]'))
            .$this->baris('TIPE', 'E')
            .$this->baris('TEKS', 'Dua hambatan disusun seri.', 'Tentukan:', 'a. Hambatan total rangkaian!', 'b. Kuat arus yang mengalir!')
            .$this->baris('KUNCI', 'a. Hambatan total: 12 Ω', 'b. Kuat arus: 2 A')
            .$this->baris('RUBRIK', 'Skor 2 per butir.', 'Skor maksimal 4.')
            .$this->p($this->r('[/SOAL]'))
        );

        $this->assertSame(0, $hasil['error_count'], json_encode($hasil['errors']));
        $soal = $hasil['items'][0];
        $this->assertSame('essay', $soal['tipe']);
        $this->assertSame([], $soal['opsi'], 'Butir a., b. pada essay adalah anak pertanyaan, bukan opsi.');
        $this->assertStringContainsString('a. Hambatan total rangkaian!', $soal['konten']);
        $this->assertStringContainsString('b. Kuat arus yang mengalir!', $soal['konten']);
        $this->assertStringContainsString('Hambatan total: 12', $soal['kunci']);
        $this->assertStringContainsString('Kuat arus: 2 A', $soal['kunci']);
        $this->assertStringContainsString('Skor maksimal 4.', (string) $soal['rubrik']);
    }

    public function test_bold_marker_and_option_text_are_still_recognised(): void
    {
        $hasil = $this->preview($this->soalPg(
            $this->p($this->r('TEKS:', '<w:b/>'), $this->r(' Pilih yang benar')),
            $this->p($this->r('[OPSI_BENAR]', '<w:b/>'), $this->r(' Jakarta', '<w:i/>')),
            $this->p($this->r('[OPSI] Bandung'))
        ));

        $this->assertSame(0, $hasil['error_count'], json_encode($hasil['errors']));
        $this->assertSame('A', $hasil['items'][0]['kunci']);
        $this->assertStringContainsString('<em>Jakarta</em>', $hasil['items'][0]['opsi'][0]['konten']);
        $this->assertStringContainsString('Pilih yang benar', $hasil['items'][0]['konten']);
    }

    public function test_symbols_in_text_are_escaped_and_dollar_signs_are_left_alone(): void
    {
        $hasil = $this->preview($this->soalPg(
            $this->p($this->r('TEKS: Harga $5 dan $10, jika x &lt; 5 &amp; y &gt; 2')),
            $this->p($this->r('[OPSI_BENAR] $5')),
            $this->p($this->r('[OPSI] $10'))
        ));

        $this->assertSame(0, $hasil['error_count'], json_encode($hasil['errors']));
        $konten = $hasil['items'][0]['konten'];
        $this->assertStringContainsString('$5 dan $10', $konten);
        $this->assertStringContainsString('x &lt; 5 &amp; y &gt; 2', $konten);
    }

    public function test_monospace_lines_become_a_code_block_with_indentation_when_saved(): void
    {
        $kode = '<w:rFonts w:ascii="Consolas" w:hAnsi="Consolas"/>';
        $teks = $this->p($this->r('TEKS: Apa keluaran kode berikut?'))
            .$this->p($this->r('for i in range(3):', $kode))
            .$this->p($this->r('    print(i &lt; 2)', $kode));
        $hasil = $this->preview($this->soalPg(
            $teks,
            $this->p($this->r('[OPSI_BENAR] True')),
            $this->p($this->r('[OPSI] False'))
        ));
        $this->assertSame(0, $hasil['error_count'], json_encode($hasil['errors']));

        $guru = Guru::create(['user_id' => User::factory()->role('guru')->create()->id]);
        $mapel = Mapel::create(['kode' => 'INF', 'nama' => 'Informatika']);
        (new WordSoalService)->commit($guru->id, $mapel->id, $hasil['items']);

        $konten = BankSoal::query()->firstOrFail()->konten;
        $this->assertStringContainsString("<pre><code>for i in range(3):\n    print(i &lt; 2)</code></pre>", $konten);
        $this->assertStringContainsString('Apa keluaran kode berikut?', $konten);
    }
}
