<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Vendor;
use App\Models\VendorContact;
use App\Services\Vendors\VendorService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The vendor contact form and its Deactivate and Reactivate buttons. Admin routes with
 * scoped bindings, so a contact is found only under its own vendor. The save rules live
 * in VendorService.
 */
class VendorContactController extends Controller
{
    private const FIELDS = ['name', 'role', 'email', 'phone'];

    public function __construct(private readonly VendorService $vendors) {}

    public function create(Vendor $vendor)
    {
        return view('vendors.contacts.create', ['vendor' => $vendor, 'contact' => new VendorContact]);
    }

    public function store(Request $request, Vendor $vendor): RedirectResponse
    {
        try {
            $this->vendors->createContact($vendor, $request->only(self::FIELDS));
        } catch (ValidationException $e) {
            throw $e->redirectTo(route('vendors.contacts.create', $vendor));
        }

        return redirect()->route('vendors.show', $vendor)->with('success', 'Contact added.');
    }

    public function edit(Vendor $vendor, VendorContact $contact)
    {
        return view('vendors.contacts.edit', ['vendor' => $vendor, 'contact' => $contact]);
    }

    public function update(Request $request, Vendor $vendor, VendorContact $contact): RedirectResponse
    {
        $input = $request->only([...self::FIELDS, 'is_active']);
        // The box was not changed on the form: leave Active alone, someone may have changed it since the form was opened.
        if ($request->input('is_active') === $request->input('is_active_was')) {
            unset($input['is_active']);
        }
        try {
            $this->vendors->updateContact($contact, $input);
        } catch (ValidationException $e) {
            throw $e->redirectTo(route('vendors.contacts.edit', [$vendor, $contact]));
        }

        return redirect()->route('vendors.show', $vendor)->with('success', 'Changes saved.');
    }

    public function deactivate(Vendor $vendor, VendorContact $contact): RedirectResponse
    {
        return $this->setActive($vendor, $contact, false, 'Contact deactivated.');
    }

    public function reactivate(Vendor $vendor, VendorContact $contact): RedirectResponse
    {
        return $this->setActive($vendor, $contact, true, 'Contact reactivated.');
    }

    private function setActive(Vendor $vendor, VendorContact $contact, bool $active, string $done): RedirectResponse
    {
        $page = route('vendors.show', $vendor);
        try {
            $this->vendors->updateContact($contact, ['is_active' => $active]);
        } catch (ValidationException $e) {
            // Its own bag, so the vendor page shows the refusal under this contact's row.
            throw $e->errorBag('contact-'.$contact->id)->redirectTo($page);
        }

        return redirect($page)->with('success', $done);
    }
}
