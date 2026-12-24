<?php

namespace App\Services\Mcp;

use App\Enums\TechnicianTier;
use App\Models\TechnicianActionLog;
use App\Models\Ticket;
use App\Models\Vendor;
use App\Models\VendorContact;
use App\Services\Vendors\VendorService;
use App\Support\TechnicianConfig;
use Closure;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PDOException;

/**
 * Read and manage vendors, their contacts and their ticket links over MCP. Explicit
 * grant only (McpStaffController::toolAllowed()).
 *
 * Vendors are global, so no tool takes a client_id; the controller refuses one. The
 * save rules live in VendorService, not here. Undeclared arguments are refused by the
 * controller against the published schema before a call reaches this class.
 *
 * Audit rows carry record ids, field names and the active flag, never any other saved value.
 */
class StaffPsaVendorToolExecutor
{
    /** The names handles() accepts. definitions() and execute() repeat them. */
    public const TOOLS = [
        'list_vendors',
        'get_vendor',
        'create_vendor',
        'update_vendor',
        'create_vendor_contact',
        'update_vendor_contact',
        'link_ticket_vendor',
        'unlink_ticket_vendor',
    ];

    private const LIST_DEFAULT_LIMIT = 100;

    private const LIST_MAX_LIMIT = 500;

    private const LINKED_TICKETS_LIMIT = 200;

    private const UNCHANGED = 'Nothing was changed; the record already had these values.';

    public function __construct(private readonly VendorService $vendors) {}

    public static function handles(string $toolName): bool
    {
        return in_array($toolName, self::TOOLS, true);
    }

    /** @return array<int, array<string, mixed>> */
    public static function definitions(): array
    {
        $vendorId = ['type' => 'integer', 'description' => 'The vendor ID, from list_vendors.'];
        $ticketId = ['type' => 'integer', 'description' => 'The ticket ID. The server derives the client from this ticket.'];

        $vendorFields = [
            'name' => ['type' => 'string', 'description' => 'Vendor name.'],
            'what_we_buy' => ['type' => ['string', 'null'], 'description' => 'What we buy from this vendor.'],
            'support_email' => ['type' => ['string', 'null'], 'description' => 'The vendor\'s support address. Stored in lower case.'],
            'support_portal_url' => ['type' => ['string', 'null'], 'description' => 'The vendor\'s support portal, starting http:// or https://.'],
            'account_number' => ['type' => ['string', 'null'], 'description' => 'Our account or partner number with this vendor.'],
            'relationship_owner_id' => ['type' => ['integer', 'null'], 'description' => 'Staff user ID of the person who holds this relationship.'],
            'notes' => ['type' => ['string', 'null'], 'description' => 'Internal notes, meant for all staff. No passwords or keys here.'],
        ];
        $contactFields = [
            'name' => ['type' => 'string', 'description' => 'Contact name.'],
            'email' => ['type' => 'string', 'description' => 'Contact address, unique across vendor contacts. Stored in lower case.'],
            'phone' => ['type' => ['string', 'null'], 'description' => 'Contact phone number.'],
            'role' => ['type' => ['string', 'null'], 'description' => 'What this contact does at the vendor.'],
        ];
        $addressRule = 'An address held by an active person, a staff user or another vendor is refused.';
        $changedAddressRule = 'A changed address is refused if an active person, a staff user or another vendor holds it. An unchanged address is not checked again, except on reactivation';

        return [
            self::tool('list_vendors', 'List vendors (the companies we buy from): id, name, what we buy, support email, active flag and number of contacts. Active vendors only by default. The response reports total and truncated. Requires an explicit token grant.', [
                'search' => ['type' => 'string', 'description' => 'Fragment of the name or of what we buy.'],
                'include_inactive' => ['type' => 'boolean', 'description' => 'Include inactive vendors. Defaults to false.'],
                'limit' => ['type' => 'integer', 'description' => 'Max rows (default 100, cap 500).'],
            ]),
            self::tool('get_vendor', 'Get one vendor in full: its details, every contact including inactive ones, and the IDs of linked tickets, newest link first (up to 200, with the total). Tickets held for staff verification and deleted tickets are left out of the list and the total. Requires an explicit token grant.', [
                'vendor_id' => $vendorId,
            ], ['vendor_id']),
            self::tool('create_vendor', "Create a vendor immediately. {$addressRule} Writes an action audit row. Requires an explicit token grant.", $vendorFields, ['name']),
            self::tool('update_vendor', "Update a vendor immediately. Only the fields sent are changed; null clears an optional field. Vendors are never deleted: set is_active to false to deactivate one and true to reactivate it. {$changedAddressRule}, which checks the support address and the active contacts. Writes an action audit row when a value changes. Requires an explicit token grant.", [
                'vendor_id' => $vendorId,
                ...$vendorFields,
                'is_active' => ['type' => 'boolean', 'description' => 'false deactivates the vendor, true reactivates it.'],
            ], ['vendor_id']),
            self::tool('create_vendor_contact', "Add a contact to a vendor immediately. A vendor contact is not a client contact or a person record. {$addressRule} The address may equal its own vendor's support email. Writes an action audit row. Requires an explicit token grant.", [
                'vendor_id' => $vendorId,
                ...$contactFields,
            ], ['vendor_id', 'name', 'email']),
            self::tool('update_vendor_contact', "Update a vendor contact immediately. Only the fields sent are changed; null clears an optional field. Contacts are never deleted: set is_active to false to deactivate one and true to reactivate it. {$changedAddressRule}. Writes an action audit row when a value changes. Requires an explicit token grant.", [
                'vendor_contact_id' => ['type' => 'integer', 'description' => 'The vendor contact ID, from get_vendor.'],
                ...$contactFields,
                'is_active' => ['type' => 'boolean', 'description' => 'false deactivates the contact, true reactivates it.'],
            ], ['vendor_contact_id']),
            self::tool('link_ticket_vendor', 'Link a vendor to a ticket immediately, recording who linked it. An inactive vendor is refused, and so is a ticket that was merged into another; the refusal gives the ID of the ticket it was merged into, which may itself have been merged since. Linking a vendor that is already linked changes nothing. Writes an action audit row when it adds a link. Requires an explicit token grant.', [
                'ticket_id' => $ticketId,
                'vendor_id' => $vendorId,
            ], ['ticket_id', 'vendor_id']),
            self::tool('unlink_ticket_vendor', 'Remove the link between a vendor and a ticket immediately. The vendor and the ticket are otherwise unchanged. Works on a merged ticket too. Writes an action audit row. Requires an explicit token grant.', [
                'ticket_id' => $ticketId,
                'vendor_id' => $vendorId,
            ], ['ticket_id', 'vendor_id']),
        ];
    }

