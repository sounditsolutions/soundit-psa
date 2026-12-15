<?php

namespace App\Services\Mcp;

use App\Enums\PricingMode;
use App\Enums\QuantityType;
use App\Enums\TechnicianTier;
use App\Models\LicenseType;
use App\Models\RecurringInvoiceProfile;
use App\Models\RecurringInvoiceProfileLine;
use App\Models\TechnicianActionLog;
use App\Services\BillingService;
use App\Support\PricingModelOverride;
use App\Support\TechnicianConfig;
use App\Support\TieredPricing;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Staff MCP writes to a recurring billing profile line's pricing (card peem3qD2, PR2).
 *
 * One tool, set_recurring_profile_line_pricing: a DIRECT write under an
 * EXPLICIT per-tool grant (McpStaffController::toolAllowed()). There is no
 * staged twin; the grant is the control. The legacy full-surface token never
 * inherits it.
 *
 * Fails closed on everything it cannot judge:
 *  - the technician kill switch refuses every write;
 *  - an argument the tool does not declare is refused, never ignored;
 *  - client fence: a line on another client's profile, a line on another
 *    profile, and a line that does not exist all get the SAME answer, so the
 *    tool cannot be used to probe for other clients' line ids;
 *  - expected_updated_at is required and checked under a row lock, so a
 *    stale read (line ids are recreated by every web-form save) never writes;
 *  - a tier list that TieredPricing::normalize() would change is refused
 *    (repeated bound, more than one unbounded tier, last tier bounded, out of
 *    order, more than two decimals), never silently rewritten;
 *  - a call that does not name pricing_mode leaves the stored mode alone;
 *  - a Backup Storage (GB) line whose SKU has a backup-storage rate card bills
 *    by that card whenever the line has no tiers of its own
 *    (BillingService::resolveUnitPrice()), so a write that would leave such a
 *    line untiered is refused: its unit_price would never reach a bill.
 *
 * Every write is one transaction with its TechnicianActionLog row (client_id
 * set, field diff and reason in the summary). The before/after line totals
 * come from BillingService::previewInvoice(), the read-only preview. The
 * response is built only from what that transaction read and wrote: nothing
 * is read after commit, so a committed write never comes back as an error.
 */
class StaffPsaBillingToolExecutor
{
    public const TOOL = 'set_recurring_profile_line_pricing';

    public const TOOLS = [self::TOOL];

    public const ACTION_TYPE = 'set_recurring_line_pricing';

    public const NOT_FOUND = 'Recurring profile line not found';

    private const ALLOWED_KEYS = ['client_id', 'profile_id', 'line_id', 'expected_updated_at', 'pricing_mode', 'pricing_tiers', 'unit_price', 'license_type_ids', 'usage_license_type_ids', 'base_license_type_ids', 'reason'];

    /** Tool argument => licence-type set role (card peem3qD2, PR3). */
    private const SET_ARGUMENTS = [
        'license_type_ids' => 'count',
        'usage_license_type_ids' => 'usage',
        'base_license_type_ids' => 'base',
    ];

    private const MAX_TIERS = 50;

    private const MAX_REASON = 500;

    public function __construct(private readonly BillingService $billing) {}

    public static function handles(string $toolName): bool
    {
        return in_array($toolName, self::TOOLS, true);
    }

