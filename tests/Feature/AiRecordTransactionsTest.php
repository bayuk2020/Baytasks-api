<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\FinanceCategory;
use App\Models\Transaction;
use App\Services\Ai\AiToolExecutor;
use App\Services\Ai\AiToolRegistry;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Tool record_transactions -- CREATE banyak transaksi sekaligus (D-062).
 *
 * Yang dijaga tes ini, berurutan dari yang paling mahal kalau rusak:
 *
 *   1. SEMUA ATAU TIDAK SAMA SEKALI. Ini uang. Daftar belanja yang separuh
 *      tercatat lebih berbahaya daripada gagal total, karena Bayu tidak tahu
 *      mana yang sudah masuk, lalu mengirim ulang semuanya dan sebagian jadi
 *      dobel. Jadi: satu item salah -> nol baris di finance_transactions, dan
 *      saldo akun tidak bergeser satu rupiah pun.
 *   2. Saldo tetap lewat applyBalance() yang sama dengan jalur tunggal, bukan
 *      implementasi tandingan yang bisa menyimpang.
 *   3. Kesalahan dilaporkan PER NOMOR ITEM beserta daftar kategori yang sah,
 *      supaya AI bisa membetulkan dan mengirim ulang SEKALI -- bukan
 *      meraba-raba item per item dan membakar kuota token.
 *
 * Catatan database: pakai DatabaseTransactions, BUKAN RefreshDatabase --
 * phpunit.xml menunjuk ke `baytasks` yang asli dan hanya 17 dari 47 tabel punya
 * berkas migrasi (D-056). Semua baris uji dibuat dengan nama berakhiran acak
 * supaya tidak pernah menyentuh data Bayu yang sebenarnya.
 */
class AiRecordTransactionsTest extends TestCase
{
    use DatabaseTransactions;

    private const SALDO_AWAL = 1000000.0;

    private string $akhiran;

    private Account $akun;

    private string $katKeluar;

    private string $katMasuk;

    protected function setUp(): void
    {
        parent::setUp();

        $this->akhiran = Str::random(10);

        $this->akun = Account::create([
            'id' => (string) Str::uuid(),
            'name' => 'Akun Uji Batch '.$this->akhiran,
            'type' => 'bank',
            'balance' => self::SALDO_AWAL,
            'opening_balance' => self::SALDO_AWAL,
            'icon' => 'Wallet',
            'color' => '#123456',
            'is_active' => true,
        ]);

        // Kategori sendiri, bukan kategori Bayu, supaya tes tidak ikut rusak
        // kalau dia menambah/mengganti kategori di aplikasi.
        $this->katKeluar = 'UjiKeluar'.$this->akhiran;
        $this->katMasuk = 'UjiMasuk'.$this->akhiran;

        foreach ([[$this->katKeluar, 'expense'], [$this->katMasuk, 'income']] as [$nama, $tipe]) {
            FinanceCategory::create([
                'id' => (string) Str::uuid(),
                'name' => $nama,
                'type' => $tipe,
                'color' => '#123456',
                'is_default' => false,
                'sort_order' => 9999,
            ]);
        }
    }

