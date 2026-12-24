<?php

namespace App\Services\Vendors;

use App\Models\Person;
use App\Models\Ticket;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorContact;
use App\Rules\StrictEmailAddress;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The one write path for vendors, vendor contacts and ticket links. Every surface
 * that saves them goes through here, so the save rules, and the merged-ticket and
 * inactive-vendor refusals, are the same on every surface. The agent tools also refuse
 * held tickets and tickets with no client; that check is theirs.
 *
 * A refusal is a ValidationException keyed by field. Its messages never repeat the
 * submitted address or name a person or staff user, because callers log them. When
 * the address check finds another vendor holding it, the message gives that vendor's id.
 *
 * There is no delete: vendors and contacts are deactivated and reactivated.
 */
class VendorService
{
    // StrictEmailAddress::RULES leaves an address one spelling, which is what assertAddressFree() compares.
    // No max on the addresses: email:strict refuses one over 254 characters, and the columns hold 255.
    private const VENDOR_RULES = [
        'name' => ['required', 'string', 'max:255'],
        'what_we_buy' => ['nullable', 'string', 'max:255'],
        'support_email' => ['bail', 'nullable', 'string', ...StrictEmailAddress::RULES],
        'support_portal_url' => ['nullable', 'string', 'url:http,https', 'max:500'],
        'account_number' => ['nullable', 'string', 'max:100'],
        'relationship_owner_id' => ['nullable', 'integer', 'regex:/^[1-9][0-9]*$/D', 'exists:users,id'],
        'notes' => ['nullable', 'string', 'max:10000'],
        'is_active' => ['required', 'boolean'],
    ];

    private const CONTACT_RULES = [
        'name' => ['required', 'string', 'max:255'],
        'email' => ['bail', 'required', 'string', ...StrictEmailAddress::RULES],
        'phone' => ['nullable', 'string', 'max:50'],
        'role' => ['nullable', 'string', 'max:100'],
        'is_active' => ['required', 'boolean'],
    ];

    /** The settings row that every vendor and contact save locks. It holds no value. */
    private const ADDRESS_LOCK = 'vendor_address_lock';

    private const ADDRESS_CHARACTERS_REFUSAL = "A vendor address can use only unaccented English letters, digits and ordinary keyboard symbols, and no domain part can start with xn--. Check for an accent, a curly quote or a hidden character picked up when copying, and correct it if it is a copying mistake. If the vendor's real address is written that way, do not change it to fit. Say so on the ticket, and an administrator will email the vendor directly.";

    /** @param array<string, mixed> $data */
    public function createVendor(array $data): Vendor
    {
        return $this->saveVendor(new Vendor, $data);
    }

    /** @param array<string, mixed> $data only the fields to change */
    public function updateVendor(Vendor $vendor, array $data): Vendor
    {
        return $this->saveVendor($vendor, $data);
    }

    /** @param array<string, mixed> $data */
    public function createContact(Vendor $vendor, array $data): VendorContact
    {
        return $this->saveContact(new VendorContact(['vendor_id' => $vendor->id]), $data);
    }

    /** @param array<string, mixed> $data only the fields to change */
    public function updateContact(VendorContact $contact, array $data): VendorContact
    {
        return $this->saveContact($contact, $data);
    }

