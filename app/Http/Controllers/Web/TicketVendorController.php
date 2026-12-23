<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Ticket;
use App\Models\Vendor;
use App\Services\Vendors\VendorService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The Vendors card on a ticket: any signed-in staff user links and unlinks. A missing or
 * unknown vendor is refused here; every other refusal is VendorService's.
 */
class TicketVendorController extends Controller
{
    private const PICKER_LIMIT = 20;

    public function __construct(private readonly VendorService $vendors) {}

    /** The picker's matches: active vendors that are not on this ticket yet. */
    public function options(Request $request, Ticket $ticket): JsonResponse
    {
        $search = is_string($request->query('q')) ? trim($request->query('q')) : '';
        $matches = Vendor::active()->search($search);

        $vendors = (clone $matches)
            ->whereNotIn('id', $ticket->vendors()->select('vendors.id'))
            ->orderBy('name')->orderBy('id')->limit(self::PICKER_LIMIT)
            ->get(['id', 'name', 'what_we_buy']);

        return response()->json([
            'vendors' => $vendors,
            // False with no vendors when the only matches are already linked: the picker says that instead.
            'no_match' => $vendors->isEmpty() && ! $matches->exists(),
        ]);
    }

    public function store(Request $request, Ticket $ticket): RedirectResponse
    {
        $linked = $this->orBackToTicket($ticket, function () use ($request, $ticket): bool {
            $data = $request->validate(['vendor_id' => ['bail', 'required', 'integer', 'exists:vendors,id']]);

            return $this->vendors->linkTicket($ticket, Vendor::findOrFail($data['vendor_id']), $request->user());
        });

        $page = redirect()->route('tickets.show', $ticket);

        return $linked
            ? $page->with('success', 'Vendor linked.')
            : $page->with('vendorNotice', 'This vendor is already linked.');
    }

    public function destroy(Ticket $ticket, Vendor $vendor): RedirectResponse
    {
        $this->orBackToTicket($ticket, fn () => $this->vendors->unlinkTicket($ticket, $vendor));

        return redirect()->route('tickets.show', $ticket)->with('success', 'Vendor unlinked.');
    }

    /** Refusals go to the ticket page in their own bag, shown in the Vendors card and nowhere else. */
    private function orBackToTicket(Ticket $ticket, Closure $change): mixed
    {
        try {
            return $change();
        } catch (ValidationException $e) {
            throw $e->errorBag('vendors')->redirectTo(route('tickets.show', $ticket));
        }
    }
}
