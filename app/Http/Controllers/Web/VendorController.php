<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Vendors\VendorService;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Vendor list, page and form. All staff read; the routes that change a vendor are in the
 * admin group. The save rules live in VendorService: input goes to it as sent, and its
 * refusals are shown on the page the user came from.
 */
class VendorController extends Controller
{
    private const FIELDS = ['name', 'what_we_buy', 'support_email', 'support_portal_url', 'account_number', 'relationship_owner_id', 'notes'];

    public function __construct(private readonly VendorService $vendors) {}

    public function index(Request $request)
    {
        $status = in_array($request->query('status'), ['active', 'inactive'], true) ? $request->query('status') : 'all';
        $search = is_string($request->query('search')) ? trim($request->query('search')) : '';

        $vendors = Vendor::query()
            ->when($status !== 'all', fn ($q) => $q->where('is_active', $status === 'active'))
            ->search($search)
            ->with('relationshipOwner:id,name')
            ->withCount(['contacts', 'tickets'])
            ->orderByDesc('is_active')->orderBy('name')->orderBy('id')
            ->paginate(50)
            ->withQueryString();

        return view('vendors.index', [
            'vendors' => $vendors,
            'status' => $status,
            'search' => $search,
        ]);
    }

    public function show(Vendor $vendor)
    {
        $tickets = $vendor->tickets()
            ->with('client:id,name')
            ->orderByDesc('ticket_vendor.id')
            ->paginate(25, ['tickets.id', 'tickets.halo_id', 'tickets.subject', 'tickets.status', 'tickets.client_id']);

        return view('vendors.show', [
            'vendor' => $vendor->load('relationshipOwner:id,name'),
            'contacts' => $vendor->contacts()->orderByDesc('is_active')->orderBy('name')->orderBy('id')->get(),
            'tickets' => $tickets,
            'linkers' => User::whereKey($tickets->pluck('pivot.linked_by_user_id')->filter())->pluck('name', 'id'),
        ]);
    }

    public function create()
    {
        return view('vendors.create', ['vendor' => new Vendor, 'users' => $this->owners()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $vendor = $this->orBackTo(route('vendors.create'), fn () => $this->vendors->createVendor($request->only(self::FIELDS)));

        return redirect()->route('vendors.show', $vendor)->with('success', 'Vendor created.');
    }

    public function edit(Vendor $vendor)
    {
        return view('vendors.edit', ['vendor' => $vendor, 'users' => $this->owners($vendor->relationship_owner_id)]);
    }

    public function update(Request $request, Vendor $vendor): RedirectResponse
    {
        $this->orBackTo(route('vendors.edit', $vendor), fn () => $this->vendors->updateVendor($vendor, $request->only([...self::FIELDS, 'is_active'])));

        return redirect()->route('vendors.show', $vendor)->with('success', 'Changes saved.');
    }

    public function deactivate(Vendor $vendor): RedirectResponse
    {
        return $this->setActive($vendor, false, 'Vendor deactivated.');
    }

    public function reactivate(Vendor $vendor): RedirectResponse
    {
        return $this->setActive($vendor, true, 'Vendor reactivated.');
    }

    private function setActive(Vendor $vendor, bool $active, string $done): RedirectResponse
    {
        $page = route('vendors.show', $vendor);
        $this->orBackTo($page, fn () => $this->vendors->updateVendor($vendor, ['is_active' => $active]));

        return redirect($page)->with('success', $done);
    }

    /** Send a refusal to the page the form or button is on, whatever the Referer says. */
    private function orBackTo(string $url, Closure $save): mixed
    {
        try {
            return $save();
        } catch (ValidationException $e) {
            throw $e->redirectTo($url);
        }
    }

    /** Active staff, plus the current owner: leaving an inactive one out would clear it on the next save. */
    private function owners(?int $currentId = null): Collection
    {
        return User::query()
            ->where(fn ($q) => $q->active()->orWhere('id', $currentId))
            ->orderBy('name')->get(['id', 'name']);
    }
}