    public function test_tujuh_belanjaan_tersimpan_dalam_satu_panggilan(): void
    {
        // Persis bentuk pesan yang dulu GAGAL: tujuh belanjaan dalam satu pesan
        // Telegram. Dulu itu delapan tool call dan melewati MAX_TOOL_ITERATIONS;
        // sekarang satu panggilan.
        $belanja = [
            ['nasi uduk', 15000],
            ['rokok', 25000],
            ['pulsa', 50000],
            ['kopi sachet', 12000],
            ['sabun mandi', 18000],
            ['ongkos angkot', 8000],
            ['token listrik', 100000],
        ];

        $items = array_map(fn (array $b) => [
            'type' => 'expense',
            'amount' => $b[1],
            'description' => 'Beli '.$b[0],
            'category' => $this->katKeluar,
        ], $belanja);

        $hasil = $this->jalankan(['items' => $items, 'account_name' => $this->akun->name]);

        $this->assertTrue($hasil['success'] ?? false, 'batch gagal: '.json_encode($hasil));
        $this->assertSame(7, $hasil['tersimpan']);
        $this->assertSame(228000.0, $hasil['total_pengeluaran']);
        $this->assertSame(0.0, $hasil['total_pemasukan']);
        $this->assertSame($this->akun->name, $hasil['account_name']);

        // Nomor item ikut dilaporkan, berurutan mulai 1 -- dipakai AI untuk
        // merujuk item saat ada kesalahan.
        $this->assertSame([1, 2, 3, 4, 5, 6, 7], array_column($hasil['transaksi'], 'item'));
        $this->assertSame('Beli nasi uduk', $hasil['transaksi'][0]['description']);

        $this->assertSame(7, $this->jumlahTransaksi());
        $this->assertSame(self::SALDO_AWAL - 228000.0, $this->saldo());
    }

    public function test_pemasukan_dan_pengeluaran_bercampur_dihitung_terpisah(): void
    {
        $hasil = $this->jalankan([
            'account_name' => $this->akun->name,
            'items' => [
                ['type' => 'expense', 'amount' => 30000, 'description' => 'Beli beras', 'category' => $this->katKeluar],
                ['type' => 'income', 'amount' => 200000, 'description' => 'Bayaran desain', 'category' => $this->katMasuk],
                ['type' => 'expense', 'amount' => 20000, 'description' => 'Beli gas', 'category' => $this->katKeluar],
            ],
        ]);

        $this->assertTrue($hasil['success'] ?? false, json_encode($hasil));
        $this->assertSame(50000.0, $hasil['total_pengeluaran']);
        $this->assertSame(200000.0, $hasil['total_pemasukan']);

        // Saldo lewat applyBalance() yang sama dengan jalur tunggal: pengeluaran
        // mengurangi, pemasukan menambah.
        $this->assertSame(self::SALDO_AWAL - 50000.0 + 200000.0, $this->saldo());
    }

    public function test_satu_kategori_salah_membuat_tidak_ada_yang_tersimpan(): void
    {
        $hasil = $this->jalankan([
            'account_name' => $this->akun->name,
            'items' => [
                ['type' => 'expense', 'amount' => 15000, 'description' => 'Beli nasi uduk', 'category' => $this->katKeluar],
                ['type' => 'expense', 'amount' => 25000, 'description' => 'Beli rokok', 'category' => 'rokok'],
                ['type' => 'expense', 'amount' => 50000, 'description' => 'Beli pulsa', 'category' => $this->katKeluar],
            ],
        ]);

        $this->assertArrayNotHasKey('success', $hasil);
        $this->assertSame(0, $hasil['tersimpan']);
        $this->assertStringContainsString('TIDAK ADA yang disimpan', $hasil['error']);

        // Hanya item 2 yang disalahkan, dan daftar kategori sah disertakan
        // supaya AI tidak perlu memanggil get_finance_categories lagi.
        $this->assertCount(1, $hasil['masalah']);
        $this->assertSame(2, $hasil['masalah'][0]['item']);
        $this->assertSame('Beli rokok', $hasil['masalah'][0]['description']);
        $this->assertContains($this->katKeluar, $hasil['masalah'][0]['valid_categories']);

        // Inti aturannya: item 1 dan 3 yang sudah benar pun TIDAK ikut tersimpan.
        $this->assertSame(0, $this->jumlahTransaksi());
        $this->assertSame(self::SALDO_AWAL, $this->saldo());
    }

