<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/**
 * Satu gambar atau satu tautan milik sebuah ide (Bank Ide).
 *
 * `ideas` tidak boleh ditambahi kolom (tabel lama, D-057), jadi lampirannya
 * tinggal di tabelnya sendiri.
 */
class IdeaLampiran extends Model
{
    protected $table = 'ai_idea_lampiran';

    public const JENIS_GAMBAR = 'gambar';
    public const JENIS_TAUTAN = 'tautan';

    protected $fillable = ['idea_id', 'jenis', 'isi', 'judul', 'urutan'];

    protected $casts = ['urutan' => 'integer'];

    public function idea()
    {
        return $this->belongsTo(Idea::class, 'idea_id');
    }

    /**
     * Alamat yang bisa dibuka browser.
     *
     * Gambar disimpan sebagai path, jadi URL-nya dirakit saat dibaca: kalau
     * domainnya berganti, lampiran lama ikut pindah sendiri.
     */
    public function alamat(): string
    {
        if ($this->jenis !== self::JENIS_GAMBAR) {
            return $this->isi;
        }

        return rtrim((string) config('app.url'), '/').'/storage/'.ltrim($this->isi, '/');
    }

    /** Buang berkasnya juga saat barisnya dihapus; file yatim tidak ada gunanya. */
    public function hapusBerkas(): void
    {
        if ($this->jenis === self::JENIS_GAMBAR && $this->isi !== '') {
            Storage::disk('public')->delete($this->isi);
        }
    }
}