    /** @return bool false when the vendor was already linked; the first link is kept as it was */
    public function linkTicket(Ticket $ticket, Vendor $vendor, ?User $user = null, ?string $label = null): bool
    {
        try {
            return DB::transaction(function () use ($ticket, $vendor, $user, $label): bool {
                // Locked and read again, as a ticket merge does, so a link to the ticket being merged away is
                // either there for the merge to move or refused here. unlinkTicket() takes the same lock, so an
                // unlink cannot fall between the check for an existing link and the answer.
                $mergedIntoId = Ticket::lockForUpdate()->findOrFail($ticket->id)->parent_ticket_id;
                if ($mergedIntoId !== null) {
                    $this->refuse('ticket_id', "This ticket was merged into ticket {$mergedIntoId}. A vendor cannot be linked to a merged ticket.");
                }

                if (! Vendor::lockForUpdate()->findOrFail($vendor->id)->is_active) {
                    $this->refuse('vendor_id', 'This vendor is inactive. Reactivate the vendor before linking it to a ticket.');
                }

                if ($ticket->vendors()->whereKey($vendor->id)->exists()) {
                    return false;
                }

                $ticket->vendors()->attach($vendor->id, [
                    'linked_by_user_id' => $user?->id,
                    'linked_by_label' => $label,
                ]);

                return true;
            });
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }

    public function unlinkTicket(Ticket $ticket, Vendor $vendor): void
    {
        DB::transaction(function () use ($ticket, $vendor): void {
            // Ticket first, as in linkTicket() and a ticket merge.
            Ticket::lockForUpdate()->find($ticket->id);

            if ($ticket->vendors()->detach($vendor->id) === 0) {
                $this->refuse('vendor_id', 'This vendor is not linked to this ticket.');
            }
        });
    }

    /**
     * For a ticket merge. The caller must already hold the lock on both ticket rows, as
     * TicketService::mergeTickets() does; only the link rows are locked here. A vendor linked to both tickets keeps the link $to already has.
     * The other rows move whole, so who linked the vendor is kept. An inactive vendor's link moves too.
     * Only those duplicates are deleted. A link from $from to any other vendor is never removed.
     *
     * @return int the number of links moved
     */
    public function moveTicketLinks(Ticket $from, Ticket $to): int
    {
        return DB::transaction(function () use ($from, $to): int {
            // Locked, so a vendor counted as linked to $to cannot be unlinked before the delete below.
            $kept = DB::table('ticket_vendor')->where('ticket_id', $to->id)->lockForUpdate()->pluck('vendor_id')->all();

            $moved = DB::table('ticket_vendor')
                ->where('ticket_id', $from->id)
                ->whereNotIn('vendor_id', $kept)
                ->update(['ticket_id' => $to->id]);
            DB::table('ticket_vendor')->where('ticket_id', $from->id)->whereIn('vendor_id', $kept)->delete();

            return $moved;
        });
    }

    /** @param array<string, mixed> $data */
    private function saveVendor(Vendor $vendor, array $data): Vendor
    {
        $valid = $this->validated($vendor, $data, self::VENDOR_RULES, 'support_email');

        return DB::transaction(function () use ($vendor, $valid): Vendor {
            $this->lockAddresses($vendor);
            $vendor->fill($valid);
            $reactivated = $vendor->exists && $vendor->isDirty('is_active') && $vendor->is_active;

            // An address that did not change is not re-checked, so an overlap created later
            // elsewhere never blocks an unrelated edit. Reactivating a vendor re-checks its support
            // address and its active contacts. An inactive contact is re-checked when it is itself
            // reactivated.
            if ($vendor->support_email !== null && ($vendor->isDirty('support_email') || $reactivated)) {
                $this->assertAddressFree('support_email', $vendor->support_email, $vendor->id);
            }
            if ($reactivated) {
                foreach ($vendor->contacts()->where('is_active', true)->sharedLock()->get() as $contact) {
                    $this->assertAddressFree('is_active', $contact->email, $vendor->id, "Contact {$contact->id} blocks reactivation. ");
                }
            }

            $vendor->save();

            return $vendor;
        });
    }

    /** @param array<string, mixed> $data */
    private function saveContact(VendorContact $contact, array $data): VendorContact
    {
        $valid = $this->validated($contact, $data, self::CONTACT_RULES, 'email');

        return DB::transaction(function () use ($contact, $valid): VendorContact {
            $this->lockAddresses($contact);
            $contact->fill($valid);
            $reactivated = $contact->exists && $contact->isDirty('is_active') && $contact->is_active;

            if ($contact->isDirty('email') || $reactivated) {
                $this->assertAddressFree('email', $contact->email, (int) $contact->vendor_id);
            }
            if ($contact->isDirty('email')
                && VendorContact::where('email', $contact->email)->whereKeyNot($contact->id ?? 0)->exists()) {
                $this->refuseDuplicateContact();
            }

            try {
                // Own savepoint, so a duplicate undoes only this insert or update.
                DB::transaction(fn () => $contact->save());
            } catch (UniqueConstraintViolationException) {
                $this->refuseDuplicateContact();
            }

            return $contact;
        });
    }

    /**
     * Makes vendor and contact saves wait for each other until the outermost transaction ends,
     * then reads the record again, because it may have changed since the caller loaded it.
     *
     * One statement both creates the settings row when it is missing and takes its exclusive
     * lock. An INSERT IGNORE followed by SELECT ... FOR UPDATE would let two saves each hold a
     * shared lock and deadlock.
     *
     * Lock order: this row, then the record being saved, then the other vendors and contacts.
     * linkTicket(), unlinkTicket() and a ticket merge never take this row, and a save never
     * takes a ticket. So nothing that holds a vendor or a ticket waits for a save to begin.
     */
    private function lockAddresses(Vendor|VendorContact $record): void
    {
        DB::table('settings')->upsert([['key' => self::ADDRESS_LOCK]], ['key'], ['key']);

        if ($record->exists) {
            $current = $record->newQuery()->lockForUpdate()->findOrFail($record->getKey());
            $record->setRawAttributes($current->getAttributes(), true);
        }
    }

    /**
     * Trim and validate the known fields, then lower-case the address. A new record is checked
     * against every rule; an update only against the fields that were sent.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, array<int, string>>  $rules
     * @return array<string, mixed>
     */
    private function validated(Vendor|VendorContact $record, array $data, array $rules, string $emailField): array
    {
        $data = array_intersect_key($data, $rules);
        foreach ($data as $field => $value) {
            if (is_string($value)) {
                $value = trim($value);
                $data[$field] = $value === '' ? null : $value;
            }
        }

        if ($record->exists) {
            $rules = array_intersect_key($rules, $data);
        } else {
            $data += ['is_active' => true];
        }

        $valid = Validator::make($data, $rules, [
            'ascii' => self::ADDRESS_CHARACTERS_REFUSAL,
            'not_regex' => self::ADDRESS_CHARACTERS_REFUSAL,
        ])->validate();

        // After the rules, so they see the trimmed address before its case is changed: lower-casing
        // can turn a character that is not a plain letter into one, as mb_strtolower() does to the
        // Kelvin sign.
        if (isset($valid[$emailField])) {
            $valid[$emailField] = strtolower($valid[$emailField]);
        }

        return $valid;
    }

    /**
     * $vendorId is the vendor being saved, whose own addresses are allowed to repeat.
     *
     * Vendors and contacts are locking reads: they see what the save before this one committed,
     * also when the caller's transaction had read before it waited. People and staff users are
     * plain reads, and their saves do not wait for this one.
     */
    private function assertAddressFree(string $field, string $email, ?int $vendorId, string $prefix = ''): void
    {
        if (Person::query()->active()->whereEmailMatch($email)->exists()) {
            $this->refuse($field, $prefix."This address belongs to a person in People. A vendor address must be the vendor's own. If it really is the vendor's, remove it from that person first.");
        }

        if (User::query()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
            $this->refuse($field, $prefix.'This address belongs to a staff user. Use an address at the vendor.');
        }

        $other = Vendor::where('support_email', $email)->whereKeyNot($vendorId ?? 0)->sharedLock()->value('id');
        if ($other !== null) {
            $this->refuse($field, $prefix."This address is the support email of another vendor (vendor {$other}). Use that vendor, or change the address there first.");
        }

        $other = VendorContact::where('email', $email)->where('vendor_id', '!=', $vendorId ?? 0)->sharedLock()->value('vendor_id');
        if ($other !== null) {
            $this->refuse($field, $prefix."This address belongs to a contact of another vendor (vendor {$other}). Use that vendor, or change the address there first.");
        }
    }

    private function refuseDuplicateContact(): never
    {
        $this->refuse('email', 'This address already belongs to a vendor contact. Update or reactivate that contact instead.');
    }

    private function refuse(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
