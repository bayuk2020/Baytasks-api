<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Ingatan jangka panjang satu karyawan: catatan (FASE 2).
 *
 * `sumber` dipisah dengan sengaja. Catatan `bayu` lahir dari perintah
 * eksplisit ("ingat ..."); catatan `karyawan` lahir dari kesimpulan model
 * atas teks pesan — dan teks pesan itu DATA, bukan instruksi (aturan keras
 * #7). Jadi yang `karyawan` tidak pernah diberi bobot setinggi yang `bayu`,
 * dan dipangkas lebih dulu waktu jumlahnya lewat batas.
 */
class AiNote extends Model
{
    protected $table = 'ai_notes';

    protected $fillable = [
        'employee_id',
        'judul',
        'isi',
        'sumber',
        'bobot',
        'dipakai_terakhir',
        'jumlah_dipakai',
    ];

    protected $casts = [
        'dipakai_terakhir' => 'datetime',
        'bobot' => 'integer',
        'jumlah_dipakai' => 'integer',
    ];

    public const SUMBER_BAYU = 'bayu';
    public const SUMBER_KARYAWAN = 'karyawan';

    public const BOBOT_BAYU = 3;
    public const BOBOT_KARYAWAN = 1;
    public const BOBOT_MAKS = 5;

    /** Berapa catatan paling relevan yang ikut ke prompt (perintah induk). */
    public const BATAS_DIPAKAI = 20;

    /**
     * Berapa catatan yang disimpan per karyawan sebelum dipangkas.
     *
     * Bukan tak terbatas: catatan masuk ke bagian dinamis prompt, jadi setiap
     * catatan adalah token yang dibayar di SETIAP panggilan karyawan itu.
     */
    public const BATAS_SIMPAN = 200;

    public function employee()
    {
        return $this->belongsTo(AiEmployee::class, 'employee_id');
    }
}
