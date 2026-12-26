<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class NinjaWebhook extends Model
{
    protected $fillable = [
        'activity_type',
        'ninja_device_id',
        'payload',
        'status',
        'attempts',
        'error',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'processed_at' => 'datetime',
        ];
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function markProcessed(): void
    {
        $this->update([
            'status' => 'processed',
            'processed_at' => now(),
        ]);
    }

    public function markSkipped(string $reason): void
    {
        $this->update([
            'status' => 'skipped',
            'error' => $reason,
            'processed_at' => now(),
        ]);
    }

    /**
     * Failed after one try, with no retry to come. markFailed() below leaves the
     * row 'pending' until its third call.
     */
    public function markRefused(string $error): void
    {
        $this->increment('attempts');
        $this->update([
            'error' => $error,
            'status' => 'failed',
        ]);
    }

    public function markFailed(string $error): void
    {
        $this->increment('attempts');
        $this->update([
            'error' => $error,
            'status' => $this->attempts >= 3 ? 'failed' : 'pending',
        ]);
    }
}