    public function test_beberapa_item_salah_dilaporkan_dengan_nomor_masing_masing(): void
    {
        $hasil = $this->jalankan([
            'account_name' => $this->akun->name,
            'items' => [
                ['type' => 'expense', 'amount' => 0, 'description' => 'Beli angin', 'category' => $this->katKeluar],
                ['type' => 'expense', 'amount' => 25000, 'description' => 'Beli rokok', 'category' => $this->katKeluar],
                ['type' => 'expense', 'amount' => 10000, 'description' => '   ', 'category' => $this->katKeluar],
                ['type' => 'transfer', 'amount' => 10000, 'description' => 'Pindah uang', 'category' => $this->katKeluar],
            ],
        ]);

        $this->assertSame([1, 3, 4], array_column($hasil['masalah'], 'item'));
        $this->assertStringContainsString('amount harus lebih dari 0', $hasil['masalah'][0]['error']);
        $this->assertStringContainsString('description kosong', $hasil['masalah'][1]['error']);
        $this->assertStringContainsString("type harus 'income' atau 'expense'", $hasil['masalah'][2]['error']);
        $this->assertStringContainsString('3 dari 4 item', $hasil['error']);
        $this->assertSame(0, $this->jumlahTransaksi());
    }

    public function test_amount_bersatuan_ditolak_di_tahap_satu_bukan_membatalkan_batch(): void
    {
        // "18rb" lolos dari (float) tapi ditolak aturan `numeric` di
        // TransactionController. Kalau baru ketahuan saat menulis, SELURUH
        // daftar batal dan AI cuma dapat satu pesan gagal untuk semuanya --
        // jadi diperiksa lebih dulu, per item.
        $hasil = $this->jalankan([
            'account_name' => $this->akun->name,
            'items' => [
                ['type' => 'expense', 'amount' => 15000, 'description' => 'Beli nasi uduk', 'category' => $this->katKeluar],
                ['type' => 'expense', 'amount' => '18rb', 'description' => 'Beli rokok', 'category' => $this->katKeluar],
            ],
        ]);

        $this->assertSame(0, $hasil['tersimpan']);
        $this->assertSame(2, $hasil['masalah'][0]['item']);
        $this->assertStringContainsString('angka polos', $hasil['masalah'][0]['error']);
        $this->assertStringContainsString('18rb', $hasil['masalah'][0]['error']);
        $this->assertSame(0, $this->jumlahTransaksi());
    }

    public function test_tanggal_tidak_terbaca_ditolak_di_tahap_satu(): void
    {
        $hasil = $this->jalankan([
            'account_name' => $this->akun->name,
            'items' => [
                ['type' => 'expense', 'amount' => 15000, 'description' => 'Beli nasi uduk', 'category' => $this->katKeluar, 'date' => 'kemarin'],
            ],
        ]);

        $this->assertSame(0, $hasil['tersimpan']);
        $this->assertStringContainsString('date tidak bisa dibaca', $hasil['masalah'][0]['error']);
        $this->assertSame(0, $this->jumlahTransaksi());
    }

    public function test_kegagalan_saat_menulis_membatalkan_item_yang_sudah_masuk(): void
    {
        // Jaring terakhir: kalau validasi tahap 1 lolos tapi penulisan tetap
        // gagal di tengah jalan, item yang sudah sempat masuk HARUS ikut
        // dibatalkan. Dipalsukan dari subclass karena justru itu yang diuji --
        // bukan sebabnya, tapi apakah rollback-nya benar-benar jalan.
        $executor = new class extends AiToolExecutor
        {
            public int $panggilan = 0;

            protected function toolRecordTransaction(array $args): array
            {
                $this->panggilan++;

                if ($this->panggilan === 2) {
                    return ['error' => 'sengaja gagal di item kedua'];
                }

                return parent::toolRecordTransaction($args);
            }
        };

        $hasil = $executor->execute('record_transactions', [
            'account_name' => $this->akun->name,
            'items' => [
                ['type' => 'expense', 'amount' => 15000, 'description' => 'Beli nasi uduk', 'category' => $this->katKeluar],
                ['type' => 'expense', 'amount' => 25000, 'description' => 'Beli rokok', 'category' => $this->katKeluar],
                ['type' => 'expense', 'amount' => 50000, 'description' => 'Beli pulsa', 'category' => $this->katKeluar],
            ],
        ]);

        $this->assertSame(2, $executor->panggilan, 'penulisan harus berhenti di item yang gagal');
        $this->assertSame(0, $hasil['tersimpan']);
        $this->assertStringContainsString('Batal menyimpan SELURUH daftar', $hasil['error']);
        $this->assertStringContainsString('Item 2', $hasil['error']);

        // Item 1 sempat ditulis sebelum item 2 gagal -- ini yang harus hilang.
        $this->assertSame(0, $this->jumlahTransaksi());
        $this->assertSame(self::SALDO_AWAL, $this->saldo());
    }

