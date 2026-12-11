<?php

namespace App\Http\Controllers\Api\KantorAi;

use App\Http\Controllers\Controller;
use App\Models\AiBrand;
use App\Models\AiProduct;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Katalog brand dan produk, untuk halaman "Katalog" BayTasks (D-072).
 *
 * Ada supaya Bayu bisa mengisi FAKTA PRODUK sendiri, dari layar, kapan saja.
 * Itu bukan kenyamanan: fakta adalah satu-satunya sumber klaim yang sah, dan
 * daftar yang hanya bisa diisi lewat terminal adalah daftar yang akan tetap
 * kosong — dan selama ia kosong, Designer dan Publisher menulis tanpa klaim
 * apa pun.
 *
 * Tanpa auth, mengikuti pola route lain di `routes/api.php` (lihat
 * `finance/*` dan `kantor-ai/*`): aplikasi satu pengguna di localhost, dan
 * menambah auth ke sebagian route saja akan mematikan frontend yang sudah
 * jalan (D-025). Dicatat di docs/BACKLOG.md.
 */
class KatalogController extends Controller
{
    /** Seluruh katalog: brand beserta produknya. */
    public function index(): JsonResponse
    {
        $brands = AiBrand::with(['products' => fn ($q) => $q->orderBy('nama')])
            ->orderBy('nama')
            ->get()
            ->map(fn (AiBrand $b) => $this->bentukBrand($b));

        return response()->json([
            'brands' => $brands,
            'jumlah_produk' => AiProduct::count(),
            'produk_tanpa_fakta' => AiProduct::where('is_active', true)->get()
                ->filter(fn (AiProduct $p) => $p->faktaBersih() === [])
                ->pluck('nama')
                ->values(),
        ]);
    }

    public function storeBrand(Request $request): JsonResponse
    {
        $d = $this->validasiBrand($request);
        $d['slug'] = $this->slugBrand((string) ($d['slug'] ?? ''), (string) $d['nama']);

        $brand = AiBrand::create($d);

        return response()->json(['brand' => $this->bentukBrand($brand->fresh(['products']))], 201);
    }

    public function updateBrand(Request $request, int $id): JsonResponse
    {
        $brand = AiBrand::findOrFail($id);
        $d = $this->validasiBrand($request, $id);

        if (isset($d['slug'])) {
            $d['slug'] = $this->slugBrand((string) $d['slug'], (string) ($d['nama'] ?? $brand->nama), $id);
        }

        $brand->update($d);

        return response()->json(['brand' => $this->bentukBrand($brand->fresh(['products']))]);
    }

    public function storeProduct(Request $request): JsonResponse
    {
        $d = $this->validasiProduk($request);
        $d['slug'] = $this->slugProduk((int) $d['brand_id'], (string) ($d['slug'] ?? ''), (string) $d['nama']);

        $produk = AiProduct::create($d);

        return response()->json(['produk' => $this->bentukProduk($produk->fresh())], 201);
    }

    public function updateProduct(Request $request, int $id): JsonResponse
    {
        $produk = AiProduct::findOrFail($id);
        $d = $this->validasiProduk($request, $produk);

        if (isset($d['slug'])) {
            $d['slug'] = $this->slugProduk(
                (int) ($d['brand_id'] ?? $produk->brand_id),
                (string) $d['slug'],
                (string) ($d['nama'] ?? $produk->nama),
                $id
            );
        }

        $produk->update($d);

        return response()->json(['produk' => $this->bentukProduk($produk->fresh())]);
    }

    /**
     * Produk TIDAK dihapus, hanya dinonaktifkan.
     *
     * `ai_contents.product_id` menunjuk ke sini, dan konten yang sudah
     * terkirim harus tetap bisa menjawab "ini mempromosikan apa?" berbulan-
     * bulan kemudian. Produk nonaktif tidak lagi muncul di tombol pilihan
     * dan tidak dipakai menebak produk tunggal.
     */
    public function arsipProduct(int $id): JsonResponse
    {
        $produk = AiProduct::findOrFail($id);
        $produk->update(['is_active' => false]);

        return response()->json(['produk' => $this->bentukProduk($produk->fresh())]);
    }