    /** @return array<string, mixed> */
    public function execute(string $name, array $arguments, string $actorLabel): array
    {
        $write = fn (Closure $action): array => $this->write($action);

        try {
            return match ($name) {
                'list_vendors' => $this->listVendors($arguments),
                'get_vendor' => $this->getVendor($arguments),
                'create_vendor' => $write(fn (): array => $this->createVendor($arguments, $actorLabel)),
                'update_vendor' => $write(fn (): array => $this->updateVendor($arguments, $actorLabel)),
                'create_vendor_contact' => $write(fn (): array => $this->createContact($arguments, $actorLabel)),
                'update_vendor_contact' => $write(fn (): array => $this->updateContact($arguments, $actorLabel)),
                'link_ticket_vendor' => $write(fn (): array => $this->linkTicket($arguments, $actorLabel)),
                'unlink_ticket_vendor' => $write(fn (): array => $this->unlinkTicket($arguments, $actorLabel)),
                default => ['error' => "Unknown vendor tool: {$name}"],
            };
        } catch (ValidationException $e) {
            return ['error' => $e->validator->errors()->first()];
        } catch (PDOException $e) {
            // Covers QueryException and the DeadlockException a nested transaction throws. Both
            // messages hold the bound values, and the controller audits a thrown message.
            // Each nested transaction wraps a deadlock in an exception with code 0; the SQLSTATE is on the original.
            for ($cause = $e; $cause instanceof DeadlockException; $cause = $cause->getPrevious());
            Log::warning('[Vendors] Vendor tool database error', ['tool' => $name, 'sqlstate' => $cause?->getCode()]);

            return ['error' => 'A database error stopped this call. Nothing was changed.'];
        }
    }

    /** The change and its audit row commit together or not at all. @return array<string, mixed> */
    private function write(Closure $action): array
    {
        if (TechnicianConfig::killSwitchEngaged()) {
            return ['error' => 'Technician kill-switch engaged; vendor write refused. Nothing was changed.'];
        }

        return DB::transaction($action);
    }

    /** @return array<string, mixed> */
    private function listVendors(array $arguments): array
    {
        $validated = Validator::make($arguments, [
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'include_inactive' => ['sometimes', 'boolean'],
            'limit' => ['sometimes', 'integer'],
        ])->validate();

        $query = Vendor::query();
        if (! ($validated['include_inactive'] ?? false)) {
            $query->active();
        }
        if (($search = trim((string) ($validated['search'] ?? ''))) !== '') {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $query->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('what_we_buy', 'like', $like));
        }

