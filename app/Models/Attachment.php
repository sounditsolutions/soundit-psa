<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;

class Attachment extends Model
{
    use SoftDeletes;

    protected $guarded = [];

    protected $casts = [
        'size_bytes' => 'integer',
        'is_inline' => 'boolean',
    ];

    // ── Relations ──

    public function attachable(): MorphTo
    {
        return $this->morphTo();
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    // ── Helpers ──

    public function isImage(): bool
    {
        return in_array($this->mime_type, [
            'image/png', 'image/jpeg', 'image/gif', 'image/webp',
        ], true);
    }

    /**
     * Whether the portal may show this file, which hangs on the ticket itself. A file with no
     * staff uploader (from a mail or a portal upload) may be shown. A staff upload stays on the
     * ticket until a note with its address is saved, so it can be meant for a private note: it is
     * shown only when a note the portal shows holds its address and staff wrote or edited that
     * note. An address in a text only a client wrote does not count, because a client can type any
     * address. The ticket's description does not count: it does not record who wrote it.
     */
    public function isPortalVisibleOnTicket(Ticket $ticket): bool
    {
        if ($this->uploaded_by === null) {
            return true;
        }

        $address = "%/attachments/{$this->id}/%";

        return TicketNote::portalVisible()
            ->where('ticket_id', $ticket->id)
            ->where(fn ($q) => $q->whereNotNull('author_id')->orWhereNotNull('edited_by'))
            ->where(fn ($q) => $q->where('body', 'like', $address)->orWhere('body_html', 'like', $address))
            ->exists();
    }

    // ── Accessors ──

    public function getUrlAttribute(): string
    {
        return route('attachments.show', [$this->id, $this->filename]);
    }

    // ── Lifecycle ──

    protected static function booted(): void
    {
        static::forceDeleting(function (Attachment $attachment) {
            Storage::disk('local')->delete($attachment->storage_path);
        });
    }
}