    public function test_items_kosong_ditolak_dengan_arahan_ke_tool_tunggal(): void
    {
        foreach ([[], null, 'bukan array'] as $isi) {
            $hasil = $this->jalankan(['items' => $isi]);

            $this->assertStringContainsString('items kosong', $hasil['error']);
            $this->assertStringContainsString('record_transaction', $hasil['error']);
        }

        $this->assertSame(0, $this->jumlahTransaksi());
    }

    public function test_item_yang_bukan_objek_dilaporkan_bukan_bikin_error_php(): void
    {
        $hasil = $this->jalankan([
            'account_name' => $this->akun->name,
            'items' => [
                ['type' => 'expense', 'amount' => 15000, 'description' => 'Beli nasi uduk', 'category' => $this->katKeluar],
                'rokok 25000',
            ],
        ]);

        $this->assertSame(2, $hasil['masalah'][0]['item']);
        $this->assertStringContainsString('harus objek', $hasil['masalah'][0]['error']);
        $this->assertSame(0, $this->jumlahTransaksi());
    }

    public function test_lebih_dari_batas_ditolak_tanpa_menulis_apa_pun(): void
    {
        $maks = AiToolRegistry::MAX_TRANSAKSI_SEKALIGUS;

        $items = [];
        for ($i = 1; $i <= $maks + 1; $i++) {
            $items[] = [
                'type' => 'expense',
                'amount' => 1000 + $i,
                'description' => "Belanja ke-{$i}",
                'category' => $this->katKeluar,
            ];
        }

        $hasil = $this->jalankan(['items' => $items, 'account_name' => $this->akun->name]);

        $this->assertStringContainsString('Terlalu banyak item: '.($maks + 1), $hasil['error']);
        $this->assertStringContainsString("maksimal {$maks}", $hasil['error']);
        $this->assertSame(0, $this->jumlahTransaksi());

        // Tepat di batas harus LOLOS -- supaya batasnya inklusif, bukan
        // off-by-one yang diam-diam menolak item ke-25.
        array_pop($items);
        $hasil = $this->jalankan(['items' => $items, 'account_name' => $this->akun->name]);

        $this->assertTrue($hasil['success'] ?? false, json_encode($hasil));
        $this->assertSame($maks, $hasil['tersimpan']);
    }

    public function test_tanggal_bersama_dipakai_semua_item_dan_boleh_ditimpa_per_item(): void
    {
        $hasil = $this->jalankan([
            'account_name' => $this->akun->name,
            'date' => '2026-12-01',
            'items' => [
                ['type' => 'expense', 'amount' => 11000, 'description' => 'Beli A', 'category' => $this->katKeluar],
                ['type' => 'expense', 'amount' => 22000, 'description' => 'Beli B', 'category' => $this->katKeluar, 'date' => '2026-12-05'],
                ['type' => 'expense', 'amount' => 33000, 'description' => 'Beli C', 'category' => $this->katKeluar],
            ],
        ]);

        $this->assertTrue($hasil['success'] ?? false, json_encode($hasil));

        $tanggal = Transaction::where('account_id', $this->akun->id)
            ->orderBy('amount')
            ->pluck('transaction_date')
            ->map(fn ($t) => substr((string) $t, 0, 10))
            ->all();

        $this->assertSame(['2026-12-01', '2026-12-05', '2026-12-01'], $tanggal);
    }

