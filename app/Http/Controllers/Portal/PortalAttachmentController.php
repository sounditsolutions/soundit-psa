<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Portal\Concerns\ChecksPortalTicketAccess;
use App\Models\Attachment;
use App\Models\Ticket;
use App\Models\TicketNote;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PortalAttachmentController extends Controller
{
    use ChecksPortalTicketAccess;

    /**
     * A file opens for a person who may see its ticket, when the portal shows the note it is on
     * or, for a file on the ticket itself, when Attachment::isPortalVisibleOnTicket() allows it.
     * Every refusal is the same 404 as for a file that does not exist. The id is looked up here
     * and not by route binding, whose 404 can carry a message of its own.
     */
    public function show(Request $request, string $attachment, string $filename): StreamedResponse
    {
        $file = ctype_digit($attachment) ? Attachment::find($attachment) : null;

        abort_if($file === null || $file->filename !== $filename, 404);
        abort_unless($this->mayOpen($request, $file), 404);
        abort_unless(Storage::disk('local')->exists($file->storage_path), 404);

        $disposition = $file->isImage() ? 'inline' : 'attachment';

        return Storage::disk('local')->response(
            $file->storage_path,
            $file->original_filename,
            [
                'Content-Type' => $file->mime_type,
                'Content-Disposition' => "{$disposition}; filename=\"".str_replace(['"', "\r", "\n"], '', $file->original_filename).'"',
            ],
        );
    }

    private function mayOpen(Request $request, Attachment $file): bool
    {
        if ($file->attachable_type === TicketNote::class) {
            $note = TicketNote::portalVisible()->find($file->attachable_id);
            $ticket = $note === null ? null : Ticket::find($note->ticket_id);
        } elseif ($file->attachable_type === Ticket::class) {
            $ticket = Ticket::find($file->attachable_id);
            if ($ticket !== null && ! $file->isPortalVisibleOnTicket($ticket)) {
                return false;
            }
        } else {
            return false;
        }

        return $ticket !== null && $this->portalTicketRefusal(
            $ticket,
            $request->attributes->get('portal_client_id'),
            $request->attributes->get('portal_person'),
        ) === null;
    }
}
