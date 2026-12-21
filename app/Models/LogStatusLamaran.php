<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LogStatusLamaran extends Model
{
    protected $table = 'log_status_lamaran';
    public $timestamps = false; // Kita pakai 'dibuat_pada' manual atau useCurrent()

    protected $fillable = [
        'id_lamaran',
        'status_lama',
        'status_baru',
        'keterangan',
        'dibuat_pada',
    ];

    protected $casts = [
        'dibuat_pada' => 'datetime',
    ];

    public function lamaran()
    {
        return $this->belongsTo(Lamaran::class, 'id_lamaran', 'id_lamaran');
    }

    protected static function booted(): void
    {
        static::creating(function (self $log): void {
            // Pastikan timestamp selalu berasal dari backend (config('app.timezone')),
            // bukan default CURRENT_TIMESTAMP sesi database yang bisa berbeda timezone.
            if ($log->dibuat_pada === null) {
                $log->dibuat_pada = now();
            }
        });
    }
}