    /** @return array<string, mixed> */
    private function validasiBrand(Request $request, ?int $id = null): array
    {
        return $request->validate([
            'nama' => ($id === null ? 'required' : 'sometimes').'|string|max:120',
            'slug' => 'sometimes|nullable|string|max:120',
            'akun_sosmed' => 'sometimes|nullable|array',
            'gaya_bahasa' => 'sometimes|nullable|string|max:4000',
            'warna' => 'sometimes|nullable|array',
            'font' => 'sometimes|nullable|string|max:160',
            'contoh_caption' => 'sometimes|nullable|array',
            'contoh_caption.*' => 'nullable|string|max:2000',
            'larangan' => 'sometimes|nullable|array',
            'larangan.*' => 'nullable|string|max:500',
            'is_active' => 'sometimes|boolean',
        ]);
    }

    /** @return array<string, mixed> */
    private function validasiProduk(Request $request, ?AiProduct $produk = null): array
    {
        return $request->validate([
            'brand_id' => ($produk === null ? 'required' : 'sometimes').'|integer|exists:ai_brands,id',
            'nama' => ($produk === null ? 'required' : 'sometimes').'|string|max:160',
            'slug' => 'sometimes|nullable|string|max:160',
            'kategori' => 'sometimes|nullable|string|max:120',
            // Fakta: satu kalimat per baris, dan APA ADANYA. Tidak ada
            // pembersihan "pintar" di sini -- yang Bayu tulis itu yang
            // jadi satu-satunya klaim yang boleh dikutip karyawan.
            //
            // `nullable` pada tiap barisnya bukan kelonggaran: middleware API
            // BayTasks memasang ConvertEmptyStringsToNull, jadi baris kosong
            // dari textarea sampai ke sini sebagai null. Tanpa `nullable`,
            // satu baris kosong yang tertinggal membuat SELURUH penyimpanan
            // gagal 422. `faktaBersih()` yang membuangnya, bukan validator.
            'fakta' => 'sometimes|nullable|array',
            'fakta.*' => 'nullable|string|max:500',
            'harga' => 'sometimes|nullable|string|max:120',
            'target' => 'sometimes|nullable|string|max:2000',
            'cta' => 'sometimes|nullable|string|max:2000',
            'alias' => 'sometimes|nullable|array',
            'alias.*' => 'nullable|string|max:160',
            'is_active' => 'sometimes|boolean',
        ]);
    }

    private function slugBrand(string $slug, string $nama, ?int $kecuali = null): string
    {
        $dasar = Str::slug($slug !== '' ? $slug : $nama) ?: 'brand';
        $coba = $dasar;
        $n = 2;

        while (AiBrand::where('slug', $coba)->when($kecuali, fn ($q) => $q->where('id', '!=', $kecuali))->exists()) {
            $coba = $dasar.'-'.$n++;
        }

        return $coba;
    }

    private function slugProduk(int $brandId, string $slug, string $nama, ?int $kecuali = null): string
    {
        $dasar = Str::slug($slug !== '' ? $slug : $nama) ?: 'produk';
        $coba = $dasar;
        $n = 2;

        while (AiProduct::where('brand_id', $brandId)->where('slug', $coba)
            ->when($kecuali, fn ($q) => $q->where('id', '!=', $kecuali))->exists()) {
            $coba = $dasar.'-'.$n++;
        }

        return $coba;
    }

    /** @return array<string, mixed> */
    private function bentukBrand(AiBrand $b): array
    {
        return [
            'id' => $b->id,
            'nama' => $b->nama,
            'slug' => $b->slug,
            'akun_sosmed' => (object) ($b->akun_sosmed ?? []),
            'gaya_bahasa' => $b->gaya_bahasa,
            'warna' => (object) ($b->warna ?? []),
            'font' => $b->font,
            'contoh_caption' => AiBrand::daftarBersih($b->contoh_caption),
            'larangan' => AiBrand::daftarBersih($b->larangan),
            'is_active' => (bool) $b->is_active,
            'produk' => $b->products->map(fn (AiProduct $p) => $this->bentukProduk($p))->values(),
        ];
    }

    /** @return array<string, mixed> */
    private function bentukProduk(AiProduct $p): array
    {
        return [
            'id' => $p->id,
            'brand_id' => $p->brand_id,
            'nama' => $p->nama,
            'slug' => $p->slug,
            'kategori' => $p->kategori,
            'fakta' => $p->faktaBersih(),
            'harga' => $p->harga,
            'target' => $p->target,
            'cta' => $p->cta,
            'alias' => $p->aliasBersih(),
            'is_active' => (bool) $p->is_active,
        ];
    }
}