        $total = (clone $query)->count();
        $limit = min(max((int) ($validated['limit'] ?? self::LIST_DEFAULT_LIMIT), 1), self::LIST_MAX_LIMIT);
        $vendors = $query->withCount('contacts')->orderBy('name')->orderBy('id')->limit($limit)->get()
            ->map(fn (Vendor $vendor): array => [
                'id' => $vendor->id,
                'name' => $vendor->name,
                'what_we_buy' => $vendor->what_we_buy,
                'support_email' => $vendor->support_email,
                'is_active' => $vendor->is_active,
                'contacts_count' => $vendor->contacts_count,
            ])->all();

        return ['vendors' => $vendors, 'count' => count($vendors), 'total' => $total, 'truncated' => $total > count($vendors)];
    }

    /** @return array<string, mixed> */
    private function getVendor(array $arguments): array
    {
        $vendor = $this->vendorFor($arguments);
        $tickets = $vendor->tickets()->automationVisible();
        $total = (clone $tickets)->count();

        return [
            ...$vendor->only(['id', 'name', 'what_we_buy', 'support_email', 'support_portal_url', 'account_number', 'relationship_owner_id']),
            'relationship_owner' => $vendor->relationshipOwner?->name,
            'notes' => $vendor->notes,
            'is_active' => $vendor->is_active,
            'contacts' => $vendor->contacts()->orderBy('name')->orderBy('id')->get()
                ->map(fn (VendorContact $contact): array => $contact->only(['id', 'name', 'email', 'phone', 'role', 'is_active']))
                ->all(),
            'linked_ticket_ids' => $tickets->orderByDesc('ticket_vendor.id')->limit(self::LINKED_TICKETS_LIMIT)
                ->pluck('tickets.id')->all(),
            'linked_tickets_total' => $total,
            'updated_at' => $vendor->updated_at?->toISOString(),
        ];
    }

    /** @return array<string, mixed> */
    private function createVendor(array $arguments, string $actorLabel): array
    {
        $vendor = $this->vendors->createVendor($arguments);
        $this->audit('create_vendor', $vendor->id, $actorLabel, 'Vendor created. Fields: '.$this->savedFieldNames($vendor, $arguments).'.');

        return ['success' => true, 'vendor_id' => $vendor->id, 'name' => $vendor->name, 'message' => 'Vendor created.'];
    }

    /** @return array<string, mixed> */
    private function updateVendor(array $arguments, string $actorLabel): array
    {
        $vendor = $this->vendorFor($arguments);
        unset($arguments['vendor_id']);
        $this->requireFields($arguments);

        $vendor = $this->vendors->updateVendor($vendor, $arguments);
        $changes = $this->changes($vendor);
        if ($changes !== null) {
            $this->audit('update_vendor', $vendor->id, $actorLabel, "Vendor updated. {$changes}");
        }

        return ['success' => true, 'vendor_id' => $vendor->id, 'name' => $vendor->name, 'is_active' => $vendor->is_active, 'message' => $changes === null ? self::UNCHANGED : 'Vendor updated.'];
    }

    /** @return array<string, mixed> */
    private function createContact(array $arguments, string $actorLabel): array
    {
        $vendor = $this->vendorFor($arguments);
        unset($arguments['vendor_id']);

        $contact = $this->vendors->createContact($vendor, $arguments);
        $this->audit('create_vendor_contact', $vendor->id, $actorLabel, "Contact {$contact->id} created. Fields: ".$this->savedFieldNames($contact, $arguments).'.');

        return ['success' => true, 'vendor_id' => $vendor->id, 'vendor_contact_id' => $contact->id, 'message' => 'Vendor contact created.'];
    }

    /** @return array<string, mixed> */
    private function updateContact(array $arguments, string $actorLabel): array
    {
        $contactId = $this->requiredId($arguments, 'vendor_contact_id');
        $contact = VendorContact::find($contactId) ?? $this->refuse('Vendor contact not found');
        unset($arguments['vendor_contact_id']);
        $this->requireFields($arguments);

        $contact = $this->vendors->updateContact($contact, $arguments);
        $changes = $this->changes($contact);
        if ($changes !== null) {
            $this->audit('update_vendor_contact', (int) $contact->vendor_id, $actorLabel, "Contact {$contact->id} updated. {$changes}");
        }

        return ['success' => true, 'vendor_id' => (int) $contact->vendor_id, 'vendor_contact_id' => $contact->id, 'is_active' => $contact->is_active, 'message' => $changes === null ? self::UNCHANGED : 'Vendor contact updated.'];
    }

    /** @return array<string, mixed> */
    private function linkTicket(array $arguments, string $actorLabel): array
    {
        $ticket = $this->ticketFor($arguments);
        $vendor = $this->vendorFor($arguments);

        $linked = $this->vendors->linkTicket($ticket, $vendor, label: $actorLabel);
        if ($linked) {
            $this->audit('link_ticket_vendor', $vendor->id, $actorLabel, 'Vendor linked to ticket.', $ticket);
        }

        return [
            'success' => true,
            'ticket_id' => $ticket->id,
            'vendor_id' => $vendor->id,
            'already_linked' => ! $linked,
            'message' => $linked ? 'Vendor linked.' : 'This vendor was already linked to this ticket; nothing was changed.',
        ];
    }

    /** @return array<string, mixed> */
    private function unlinkTicket(array $arguments, string $actorLabel): array
    {
        $ticket = $this->ticketFor($arguments);
        $vendor = $this->vendorFor($arguments);

        $this->vendors->unlinkTicket($ticket, $vendor);
        $this->audit('unlink_ticket_vendor', $vendor->id, $actorLabel, 'Vendor unlinked from ticket.', $ticket);

        return ['success' => true, 'ticket_id' => $ticket->id, 'vendor_id' => $vendor->id, 'message' => 'Vendor unlinked.'];
    }

    private function vendorFor(array $arguments): Vendor
    {
        return Vendor::find($this->requiredId($arguments, 'vendor_id')) ?? $this->refuse('Vendor not found');
    }

    /**
     * The checks and wording of the other ticket write tools: exists, has a client, not held for
     * verification. The row is locked, so the client checked here is the one the audit row names.
     */
    private function ticketFor(array $arguments): Ticket
    {
        $ticket = Ticket::lockForUpdate()->find($this->requiredId($arguments, 'ticket_id'));
        if ($ticket === null) {
            $this->refuse('ticket_id is required and must resolve to an existing ticket.');
        }
        if ($ticket->client_id === null) {
            $this->refuse("ticket {$ticket->id} is not linked to a client; link it with move_ticket_to_client (confirm_client_name required)");
        }
        if ($ticket->isUnverifiedContactIntake()) {
            $this->refuse('This ticket is an unverified web-form intake held for staff verification; staff must verify it before any action on it.');
        }

        TicketToolActivityContext::current()?->validated($ticket);

        return $ticket;
    }

    private function requiredId(array $arguments, string $key): int
    {
        $value = $arguments[$key] ?? null;
        // filter_var alone also accepts true, '+5' and ' 5 ', which the MCP audit row leaves out.
        $plain = is_int($value) || (is_string($value) && preg_match('/^[1-9][0-9]*$/D', $value) === 1);
        $id = $plain ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;

        return is_int($id) ? $id : $this->refuse("{$key} is required");
    }

    private function requireFields(array $fields): void
    {
        if ($fields === []) {
            $this->refuse('Send at least one field to change.');
        }
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['arguments' => $message]);
    }

    private function fieldNames(array $fields): string
    {
        return implode(', ', array_keys($fields));
    }

    /** Names of the sent fields that hold a value after the save. A blank one is stored as null and left out. */
    private function savedFieldNames(Vendor|VendorContact $record, array $sent): string
    {
        return $this->fieldNames(array_filter($record->only(array_keys($sent)), fn (mixed $value): bool => $value !== null));
    }

    /** Names of the fields that really changed, or null when none did. The active flag is the one value worth stating. */
    private function changes(Vendor|VendorContact $record): ?string
    {
        $changed = array_diff_key($record->getChanges(), ['updated_at' => true]);
        if ($changed === []) {
            return null;
        }

        return 'Fields: '.$this->fieldNames($changed).'.'
            .(array_key_exists('is_active', $changed) ? ($record->is_active ? ' Reactivated.' : ' Deactivated.') : '');
    }

    /** @param array<string, array<string, mixed>> $properties @param array<int, string> $required @return array<string, mixed> */
    private static function tool(string $name, string $description, array $properties, array $required = []): array
    {
        return [
            'name' => $name,
            'description' => $description,
            'input_schema' => ['type' => 'object', 'properties' => $properties, 'required' => $required],
        ];
    }

    /** Append-only, as for the taxonomy tools. A ticket link also carries the ticket and its client. */
    private function audit(string $actionType, int $vendorId, string $actorLabel, string $summary, ?Ticket $ticket = null): void
    {
        TechnicianActionLog::create([
            'actor_id' => TechnicianConfig::requiredAiActorUserId(),
            'approver_user_id' => null,
            'actor_label' => $actorLabel,
            'action_type' => $actionType,
            'tier' => TechnicianTier::Approve->value,
            'result_status' => 'executed',
            'ticket_id' => $ticket?->id,
            'client_id' => $ticket?->client_id,
            'run_id' => null,
            'content_hash' => hash('sha256', json_encode([$actionType, $vendorId, $ticket?->id, $summary])),
            'summary' => mb_substr("[vendor#{$vendorId}] {$summary}", 0, 1000),
            'correlation_id' => (string) Str::uuid(),
        ]);
    }
}