    public function test_akun_bersama_dipakai_dan_tidak_jatuh_ke_akun_lain(): void
    {
        $lain = Account::create([
            'id' => (string) Str::uuid(),
            'name' => 'Akun Lain '.Str::random(10),
            'type' => 'bank',
            'balance' => 500000,
            'opening_balance' => 500000,
            'icon' => 'Wallet',
            'color' => '#654321',
            'is_active' => true,
        ]);

        $hasil = $this->jalankan([
            'account_name' => $lain->name,
            'items' => [
                ['type' => 'expense', 'amount' => 40000, 'description' => 'Beli A', 'category' => $this->katKeluar],
                ['type' => 'expense', 'amount' => 60000, 'description' => 'Beli B', 'category' => $this->katKeluar],
            ],
        ]);

        $this->assertSame($lain->name, $hasil['account_name']);
        $this->assertSame(2, Transaction::where('account_id', $lain->id)->count());
        $this->assertSame(0, $this->jumlahTransaksi());
        $this->assertSame(400000.0, (float) $lain->fresh()->balance);
        $this->assertSame(self::SALDO_AWAL, $this->saldo());
    }

    public function test_kategori_dinormalkan_lewat_jalur_tunggal_yang_sama(): void
    {
        // Huruf besar/kecil dari AI tidak dipakai apa adanya: yang masuk ke
        // database adalah nama resmi dari finance_categories. Ini membuktikan
        // batch benar-benar menulis lewat toolRecordTransaction(), bukan jalur
        // tandingan yang melewatkan normalisasi itu.
        $hasil = $this->jalankan([
            'account_name' => $this->akun->name,
            'items' => [
                ['type' => 'expense', 'amount' => 15000, 'description' => 'Beli nasi uduk', 'category' => mb_strtolower($this->katKeluar)],
            ],
        ]);

        $this->assertTrue($hasil['success'] ?? false, json_encode($hasil));
        $this->assertSame($this->katKeluar, $hasil['transaksi'][0]['category']);
        $this->assertSame($this->katKeluar, Transaction::where('account_id', $this->akun->id)->value('category'));
    }

    public function test_tool_terdaftar_dan_skema_itemnya_turunan_dari_tool_tunggal(): void
    {
        $nama = array_column(AiToolRegistry::all(), 'name');
        $this->assertContains('record_transactions', $nama);

        $jamak = AiToolRegistry::recordTransactions();
        $tunggal = AiToolRegistry::recordTransaction();

        $this->assertSame(['items'], $jamak['parameters']['required']);
        $this->assertSame(
            ['items', 'account_name', 'date'],
            array_keys($jamak['parameters']['properties'])
        );

        $item = $jamak['parameters']['properties']['items']['items'];

        // account_name diangkat ke level atas, jadi TIDAK boleh ada lagi di item.
        $this->assertArrayNotHasKey('account_name', $item['properties']);

        // Sisanya harus persis turunan tool tunggal -- kalau skema tunggal
        // berubah, yang jamak ikut berubah sendiri.
        $this->assertSame(
            array_values(array_diff(array_keys($tunggal['parameters']['properties']), ['account_name'])),
            array_keys($item['properties'])
        );
        $this->assertSame($tunggal['parameters']['required'], $item['required']);
        $this->assertSame('array', $jamak['parameters']['properties']['items']['type']);
    }

    public function test_deskripsi_tool_tunggal_mengarahkan_ke_yang_jamak(): void
    {
        // Tanpa ini, AI tetap memanggil record_transaction tujuh kali dan tool
        // jamaknya tidak pernah terpakai -- jadi arahan itu bagian dari fitur,
        // bukan hiasan.
        $this->assertStringContainsString(
            'record_transactions',
            AiToolRegistry::recordTransaction()['description']
        );
    }

    private function jalankan(array $args): array
    {
        return (new AiToolExecutor())->execute('record_transactions', $args);
    }

    private function jumlahTransaksi(): int
    {
        return Transaction::where('account_id', $this->akun->id)->count();
    }

    private function saldo(): float
    {
        return (float) $this->akun->fresh()->balance;
    }
}
