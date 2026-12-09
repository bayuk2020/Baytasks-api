<?php

namespace Tests\Feature;

use App\Models\Idea;
use App\Models\Memory;
use App\Models\Project;
use App\Support\WaktuKantorAi;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * POST /api/n8n/ideas dan POST /api/n8n/private.
 *
 * `/private` adalah endpoint paling sensitif di seluruh grup: pesan `/pribadi`
 * tidak pernah boleh sampai ke LLM (aturan keras #8) dan isinya tidak boleh
 * ikut terbawa ke log eksekusi n8n. Dua hal itu diuji di bawah, bukan dianggap
 * sudah benar.
 */
class N8nIdeaPrivateTest extends TestCase
{
    use DatabaseTransactions;

    private const KEY = 'kunci-uji-ide-pribadi-8e01';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.n8n.key' => self::KEY]);
    }

    private function kirim(string $path, array $isi)
    {
        return $this->withHeader('X-N8N-Key', self::KEY)->postJson($path, $isi);
    }

    // =====================================================================
    // IDE
    // =====================================================================

    public function test_ide_tersimpan_dan_balas_201(): void
    {
        $r = $this->kirim('/api/n8n/ideas', [
            'text' => 'Uji ide: konten jersey silat before-after',
            'category' => 'konten',
            'next_action' => 'bikin storyboard',
        ]);

        $r->assertStatus(201)->assertJson([
            'success' => true,
            'type' => 'ide',
        ])->assertJsonStructure([
            'idea' => ['id', 'text', 'category', 'project_id', 'project_code', 'next_action', 'status', 'created_at'],
        ]);

        $idea = Idea::find($r->json('idea.id'));

        $this->assertNotNull($idea);
        $this->assertSame('Uji ide: konten jersey silat before-after', $idea->text);
        $this->assertSame('konten', $idea->category);
        $this->assertSame('bikin storyboard', $idea->next_action);
        $this->assertSame(Idea::STATUS_NEW, $idea->status);
    }

    /**
     * Skor impact/effort sengaja dibiarkan null: penilaiannya tugas analis-ide
     * di Fase 2. Kalau endpoint ini mulai mengisinya, artinya ada yang menebak
     * angka tanpa model yang menilai.
     */
    public function test_ide_tidak_diberi_skor_tebakan(): void
    {
        $r = $this->kirim('/api/n8n/ideas', ['text' => 'Uji ide tanpa skor']);

        $r->assertStatus(201);

        $idea = Idea::find($r->json('idea.id'));

        $this->assertNull($idea->score_impact);
        $this->assertNull($idea->score_effort);
    }

    public function test_ide_dengan_project_code_sah_terhubung(): void
    {
        $p1 = Project::byCode('P1');

        if (! $p1) {
            $this->markTestSkipped('Project P1 belum ada. Jalankan: php artisan db:seed --class=KantorAiProjectSeeder');
        }

        $r = $this->kirim('/api/n8n/ideas', [
            'text' => 'Uji ide dengan project',
            'project_code' => 'P1',
        ]);

        $r->assertStatus(201);
        $this->assertSame($p1->id, $r->json('idea.project_id'));
        $this->assertSame('P1', $r->json('idea.project_code'));
    }

    public function test_ide_project_code_ngawur_ditolak_422(): void
    {
        $this->kirim('/api/n8n/ideas', ['text' => 'Uji ide ngawur', 'project_code' => 'ZZ'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('project_code');
    }

    public function test_ide_tanpa_project_code_tetap_boleh(): void
    {
        $r = $this->kirim('/api/n8n/ideas', ['text' => 'Uji ide tanpa project']);

        $r->assertStatus(201);
        $this->assertNull($r->json('idea.project_id'));
    }

    public function test_ide_text_wajib(): void
    {
        $this->kirim('/api/n8n/ideas', ['category' => 'konten'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('text');
    }

    // =====================================================================
    // /PRIBADI
    // =====================================================================

    public function test_pribadi_tersimpan_byte_per_byte(): void
    {
        // Sengaja pakai spasi di ujung, baris baru, dan karakter non-ASCII:
        // kalau ada yang memangkas atau "merapikan", uji ini gagal.
        $isi = "  Catatan pribadi uji\nbaris kedua — dengan em dash  ";

        $r = $this->kirim('/api/n8n/private', ['text' => $isi]);

        $r->assertStatus(201)->assertJson(['success' => true, 'type' => 'pribadi']);

        $memory = Memory::find($r->json('memory.id'));

        $this->assertNotNull($memory);
        $this->assertSame($isi, $memory->content, 'isi pesan /pribadi berubah saat disimpan');
        $this->assertSame('pribadi', $memory->type);
        $this->assertSame('telegram_pribadi', $memory->source);
    }

    /**
     * Pengecualian `TrimStrings` untuk /pribadi harus SEMPIT. Kalau melebar,
     * route lama yang mengandalkan trim ikut berubah perilakunya.
     *
     * Dibuktikan lewat endpoint n8n lain: judul bertabur spasi tetap dipangkas.
     */
    public function test_pengecualian_trim_tidak_melebar_ke_endpoint_lain(): void
    {
        $r = $this->kirim('/api/n8n/ideas', ['text' => '   ide dengan spasi ujung   ']);

        $r->assertStatus(201);
        $this->assertSame(
            'ide dengan spasi ujung',
            Idea::find($r->json('idea.id'))->text,
            'trim mati di endpoint selain /pribadi -- pengecualiannya terlalu lebar'
        );
    }

    /**
     * INTI. Balasan endpoint ini masuk log eksekusi n8n, jadi isi pesannya
     * tidak boleh ada di dalamnya sama sekali.
     */
    public function test_isi_pribadi_tidak_pernah_muncul_di_response(): void
    {
        $rahasia = 'KALIMAT-RAHASIA-UJI-'.uniqid();

        $r = $this->kirim('/api/n8n/private', ['text' => "Jangan bocor: {$rahasia}"]);

        $r->assertStatus(201);

        $mentah = $r->getContent();

        $this->assertStringNotContainsString($rahasia, $mentah, 'isi /pribadi ikut terbawa di response -- akan tersimpan di log n8n');
        $this->assertStringNotContainsString('Jangan bocor', $mentah);

        // Yang boleh keluar hanya id dan waktu.
        $this->assertSame(
            ['id', 'occurred_at'],
            array_keys($r->json('memory')),
            'response /pribadi membawa field selain id dan occurred_at'
        );
    }

    /** Judul dipotong dari teksnya sendiri, bukan dirangkum model. */
    public function test_judul_pribadi_dipotong_bukan_dirangkum(): void
    {
        $panjang = str_repeat('abcdefghij ', 20);  // 220 karakter

        $r = $this->kirim('/api/n8n/private', ['text' => $panjang]);

        $r->assertStatus(201);

        $memory = Memory::find($r->json('memory.id'));

        $this->assertLessThanOrEqual(64, mb_strlen($memory->title));
        $this->assertStringStartsWith('abcdefghij', $memory->title, 'judul bukan potongan teks aslinya');
        $this->assertStringEndsWith('...', $memory->title);
    }

    public function test_pribadi_ditandai_tanpa_llm(): void
    {
        $r = $this->kirim('/api/n8n/private', ['text' => 'Uji penanda tanpa_llm']);

        $r->assertStatus(201);

        $tags = Memory::find($r->json('memory.id'))->tags ?? [];

        $this->assertContains('pribadi', $tags);
        $this->assertContains('tanpa_llm', $tags, 'penanda tanpa_llm hilang -- jejak bahwa isinya tidak pernah dikirim ke model');
    }

    public function test_pribadi_occurred_at_bawaan_sekarang(): void
    {
        $r = $this->kirim('/api/n8n/private', ['text' => 'Uji occurred_at bawaan']);

        $r->assertStatus(201);

        $waktu = WaktuKantorAi::parse($r->json('memory.occurred_at'));

        $this->assertLessThanOrEqual(
            120,
            abs($waktu->diffInSeconds(WaktuKantorAi::sekarang())),
            'occurred_at bawaan jauh dari sekarang -- kemungkinan salah zona'
        );
    }

    public function test_pribadi_occurred_at_bisa_ditentukan(): void
    {
        $tanggal = WaktuKantorAi::sekarang()->subDays(2)->format('Y-m-d');

        $r = $this->kirim('/api/n8n/private', [
            'text' => 'Uji occurred_at ditentukan',
            'occurred_at' => $tanggal.'T21:45',
        ]);

        $r->assertStatus(201);
        $this->assertSame($tanggal.'T21:45:00+07:00', $r->json('memory.occurred_at'));
    }

    public function test_pribadi_text_wajib(): void
    {
        $this->kirim('/api/n8n/private', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('text');
    }

    /**
     * Endpoint ini TIDAK boleh menerima `project_code`, `title`, atau apa pun
     * hasil penalaran model -- tidak ada model yang pernah melihat isinya.
     * Field asing diabaikan, bukan dipakai.
     */
    public function test_field_hasil_penalaran_model_diabaikan(): void
    {
        $r = $this->kirim('/api/n8n/private', [
            'text' => 'Uji field asing',
            'project_code' => 'P1',
            'title' => 'Judul dari model',
        ]);

        $r->assertStatus(201);

        $memory = Memory::find($r->json('memory.id'));

        $this->assertNotSame('Judul dari model', $memory->title, 'title dari pemanggil dipakai -- padahal tidak boleh');
    }
}