    /** @return array<int, array<string, mixed>> */
    public static function definitions(): array
    {
        return [[
            'name' => self::TOOL,
            'description' => 'Set how ONE recurring billing profile line is priced, immediately: its pricing_mode (graduated = each tier bills its own units at its own rate; volume = the whole quantity bills at the rate of the first tier that covers it), its own tier list, or its flat unit_price. A call that changes the line changes what the client is billed from the next invoice run; the result says when it does not. '
                .'Fenced to client_id: a line that is not on that client\'s profile, not on profile_id, or does not exist gets the same "Recurring profile line not found". '
                .'expected_updated_at is REQUIRED: pass the line\'s updated_at from get_recurring_profile. Any web-form save recreates every line with new ids, so re-read before writing; a stale value is refused and nothing is written. '
                .'Omitting pricing_mode leaves the stored mode unchanged, even when the tiers change. pricing_tiers replaces the whole list and must be exactly what billing will store: ascending up_to bounds, no repeated bound, exactly one unbounded tier (up_to null) and it last, prices with at most two decimals; anything that would be reordered, merged or rounded is refused, never rewritten. '
                .'pricing_tiers [] makes the line flat and then requires unit_price (and, on a volume line, pricing_mode graduated in the same call: an untiered line stores graduated), except on a Backup Storage (GB) line whose SKU has a backup-storage rate card (below); a tiered line takes its unit_price from its first tier, so unit_price is refused beside tiers. Volume needs tiers. '
                .'A Backup Storage (GB) line whose SKU has a backup-storage rate card is billed by that SKU card whenever the line has no tiers of its own, so on such a line a write that leaves it without tiers (unit_price alone, or pricing_tiers []) is refused and only pricing_tiers, which win over the SKU card, can change its price. '
                .'license_type_ids (the types a Per License Type or Per Reseller License Type line counts), usage_license_type_ids and base_license_type_ids (an Overage line\'s usage and base) each REPLACE that whole licence-type set; billing sums purchased licence quantity across the set, so a seat held under two types in one set counts twice, and the invoice line\'s staff audit text shows the per-type breakdown. Each id must be an existing licence type, at most '.RecurringInvoiceProfileLine::MAX_LICENSE_TYPE_SET.' per set; a repeated id is refused, never merged. [] empties a set (refused for usage on an Overage line, which needs a usage type). Omitting an array leaves that set unchanged. The line\'s scalar license_type_id, usage_license_type_id and base_license_type_id are kept equal to each set\'s first member. A set the line\'s quantity type does not count is stored, and the result says it does not change the bill. '
                .'Returns before/after (mode, normalized tiers, unit price, and each set the call names), the changed fields, and the line\'s total from the read-only invoice preview before and after the write. '
                .'Writes an action-log row carrying client_id, the field diff (rate cards included) and the reason. Refused while the technician kill switch is engaged. Requires an explicit token grant.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'client_id' => ['type' => 'integer', 'description' => 'The client that owns the profile. A line on any other client\'s profile is "not found".'],
                    'profile_id' => ['type' => 'integer', 'description' => 'The recurring profile the line belongs to.'],
                    'line_id' => ['type' => 'integer', 'description' => 'The profile line to reprice (the lines[].id from get_recurring_profile).'],
                    'expected_updated_at' => ['type' => 'string', 'description' => 'The line\'s updated_at as you last read it (ISO-8601). If the line changed since, the write is refused.'],
                    'pricing_mode' => ['type' => 'string', 'enum' => [PricingMode::Graduated->value, PricingMode::Volume->value], 'description' => 'Optional. graduated or volume. Omitted = the stored mode is kept.'],
                    'pricing_tiers' => [
                        'type' => 'array',
                        'description' => 'Optional. The complete new tier list, or [] to make the line flat (then unit_price is required, and on a volume line pricing_mode graduated too; refused on a Backup Storage (GB) line whose SKU has a backup-storage rate card). up_to is the cumulative upper bound of the tier; the last tier has up_to null.',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'up_to' => ['type' => ['integer', 'null'], 'description' => 'Whole number >= 1, or null on the last (unbounded) tier only.'],
                                'unit_price' => ['type' => 'number', 'description' => 'Price per unit in this tier, >= 0, at most two decimals.'],
                            ],
                            'required' => ['up_to', 'unit_price'],
                        ],
                    ],
                    'unit_price' => ['type' => 'number', 'description' => 'Optional. Flat price per unit, >= 0, at most two decimals. Only for a line with no tiers (or with pricing_tiers []). Refused on a Backup Storage (GB) line whose SKU has a backup-storage rate card: only pricing_tiers changes that line\'s price.'],
                    'license_type_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Optional. The complete set of licence type ids a Per License Type or Per Reseller License Type line counts (purchased quantity summed across them). No repeats. Omitted = unchanged.'],
                    'usage_license_type_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Optional. The complete usage set of an Overage line. No repeats; not [] on an Overage line. Omitted = unchanged.'],
                    'base_license_type_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Optional. The complete base set of an Overage line ([] = no base: 1 base unit). No repeats. Omitted = unchanged.'],
                    'reason' => ['type' => 'string', 'description' => 'Why (e.g. the ticket number). Recorded in the action log.'],
                ],
                'required' => ['client_id', 'profile_id', 'line_id', 'expected_updated_at', 'reason'],
            ],
        ]];
    }

    /** @return array<string, mixed> */
    public function execute(string $name, array $arguments, ?int $clientId, bool $hasClientIdArgument, string $actorLabel): array
    {
        if ($name !== self::TOOL) {
            return ['error' => "Unknown billing tool: {$name}"];
        }

        return $this->setLinePricing($arguments, $clientId, $hasClientIdArgument, $actorLabel);
    }

    /** @return array<string, mixed> */
    private function setLinePricing(array $arguments, ?int $clientId, bool $hasClientIdArgument, string $actorLabel): array
    {
        if ($error = $this->guardDirectAction()) {
            return $error;
        }

        $unexpected = array_values(array_diff(array_map('strval', array_keys($arguments)), self::ALLOWED_KEYS));
        if ($unexpected !== []) {
            return ['error' => self::TOOL.' does not accept: '.implode(', ', array_slice($unexpected, 0, 10)).'. It accepts only: '.implode(', ', self::ALLOWED_KEYS).'. Nothing was written.'];
        }

        if (! $hasClientIdArgument || $clientId === null) {
            return ['error' => 'client_id is required and must be a positive integer.'];
        }

        $profileId = $this->positiveInteger($arguments['profile_id'] ?? null);
        if ($profileId === null) {
            return ['error' => 'profile_id is required and must be a positive integer.'];
        }

        $lineId = $this->positiveInteger($arguments['line_id'] ?? null);
        if ($lineId === null) {
            return ['error' => 'line_id is required and must be a positive integer.'];
        }

        $expectedUpdatedAt = $this->parseTimestamp($arguments['expected_updated_at'] ?? null);
        if ($expectedUpdatedAt === null) {
            return ['error' => 'expected_updated_at is required: the line\'s updated_at from get_recurring_profile, as an ISO-8601 timestamp.'];
        }

        $reason = is_string($arguments['reason'] ?? null) ? trim($arguments['reason']) : '';
        if ($reason === '') {
            return ['error' => 'reason is required (for example the ticket number); it is recorded in the action log.'];
        }
        if (mb_strlen($reason) > self::MAX_REASON) {
            return ['error' => 'reason must not exceed '.self::MAX_REASON.' characters.'];
        }

        $modeGiven = array_key_exists('pricing_mode', $arguments);
        $mode = null;
        if ($modeGiven) {
            $mode = is_string($arguments['pricing_mode']) ? PricingMode::tryFrom($arguments['pricing_mode']) : null;
            if ($mode === null) {
                return ['error' => 'pricing_mode must be graduated or volume. Omit it to keep the line\'s stored mode.'];
            }
        }

        $tiersGiven = array_key_exists('pricing_tiers', $arguments);
        $tiers = null;
        if ($tiersGiven) {
            $tiers = $this->validatedTiers($arguments['pricing_tiers']);
            if (is_string($tiers)) {
                return ['error' => $tiers.' Nothing was written.'];
            }
        }

        $priceGiven = array_key_exists('unit_price', $arguments);
        $unitPrice = null;
        if ($priceGiven) {
            $unitPrice = $this->money($arguments['unit_price']);
            if ($unitPrice === null) {
                return ['error' => 'unit_price must be a number >= 0 with at most two decimals.'];
            }
        }

        $sets = [];
        foreach (self::SET_ARGUMENTS as $argument => $role) {
            if (! array_key_exists($argument, $arguments)) {
                continue;
            }
            $set = $this->validatedSet($argument, $arguments[$argument]);
            if (is_string($set)) {
                return ['error' => $set.' Nothing was written.'];
            }
            $sets[$role] = $set;
        }

        $pricingGiven = $modeGiven || $tiersGiven || $priceGiven;
        if (! $pricingGiven && $sets === []) {
            return ['error' => self::TOOL.' needs at least one of pricing_mode, pricing_tiers, unit_price, license_type_ids, usage_license_type_ids, base_license_type_ids.'];
        }

        $outcome = DB::transaction(function () use ($clientId, $profileId, $lineId, $expectedUpdatedAt, $reason, $mode, $tiers, $tiersGiven, $unitPrice, $priceGiven, $pricingGiven, $sets, $actorLabel): array {
            $line = RecurringInvoiceProfileLine::query()->whereKey($lineId)->lockForUpdate()->first();
            $profile = $line !== null ? $this->fencedProfile($line, $profileId, $clientId) : null;
            if ($line === null || $profile === null) {
                return ['error' => self::NOT_FOUND];
            }

            if ($line->updated_at === null || ! $expectedUpdatedAt->equalTo($line->updated_at)) {
                return ['error' => 'This line changed since you read it (updated_at is now '.($line->updated_at?->toIso8601String() ?? 'unset').'). Re-read it with get_recurring_profile and retry. Nothing was written.'];
            }

            // Checked under the lock, beside the write: every id must exist.
            $missing = $this->missingLicenseTypes($sets);
            if ($missing !== []) {
                return ['error' => 'No licence type with id '.implode(', ', $missing).'. Nothing was written.'];
            }
            if (($sets['usage'] ?? null) === [] && $line->quantity_type === QuantityType::Overage) {
                return ['error' => 'usage_license_type_ids [] is refused on an Overage line: it needs at least one usage licence type. Nothing was written.'];
            }

            $roles = array_keys($sets);
            $before = $this->snapshot($line, $roles);
            $storedMode = $line->pricingMode();

            if (! $pricingGiven) {
                $intended = array_merge(array_intersect_key($before, array_flip(['pricing_mode', 'pricing_tiers', 'unit_price'])), $this->setSnapshot($sets));
                if ($intended === $before) {
                    return $this->unchangedOutcome($profile, $line, $before);
                }

                return $this->write($line, $profile, $clientId, $actorLabel, $reason, $before, $roles, [], $sets);
            }

            $newTiers = $tiersGiven ? $tiers : $line->pricingTiers();
            $newMode = $mode ?? $storedMode;

            // The web form still accepts lists this tool refuses (a repeated
            // bound, ticket #8840). A call that keeps such a stored list must
            // not reprice it in place: refuse and ask for the whole list.
            if (! $tiersGiven && is_array($line->pricing_tiers) && $line->pricing_tiers !== []
                && is_string($storedProblem = $this->validatedTiers(array_values($line->pricing_tiers)))) {
                if (count($line->pricing_tiers) > self::MAX_TIERS) {
                    // A list over the cap cannot be resent through this tool,
                    // so the resend advice would be false: point to the web form.
                    return ['error' => 'The line\'s stored tier list has '.count($line->pricing_tiers).' tiers, more than the '.self::MAX_TIERS.' this tool accepts. Shorten it in the web form first. Nothing was written.'];
                }

                return ['error' => 'The line\'s stored tiers are not a list this tool would accept ('.$storedProblem.') Send the complete pricing_tiers in this call. Nothing was written.'];
            }

            // context:1. A Backup Storage (GB) line whose
            // SKU HAS a storage rate card bills by that card whenever the line
            // has no tiers of its own (BillingService::resolveUnitPrice()), at
            // every quantity, so its unit_price never reaches a bill. Keyed on
            // the card existing, never on today's quantity. Line tiers win over
            // the card, so a write that leaves the line tiered is allowed.
            if ($newTiers === [] && PricingModelOverride::volumeRateCardApplies($line->quantity_type, $line->sku)) {
                return ['error' => 'This Backup Storage (GB) line is billed by its SKU\'s backup-storage rate card (SKU #'.$line->sku->id.' '.$line->sku->name.') whenever the line has no tiers of its own; its unit_price is never billed. A write that leaves the line without tiers (unit_price alone, or pricing_tiers []) would not change the bill, so it is refused. To change this line\'s price, send pricing_tiers: line tiers win over the SKU card. Nothing was written.'];
            }

            if ($newTiers !== [] && $priceGiven) {
                // contract:2. On a carded backup line the
                // flat route below is refused at the card check above, so this
                // refusal must not advise it.
                if (PricingModelOverride::volumeRateCardApplies($line->quantity_type, $line->sku)) {
                    return ['error' => 'unit_price is refused on this Backup Storage (GB) line: it is billed by its own tiers, and without them by its SKU\'s backup-storage rate card (SKU #'.$line->sku->id.' '.$line->sku->name.'), so its unit_price is never billed. Only pricing_tiers changes this line\'s price. Nothing was written.'];
                }

                // On a volume line, pricing_tiers [] with unit_price alone keeps
                // the stored mode and is refused below (volume needs tiers), so
                // the advice there must name pricing_mode graduated as well.
                if ($storedMode === PricingMode::Volume) {
                    return ['error' => 'unit_price is refused on a tiered line: its unit price is its first tier\'s price. This line is volume-priced: send pricing_tiers [] with unit_price and pricing_mode graduated to make it flat. Nothing was written.'];
                }

                return ['error' => 'unit_price is refused on a tiered line: its unit price is its first tier\'s price. Send pricing_tiers [] with unit_price to make it flat. Nothing was written.'];
            }
            if ($tiersGiven && $newTiers === [] && ! $priceGiven) {
                return ['error' => 'pricing_tiers [] makes the line flat and needs unit_price in the same call. Nothing was written.'];
            }
            if ($newTiers === [] && $newMode === PricingMode::Volume) {
                return ['error' => $mode === PricingMode::Volume
                    ? 'Volume pricing needs at least one tier. Send pricing_tiers, or choose graduated. Nothing was written.'
                    : 'This line is volume-priced. Making it flat needs pricing_mode graduated in the same call (an untiered line stores graduated). Nothing was written.'];
            }

            $attributes = ['pricing_mode' => $newMode->value];
            if ($tiersGiven) {
                $attributes['pricing_tiers'] = $newTiers !== [] ? $newTiers : null;
            }
            if ($tiersGiven && $newTiers !== []) {
                // As RecurringProfileController::buildLineAttributes: a tiered
                // line's unit price is its first tier's price.
                $attributes['unit_price'] = $newTiers[0]['unit_price'];
            } elseif ($priceGiven) {
                $attributes['unit_price'] = $unitPrice;
            }

            $totalBefore = $this->previewLineTotal($profile, $line);

            // Judged on the snapshot, not isDirty(): the array cast sees a stored
            // 144 and a sent 144.0 as different, and an identical call must
            // write nothing and log nothing.
            $intended = array_merge([
                'pricing_mode' => $newMode->value,
                'pricing_tiers' => $newTiers,
                'unit_price' => array_key_exists('unit_price', $attributes)
                    ? number_format((float) $attributes['unit_price'], 2, '.', '')
                    : $before['unit_price'],
            ], $this->setSnapshot($sets));
            if ($intended === $before) {
                return $this->unchangedOutcome($profile, $line, $before, $totalBefore);
            }

            return $this->write($line, $profile, $clientId, $actorLabel, $reason, $before, $roles, $attributes, $sets, $totalBefore);
        });

        if (isset($outcome['error'])) {
            return ['error' => $outcome['error']];
        }

        // Nothing is read after commit (diff:1, diff:2): a committed write is
        // reported as committed even if another writer changes or deletes the
        // line a moment later.
        $unchanged = $outcome['unchanged'];

        return [
            'success' => true,
            'line_id' => $lineId,
            'profile_id' => $profileId,
            'client_id' => $clientId,
            'before' => $outcome['before'],
            'after' => $outcome['after'],
            'changed' => array_keys($outcome['diff']),
            'preview_line_total_before' => $outcome['total_before'],
            'preview_line_total_after' => $outcome['total_after'],
            'updated_at' => $outcome['updated_at'],
            'message' => $unchanged
                ? 'The line already had this pricing. Nothing was written.'
                : $this->writtenMessage($outcome['diff'], $outcome['after'], $outcome['quantity_type']),
        ];
    }

    /**
     * @param  array<string, mixed>  $before
     * @return array<string, mixed>
     */
    private function unchangedOutcome(RecurringInvoiceProfile $profile, RecurringInvoiceProfileLine $line, array $before, ?string $totalBefore = null): array
    {
        $totalBefore ??= $this->previewLineTotal($profile, $line);

        return [
            'unchanged' => true,
            'before' => $before,
            'after' => $before,
            'diff' => [],
            'total_before' => $totalBefore,
            'total_after' => $totalBefore,
            'updated_at' => $line->updated_at->toIso8601String(),
            'quantity_type' => $line->quantity_type,
        ];
    }

    /**
     * The write, inside the caller's transaction and under its row lock: the
     * pricing attributes, the legacy licence-type columns (each set's first
     * member) and the set rows, then the audit row.
     *
     * @param  array<string, mixed>  $before
     * @param  array<int, string>  $roles  the set roles this call names
     * @param  array<string, mixed>  $attributes  pricing attributes ([] when the call sets no pricing)
     * @param  array<string, array<int, int>>  $sets
     * @return array<string, mixed>
     */
    private function write(RecurringInvoiceProfileLine $line, RecurringInvoiceProfile $profile, int $clientId, string $actorLabel, string $reason, array $before, array $roles, array $attributes, array $sets, ?string $totalBefore = null): array
    {
        $totalBefore ??= $this->previewLineTotal($profile, $line);

        $line->fill($attributes + RecurringInvoiceProfileLine::legacyColumnsForSets($sets));
        // updated_at is the concurrency token and is stored to the second.
        // A write must move it, or a caller holding the pre-write value
        // could still pass the check after a write in the same second.
        $stamp = now();
        if ($stamp->copy()->startOfSecond()->lessThanOrEqualTo($line->updated_at)) {
            $stamp = $line->updated_at->copy()->addSecond();
        }
        $line->updated_at = $stamp;
        $line->save();
        $line->writeLicenseTypeSetRows($sets);
        $line->refresh();

        $after = $this->snapshot($line, $roles);
        $diff = $this->fieldDiff($before, $after);

        $this->audit(
            $line,
            $profile,
            $clientId,
            $actorLabel,
            hash('sha256', (string) json_encode([
                'action' => self::ACTION_TYPE,
                'line_id' => $line->id,
                'profile_id' => $profile->id,
                'client_id' => $clientId,
                'payload' => $after,
                'reason' => $reason,
            ])),
            'profile '.$profile->id.'. Reason: '.$reason.'. Changes: '.$this->stringifyDiff($diff),
        );

        // The response is built here, from the row this transaction locked,
        // wrote and refreshed: the stamp, the after snapshot and the after
        // total are this write's own, never a later writer's.
        return [
            'unchanged' => false,
            'before' => $before,
            'after' => $after,
            'diff' => $diff,
            'total_before' => $totalBefore,
            'total_after' => $this->previewLineTotal($profile, $line),
            'updated_at' => $line->updated_at->toIso8601String(),
            'quantity_type' => $line->quantity_type,
        ];
    }

    /**
     * "Applies from the next invoice run" only where the stored change can
     * reach a bill. On a line with no tiers before or after, billing never
     * reads pricing_mode, so a mode-only change there is stored but bills
     * nothing different, and the message says exactly that.
     *
     * @param  array<string, array{before: mixed, after: mixed}>  $diff
     * @param  array<string, mixed>  $after
     */
    private function writtenMessage(array $diff, array $after, QuantityType $quantityType): string
    {
        if (array_keys($diff) === ['pricing_mode'] && $after['pricing_tiers'] === []) {
            return 'The stored pricing_mode was set to '.$after['pricing_mode'].'. The line has no tiers, so billing does not read its mode and what it bills does not change.';
        }

        // A licence-type set reaches a bill only on the quantity types that
        // count it: count on Per License Type / Per Reseller License Type,
        // usage and base on Overage.
        $counted = match ($quantityType) {
            QuantityType::PerLicenseType, QuantityType::PerResellerLicenseType => ['license_type_ids'],
            QuantityType::Overage => ['usage_license_type_ids', 'base_license_type_ids'],
            default => [],
        };
        // Every changed set this line does not count is named as not changing
        // the bill, whatever else the call changed.
        $changed = array_keys($diff);
        $uncounted = array_values(array_diff(array_intersect($changed, array_keys(self::SET_ARGUMENTS)), $counted));
        if ($uncounted === []) {
            return 'Line pricing updated. It applies from the next invoice run.';
        }

        $note = 'This line is '.$quantityType->label().', which does not count '.(count($uncounted) === 1 ? 'that set' : 'those sets');
        if (array_diff($changed, $uncounted) === []) {
            return 'The stored '.implode(', ', $uncounted).' changed. '.$note.', so what it bills does not change.';
        }

        $billed = array_values(array_diff($changed, $uncounted));

        return 'Line pricing updated. The change to '.implode(', ', $billed).' applies from the next invoice run. The stored '.implode(', ', $uncounted).' also changed. '.$note.', so that part does not change what it bills.';
    }

    // ── guards ──────────────────────────────────────────────────────────────

    /** @return array<string, string>|null */
    private function guardDirectAction(): ?array
    {
        if (TechnicianConfig::killSwitchEngaged()) {
            return ['error' => 'Technician kill-switch engaged; billing configuration write refused. Nothing was written.'];
        }

        return null;
    }

    /**
     * The line's profile, only when the line is on profile_id AND that
     * profile's contract belongs to client_id. Every miss is null, so the
     * caller answers all three the same way as a missing line.
     */
    private function fencedProfile(RecurringInvoiceProfileLine $line, int $profileId, int $clientId): ?RecurringInvoiceProfile
    {
        if ((int) $line->profile_id !== $profileId) {
            return null;
        }

        $profile = RecurringInvoiceProfile::query()->with('contract')->find($profileId);
        if ($profile === null || $profile->contract === null || (int) $profile->contract->client_id !== $clientId) {
            return null;
        }

        return $profile;
    }

    /**
     * The tier list exactly as billing will store it, or a refusal.
     *
     * TieredPricing::normalize() is tolerant on purpose (the web form relies on
     * it): it drops unusable tiers, sorts, rounds prices and forces the last
     * tier open. A list an agent writes must already be in that shape. Anything
     * normalize() would drop, reorder, merge or round is refused with the
     * reason, never rewritten. A repeated bound is refused in particular (under
     * either mode the second tier with that bound could never bill), and so is
     * more than one unbounded tier.
     *
     * @return array<int, array{up_to: int|null, unit_price: float}>|string
     */
    private function validatedTiers(mixed $raw): array|string
    {
        if (! is_array($raw) || ! array_is_list($raw)) {
            return 'pricing_tiers must be a list of {up_to, unit_price} tiers, or [] for a flat line (refused on a Backup Storage (GB) line whose SKU has a backup-storage rate card).';
        }
        if (count($raw) > self::MAX_TIERS) {
            return 'pricing_tiers may hold at most '.self::MAX_TIERS.' tiers.';
        }

        $tiers = [];
        $previousBound = null;
        $unbounded = 0;
        foreach ($raw as $index => $tier) {
            $position = 'pricing_tiers['.$index.']';
            if (! is_array($tier) || array_is_list($tier) && $tier !== []) {
                return $position.' must be an object {up_to, unit_price}.';
            }
            $extra = array_values(array_diff(array_map('strval', array_keys($tier)), ['up_to', 'unit_price']));
            if ($extra !== []) {
                return $position.' does not accept: '.implode(', ', $extra).'. A tier has only up_to and unit_price.';
            }
            if (! array_key_exists('up_to', $tier) || ! array_key_exists('unit_price', $tier)) {
                return $position.' needs both up_to (a whole number >= 1, or null on the last tier) and unit_price.';
            }

            $price = $this->money($tier['unit_price']);
            if ($price === null) {
                return $position.'.unit_price must be a number >= 0 with at most two decimals.';
            }

            $upTo = $tier['up_to'];
            if ($upTo === null) {
                $unbounded++;
                if ($unbounded > 1) {
                    return 'pricing_tiers has more than one unbounded tier (up_to null). Only the last tier is unbounded.';
                }
            } elseif (! is_int($upTo) || $upTo < 1) {
                return $position.'.up_to must be a whole number >= 1, or null on the last tier.';
            } elseif ($unbounded > 0) {
                return 'pricing_tiers has a bounded tier after the unbounded one. The unbounded tier (up_to null) must be last.';
            } elseif ($previousBound !== null && $upTo === $previousBound) {
                return 'pricing_tiers repeats the bound up_to '.$upTo.'. Each bound may appear once: the second tier with the same bound could never bill.';
            } elseif ($previousBound !== null && $upTo < $previousBound) {
                return 'pricing_tiers must be in ascending up_to order (up_to '.$upTo.' follows '.$previousBound.').';
            }
            if ($upTo !== null) {
                $previousBound = $upTo;
            }

            $tiers[] = ['up_to' => $upTo, 'unit_price' => $price];
        }

        if ($tiers === []) {
            return [];
        }

        if ($unbounded === 0) {
            return 'The last tier must be unbounded (up_to null). Billing ignores a bound on the last tier, so it is refused rather than dropped.';
        }

        // Belt and braces: the list must survive normalize() unchanged, which
        // is the list billing reads (RecurringInvoiceProfileLine::pricingTiers()).
        if (TieredPricing::normalize($tiers) !== $tiers) {
            return 'pricing_tiers would be changed by normalisation before billing, so it is refused.';
        }

        return $tiers;
    }

    /** A money amount >= 0 with at most two decimals that fits the unit_price column, as a float; null otherwise. */
    private function money(mixed $value): ?float
    {
        if (is_bool($value) || ! (is_int($value) || is_float($value) || (is_string($value) && is_numeric(trim($value))))) {
            return null;
        }

        $amount = (float) $value;
        if (! is_finite($amount) || $amount < 0 || $amount > 99999999.99) {
            return null;
        }

        $rounded = round($amount, 2);
        if (abs($amount - $rounded) > 1e-9) {
            return null;
        }

        return $rounded;
    }

    private function positiveInteger(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (is_string($value) && preg_match('/^[1-9][0-9]*$/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    private function parseTimestamp(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse(trim($value));
        } catch (\Throwable) {
            return null;
        }
    }

    // ── money, snapshot, audit ────────────────────────────────────────────────────

    /**
     * What this one line adds to the profile's next invoice, from
     * BillingService::previewInvoice() (read-only: it persists nothing and
     * advances no run date) run on the profile with only this line. A line's
     * quantity and price never depend on the profile's other lines, so this is
     * the sum of exactly this line's preview rows.
     */
    private function previewLineTotal(RecurringInvoiceProfile $profile, RecurringInvoiceProfileLine $line): string
    {
        $single = clone $profile;
        $single->setRelation('lines', $line->newCollection([$line]));

        // A two-decimal string, as unit_price: the MCP wire drops a float's zero
        // fraction, and a money figure should read the same on both sides.
        return number_format((float) $this->billing->previewInvoice($single)['subtotal'], 2, '.', '');
    }

    /**
     * The line's pricing, plus each licence-type set the call names (as
     * billing reads it), keyed by its tool argument. A set the call does not
     * name is left out, so a pricing-only call answers exactly as before sets.
     *
     * @param  array<int, string>  $roles
     * @return array<string, mixed>
     */
    private function snapshot(RecurringInvoiceProfileLine $line, array $roles = []): array
    {
        $line->loadMissing('licenseTypeSetRows');
        $sets = [];
        foreach ($roles as $role) {
            $sets[$role] = $line->licenseTypeSet($role);
        }

        return array_merge([
            'pricing_mode' => $line->pricingMode()->value,
            'pricing_tiers' => $line->pricingTiers(),
            'unit_price' => $line->unit_price !== null ? number_format((float) $line->unit_price, 2, '.', '') : null,
        ], $this->setSnapshot($sets));
    }

    /**
     * @param  array<string, array<int, int>>  $sets  role => ids
     * @return array<string, array<int, int>> tool argument => ids
     */
    private function setSnapshot(array $sets): array
    {
        $out = [];
        foreach (self::SET_ARGUMENTS as $argument => $role) {
            if (array_key_exists($role, $sets)) {
                $out[$argument] = array_values(array_map('intval', $sets[$role]));
            }
        }

        return $out;
    }

    /**
     * One licence-type set exactly as sent, or a refusal: a list of positive
     * whole numbers, no repeats (refused, never merged), at most
     * MAX_LICENSE_TYPE_SET. Existence is checked under the row lock.
     *
     * @return array<int, int>|string
     */
    private function validatedSet(string $argument, mixed $raw): array|string
    {
        if (! is_array($raw) || ! array_is_list($raw)) {
            return $argument.' must be a list of licence type ids ([] empties the set).';
        }
        if (count($raw) > RecurringInvoiceProfileLine::MAX_LICENSE_TYPE_SET) {
            return $argument.' may hold at most '.RecurringInvoiceProfileLine::MAX_LICENSE_TYPE_SET.' licence types.';
        }

        $ids = [];
        foreach ($raw as $index => $id) {
            if (! is_int($id) || $id < 1) {
                return $argument.'['.$index.'] must be a licence type id (a whole number >= 1).';
            }
            if (in_array($id, $ids, true)) {
                return $argument.' repeats licence type '.$id.'. Each type may appear once: a repeat would not count twice, so it is refused rather than merged.';
            }
            $ids[] = $id;
        }

        return $ids;
    }

    /**
     * @param  array<string, array<int, int>>  $sets
     * @return array<int, int> ids that are not a licence type
     */
    private function missingLicenseTypes(array $sets): array
    {
        $ids = array_values(array_unique(array_merge([], ...array_values($sets))));
        if ($ids === []) {
            return [];
        }

        $found = LicenseType::query()->whereIn('id', $ids)->pluck('id')->map(fn ($id) => (int) $id)->all();

        return array_values(array_diff($ids, $found));
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array<string, array{before: mixed, after: mixed}>
     */
    private function fieldDiff(array $before, array $after): array
    {
        $diff = [];
        foreach ($after as $field => $value) {
            if (($before[$field] ?? null) !== $value) {
                $diff[$field] = ['before' => $before[$field] ?? null, 'after' => $value];
            }
        }

        return $diff;
    }

    /** @param array<string, array{before: mixed, after: mixed}> $diff */
    private function stringifyDiff(array $diff): string
    {
        $parts = [];
        foreach ($diff as $field => $change) {
            $parts[] = $field.': '.json_encode($change['before']).' -> '.json_encode($change['after']);
        }

        return implode('; ', $parts);
    }

    /**
     * Append-only audit row, as StaffPsaActionToolExecutor::auditEntityExecution:
     * ticket_id null, the entity in the summary tag (technician_action_logs has
     * no entity columns), and client_id SET, because the line is that client's
     * billing. Rate cards in the summary are staff-only cost data, the same
     * class get_recurring_profile returns (ruled acceptable, Q5).
     */
    private function audit(RecurringInvoiceProfileLine $line, RecurringInvoiceProfile $profile, int $clientId, string $actorLabel, string $contentHash, string $summary): void
    {
        TechnicianActionLog::create([
            'actor_id' => TechnicianConfig::requiredAiActorUserId(),
            'approver_user_id' => null,
            'actor_label' => $actorLabel,
            'action_type' => self::ACTION_TYPE,
            'tier' => TechnicianTier::Approve->value,
            'result_status' => 'executed',
            'ticket_id' => null,
            'client_id' => $clientId,
            'run_id' => null,
            'content_hash' => $contentHash,
            // Stored whole, never cut (diff:3): the column is TEXT and the
            // summary is bounded by MAX_REASON plus two MAX_TIERS rate cards,
            // a few KB at most.
            'summary' => '[recurring_profile_line#'.$line->id.'] '.$summary,
            'correlation_id' => (string) Str::uuid(),
        ]);
    }
}
