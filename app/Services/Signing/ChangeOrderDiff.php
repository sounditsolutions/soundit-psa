<?php

namespace App\Services\Signing;

use App\Enums\PricingMode;
use App\Enums\QuantityType;
use App\Support\TieredPricing;
use Illuminate\Support\Str;

/**
 * What a change order changes: the one classifier of the difference between two
 * sets of rendered lines (the signed parent's and the change order's own). It
 * works on the two arrays it is given and never reads the database, so it can
 * also be run on lines that are not saved yet.
 *
 * Every key is a shown key unless it is in BOOKKEEPING, including keys added to
 * contract lines later. A changed key that has no client wording refuses.
 *
 * Treated as EQUAL, and nothing else is:
 *  - a missing key and null, on any key;
 *  - unit_price, fixed_quantity, sku_id and sort_order: the same number written
 *    differently ("45.00", "45", 45, 45.0). 45.001 is not 45. A float is read as
 *    the text PHP writes for it, so digits beyond PHP's precision setting are lost;
 *  - is_taxable: every value PHP reads as false is "no", every other value is "yes";
 *  - pricing_mode: missing, null or an unknown value reads as graduated;
 *  - option_group and term: null and "";
 *  - pricing_tiers and sku_volume_tiers: null and an empty list; inside a band,
 *    a bound that is null, "" or missing, a price that is null or missing, a bound
 *    or price that is the same number written differently, and the order of the
 *    band's own keys. The number and order of bands both count.
 * Every other value, including any key not named here, is compared by type and
 * value, so a difference in form alone refuses rather than being hidden.
 *
 * A quantity the document prints for a resulting Fixed line must be the one
 * billing uses: a whole number, zero included. See unbillableQuantity().
 */
class ChangeOrderDiff
{
    /** Closed list. Never shown; a link going from null to an id or back is not a change. */
    public const BOOKKEEPING = ['id', 'contract_id', 'version', 'created_at', 'updated_at', 'source_profile_line_id'];

    /** Shown keys, each with the lang label of the row it is shown in. */
    private const SHOWN = [
        'description' => 'rate_card.description',
        'quantity_type' => 'rate_card.basis',
        'fixed_quantity' => 'rate_card.quantity',
        'unit_price' => 'rate_card.rate',
        'pricing_tiers' => 'rate_card.rate',
        'sku_volume_tiers' => 'rate_card.rate',
        'pricing_mode' => 'change_order.pricing',
        'is_taxable' => 'rate_card.taxable',
    ];

    /** What staff call a key in a refusal. A key without an entry is named as it is stored. */
    private const STAFF_NAMES = [
        'description' => 'description', 'quantity_type' => 'quantity basis', 'fixed_quantity' => 'quantity', 'unit_price' => 'rate',
        'pricing_tiers' => 'rate bands', 'sku_volume_tiers' => 'product volume rate card', 'pricing_mode' => 'pricing mode',
        'is_taxable' => 'taxable', 'sku_id' => 'product', 'sort_order' => 'position', 'source' => 'source',
    ];

    /** Shown to the client, but billing will not apply it at signing. So is any added or removed line. */
    private const NOT_APPLIED_AT_SIGNING = ['quantity_type', 'sku_volume_tiers'];

    /**
     * Keys that do not refuse a new line although its cell leaves them out. The
     * agreement's rate card does show option_group and term; compare() refuses a
     * resulting line that has either, so here they are always empty.
     */
    private const UNSHOWN_ON_NEW_LINE = ['sku_id', 'sort_order', 'source', 'option_group', 'term'];

    /**
     * @param  array<int, array<string, mixed>>  $was  the parent's rendered lines
     * @param  array<int, array<string, mixed>>  $becomes  the resulting rendered lines, complete
     * @return array{
     *     lines: list<array{change: string, position: int, was: ?array, becomes: ?array, fields: array<string, array{was: mixed, becomes: mixed, applies_at_signing: bool}>}>,
     *     counts: array{changed: int, added: int, removed: int},
     *     not_applied: list<array{position: int, change: string, field: ?string}>,
     *     applies_at_signing: bool
     * }
     *
     * @throws ChangeOrderRefused
     */
    public function compare(array $was, array $becomes): array
    {
        [$pairs, $removed, $added] = $this->match(array_values($was), array_values($becomes));
        foreach ($becomes as $line) {
            $this->refuseOptionOrTerm($line, null);
        }
        $lines = [];
        foreach ($pairs as [$old, $new]) {
            $fields = $this->changedFields($old, $new);
            if ($fields !== []) {
                $lines[] = ['change' => 'changed', 'position' => $this->position($old), 'was' => $old, 'becomes' => $new, 'fields' => $fields];
            }
        }
        foreach ($removed as $line) {
            $lines[] = ['change' => 'removed', 'position' => $this->position($line), 'was' => $line, 'becomes' => null, 'fields' => []];
        }
        foreach ($added as $line) {
            $this->refuseUnshownKeys($line);
            $lines[] = ['change' => 'added', 'position' => $this->position($line), 'was' => null, 'becomes' => $line, 'fields' => []];
        }
        usort($lines, fn (array $a, array $b) => $a['position'] <=> $b['position']);

        $counts = ['changed' => 0, 'added' => 0, 'removed' => 0];
        $notApplied = [];
        foreach ($lines as $line) {
            $counts[$line['change']]++;
            if ($line['change'] !== 'changed') {
                $notApplied[] = ['position' => $line['position'], 'change' => $line['change'], 'field' => null];
            }
            foreach ($line['fields'] as $field => $change) {
                if (! $change['applies_at_signing']) {
                    $notApplied[] = ['position' => $line['position'], 'change' => 'changed', 'field' => $field];
                }
            }
        }

        return ['lines' => $lines, 'counts' => $counts, 'not_applied' => $notApplied, 'applies_at_signing' => $notApplied === []];
    }

    /**
     * Prove the diff is complete: the parent's lines plus the diff must give the
     * resulting lines over every key that is not bookkeeping, in order.
     *
     * @throws ChangeOrderRefused
     */
    public function assertRebuilds(array $was, array $diff, array $becomes): void
    {
        $rebuilt = [];
        foreach ($was as $line) {
            $rebuilt[$this->position($line)] = $line;
        }
        foreach ($diff['lines'] as $line) {
            if ($line['change'] === 'removed') {
                unset($rebuilt[$line['position']]);
            } elseif ($line['change'] === 'added') {
                $rebuilt[$line['position']] = $line['becomes'];
            } else {
                foreach ($line['fields'] as $field => $change) {
                    $rebuilt[$line['position']][$field] = $change['becomes'];
                }
            }
        }
        ksort($rebuilt);
        $rebuilt = array_values($rebuilt);
        $becomes = array_values($becomes);
        $complete = count($rebuilt) === count($becomes);
        foreach ($complete ? $becomes : [] as $index => $line) {
            foreach (array_diff(array_keys($line + $rebuilt[$index]), self::BOOKKEEPING) as $key) {
                $complete = $complete && $this->same($key, $rebuilt[$index][$key] ?? null, $line[$key] ?? null);
            }
        }
        if (! $complete) {
            throw new ChangeOrderRefused('change_order_diff_incomplete', 'The list of changes does not account for every difference from the signed lines, so nothing was saved.');
        }
    }

    /**
     * The changes table as text: one row for each label that changes on a line,
     * and one for each added or removed line. Every surface that shows a change
     * order shows these rows.
     *
     * @return list<array{line: string, what: string, was: string, becomes: string, applies_at_signing: bool}>
     */
    public function table(array $diff): array
    {
        $rows = [];
        foreach ($diff['lines'] as $line) {
            if ($line['change'] !== 'changed') {
                $rows[] = [
                    'line' => (string) ($line['was'] ?? $line['becomes'])['description'],
                    'what' => __('signing.change_order.'.$line['change']),
                    'was' => $line['was'] === null ? '' : $this->summary($line['was']),
                    'becomes' => $line['becomes'] === null ? '' : $this->summary($line['becomes']),
                    'applies_at_signing' => false,
                ];

                continue;
            }
            foreach (array_unique(self::SHOWN) as $label) {
                $fields = array_intersect_key($line['fields'], array_flip(array_keys(self::SHOWN, $label, true)));
                $was = $this->text($label, $line['was']);
                $becomes = $this->text($label, $line['becomes']);
                // A new basis changes the Quantity cell ("variable" or a number) even when the stored quantity stays.
                $newBasis = $label === self::SHOWN['fixed_quantity'] && isset($line['fields']['quantity_type']);
                if ($fields === [] && ! ($newBasis && $was !== $becomes)) {
                    continue;
                }
                $rows[] = [
                    'line' => (string) $line['was']['description'], 'what' => __('signing.'.$label), 'was' => $was, 'becomes' => $becomes,
                    'applies_at_signing' => $fields !== [] && ! in_array(false, array_column($fields, 'applies_at_signing'), true),
                ];
            }
        }

        return $rows;
    }

    /**
     * Which line became which. Three steps, each on what the earlier ones left:
     * the same profile link; the same product, description and basis; the same
     * position and product. Two lines left at the same position with different
     * products refuse, and so does a pair tied to two different profile lines, or
     * a pair with no product while another line without one is also left. What no
     * step matches is read as removed or added. So a line with no profile link
     * that is both moved, to a position no signed line has, and reworded or given
     * a new basis, is read as one line removed and another added. That is not so
     * when a line no earlier step matched now has its old position: with the same
     * product those two are paired, and with another product it refuses. When
     * neither of the two has a product it refuses if any other line without one is
     * left. The moved line is such a line, unless it has also gained a product.
     *
     * @return array{0: list<array{0: array, 1: array}>, 1: list<array>, 2: list<array>} pairs, removed, added
     */
    private function match(array $was, array $becomes): array
    {
        $this->refuseRepeatedPosition($was);
        $this->refuseRepeatedPosition($becomes);

        $link = fn (array $line) => $this->link($line);
        $sameLink = fn (array $line) => 'are tied to the same recurring profile line';
        $this->refuseRepeatedIdentity($was, $link, $sameLink);
        $this->refuseRepeatedIdentity($becomes, $link, $sameLink);
        $pairs = $this->take($was, $becomes, $link);

        $content = fn (array $line) => json_encode([
            $this->number($line['sku_id'] ?? null), (string) ($line['description'] ?? ''), $this->basis($line)->value,
        ], JSON_THROW_ON_ERROR);
        $sameContent = fn (array $line) => ($line['sku_id'] ?? null) === null
            ? 'have no product, and the same description and quantity basis'
            : 'have the same product, description and quantity basis';
        $this->refuseRepeatedIdentity($was, $content, $sameContent);
        $this->refuseRepeatedIdentity($becomes, $content, $sameContent);
        foreach ($this->take($was, $becomes, $content) as $pair) {
            $this->refuseDifferentLinks(...$pair);
            $pairs[] = $pair;
        }

        $productless = fn (array $lines) => count(array_filter($lines, fn (array $line) => ($line['sku_id'] ?? null) === null));
        $severalProductless = $productless($was) > 1 || $productless($becomes) > 1;
        foreach ($this->take($was, $becomes, fn (array $line) => (string) $this->position($line)) as [$old, $new]) {
            if (! $this->same('sku_id', $old['sku_id'] ?? null, $new['sku_id'] ?? null)) {
                throw new ChangeOrderRefused('change_order_position_reused', $this->name($new).' sits where '.$this->name($old).' was signed, but its product is different. To change a product, remove the line and add the new one at a position that none of the signed lines has.', 'sku_id');
            }
            if (($old['sku_id'] ?? null) === null && $severalProductless) {
                throw new ChangeOrderRefused('change_order_null_product_ambiguous', $this->name($old).' has no product, and neither does another line that could not be matched, so it is not certain which line became which.');
            }
            $this->refuseDifferentLinks($old, $new);
            $pairs[] = [$old, $new];
        }

        return [$pairs, $was, $becomes];
    }

    /** Pair the lines of both sides that share a key, and take them out of both lists. A null key pairs nothing. */
    private function take(array &$was, array &$becomes, callable $key): array
    {
        $pairs = [];
        foreach ($was as $i => $old) {
            foreach ($becomes as $j => $new) {
                if ($key($old) !== null && $key($old) === $key($new)) {
                    $pairs[] = [$old, $new];
                    unset($was[$i], $becomes[$j]);

                    break;
                }
            }
        }

        return $pairs;
    }

    private function refuseRepeatedPosition(array $lines): void
    {
        $seen = [];
        foreach ($lines as $line) {
            $position = $this->position($line);
            if (isset($seen[$position])) {
                throw new ChangeOrderRefused('change_order_position_repeated', $this->name($seen[$position]).' and '.$this->name($line).' have the same position in one set of lines, so lines cannot be matched safely.', 'sort_order');
            }
            $seen[$position] = $line;
        }
    }

    private function refuseRepeatedIdentity(array $lines, callable $key, callable $why): void
    {
        $seen = [];
        foreach ($lines as $line) {
            $identity = $key($line);
            if ($identity === null) {
                continue;
            }
            if (isset($seen[$identity])) {
                throw new ChangeOrderRefused('change_order_identity_ambiguous', $this->name($seen[$identity]).' and '.$this->name($line).' '.$why($line).', so a change order could not tell them apart.');
            }
            $seen[$identity] = $line;
        }
    }

    /** Billing pairs by the link first, so two set links that differ would write to another row. */
    private function refuseDifferentLinks(array $old, array $new): void
    {
        if ($this->link($old) !== null && $this->link($new) !== null && $this->link($old) !== $this->link($new)) {
            throw new ChangeOrderRefused('change_order_source_link_changed', $this->name($new).' is now tied to a different recurring profile line than when it was signed, so billing could change the wrong line.', 'source_profile_line_id');
        }
    }

    private function refuseOptionOrTerm(array $line, ?string $changed): void
    {
        foreach (['option_group' => 'an option group', 'term' => 'a term'] as $field => $words) {
            if ($changed === $field || ! $this->same($field, $line[$field] ?? null, null)) {
                throw new ChangeOrderRefused('change_order_option_or_term', $this->name($line).' '.($changed === $field ? 'has a changed ' : 'has ').($changed === $field ? substr(strstr($words, ' '), 1) : $words).'. A change order cannot carry options or terms.', $field);
            }
        }
    }

    /** What a new line cannot carry: unknown keys, bands its Rate cell cannot show, and a Fixed quantity billing would not use. */
    private function refuseUnshownKeys(array $line): void
    {
        foreach ($line as $field => $value) {
            if ($value !== null && ! isset(self::SHOWN[$field]) && ! in_array($field, [...self::BOOKKEEPING, ...self::UNSHOWN_ON_NEW_LINE], true)) {
                $this->refuseNewLine($line, $field, 'there is no client wording for its "'.$field.'" value');
            }
            if (($why = $this->unshownInBands($field, $value)) !== null) {
                $this->refuseNewLine($line, $field, 'its '.self::STAFF_NAMES[$field].' cannot be shown, because '.$why);
            }
        }
        if (($why = $this->unbillableQuantity($line)) !== null) {
            $this->refuseNewLine($line, 'fixed_quantity', $why);
        }
    }

    /**
     * Why the quantity of a resulting line refuses. Billing cuts a Fixed quantity
     * to its whole part, charges a negative one as 0 and an empty one as 1, so
     * those would print one quantity and bill another. Zero is billed as zero. It
     * is asked about an added line, and about a changed one when its quantity or
     * basis changed; never about the signed side, and not about a counted line.
     */
    private function unbillableQuantity(array $line): ?string
    {
        if ($this->basis($line)->isDynamic()) {
            return null;
        }
        $quantity = $line['fixed_quantity'] ?? '';
        if ($quantity === '') {
            return 'the line has no quantity';
        }

        return (int) $quantity < 0 || $this->number($quantity) !== (string) (int) $quantity ? $this->notAsWritten('quantity', $quantity, '') : null;
    }

    /**
     * Why a list of bands refuses. It is asked about the bands of an added line,
     * both sides of changed bands, and unchanged bands beside another change in
     * the Rate cell; not about a removed line. Each printed limit and price must
     * be the one billing uses, every printed band one billing can charge, and a
     * line's own bands must stand in the order billing reads them.
     */
    private function unshownInBands(string $field, mixed $tiers): ?string
    {
        $bound = ['pricing_tiers' => 'up_to', 'sku_volume_tiers' => 'up_to_gb'][$field] ?? null;
        if ($bound === null || $tiers === null || $tiers === []) {
            return null;
        }
        if (! is_array($tiers) || ! array_is_list($tiers)) {
            return 'the value is not stored as a list of bands';
        }
        $limits = [];
        foreach ($tiers as $tier) {
            if (! is_array($tier)) {
                return 'the value is not stored as a list of bands';
            }
            if ($tier !== [] && array_is_list($tier)) {
                return 'a list is stored where a band should be';
            }
            foreach (array_diff(array_keys($tier), [$bound, 'unit_price']) as $key) {
                return 'the '.$this->quoted($key).' value inside a band has no client wording';
            }
            $price = $tier['unit_price'] ?? '';
            if ($price === '') {
                return 'a band has no price';
            }
            // Billing rounds to the cent. The second form writes every digit of that, which PHP's own text for a large number does not.
            $billed = round((float) $price, 2);
            if ($this->number($price) !== $this->number($billed) || $this->number($price) !== $this->number(number_format($billed, 2, '.', ''))) {
                return $this->notAsWritten('price', $price);
            }
            // The volume card's cell reads the limit of every band; a line's own band without one is unlimited.
            if ($field === 'sku_volume_tiers' && ! array_key_exists($bound, $tier)) {
                return 'a band has no limit';
            }
            $limit = $tier[$bound] ?? null;
            if ($limit !== null && ((int) $limit < 1 || $this->number($limit) !== (string) (int) $limit)) {
                return $this->notAsWritten('limit', $limit);
            }
            $limits[] = $limit === null ? 'unlimited' : (string) (int) $limit;
        }
        if (count(array_unique($limits)) < count($limits)) {
            return 'two bands have the same limit, so the client could not tell which one is charged';
        }
        // The volume card's cell prints this last step itself.
        if ($field === 'pricing_tiers' && ! in_array('unlimited', $limits, true)) {
            return 'the highest band has a limit, and billing would charge its price above that limit too';
        }
        // Billing sorts the bands first. The cell prints a line's own bands as stored, and sorts only the volume card.
        $limits = array_map(fn (string $limit) => $limit === 'unlimited' ? INF : (int) $limit, $limits);
        $sorted = $limits;
        sort($sorted);
        if ($field === 'pricing_tiers' && $limits !== $sorted) {
            return 'the bands are not in order of their limits';
        }

        return null;
    }

    /** The signed bands are asked first, and a fault in them says so: the new ones may not have it. */
    private function unshownOnEitherSide(string $field, mixed $was, mixed $becomes): ?string
    {
        $signed = $this->unshownInBands($field, $was);

        return $signed === null ? $this->unshownInBands($field, $becomes) : 'as signed, '.$signed;
    }

    /** A stored value for a refusal: plain text, cut short, and not escaped here. Whatever prints it must escape it. */
    private function quoted(string|int|float $value): string
    {
        return '"'.Str::limit((string) $value, 40).'"';
    }

    private function notAsWritten(string $what, mixed $value, string $where = ' in a band'): string
    {
        return 'billing would not use the '.$what.(is_string($value) || is_int($value) || is_float($value) ? ' '.$this->quoted($value) : '').$where.' as it is written';
    }

    /** @return array<string, array{was: mixed, becomes: mixed, applies_at_signing: bool}> */
    private function changedFields(array $old, array $new): array
    {
        $fields = [];
        foreach (array_diff(array_keys($old + $new), self::BOOKKEEPING) as $field) {
            $was = $old[$field] ?? null;
            $becomes = $new[$field] ?? null;
            if ($this->same($field, $was, $becomes)) {
                continue;
            }
            $this->refuseOptionOrTerm($new, $field);
            if (! isset(self::SHOWN[$field])) {
                $this->refuseField($new, $field, 'there is no client wording for it');
            }
            if ($field === 'pricing_mode' && ! ($this->hasBands($old) && $this->hasBands($new))) {
                $this->refuseField($new, $field, 'the line does not have rate bands both before and after');
            }
            if (($why = $this->unshownOnEitherSide($field, $was, $becomes)) !== null) {
                $this->refuseField($new, $field, $why);
            }
            // A changed key in the Rate cell prints the line's rate, so bands the cell cannot show refuse even when they did not change.
            foreach (self::SHOWN[$field] === 'rate_card.rate' ? ['pricing_tiers', 'sku_volume_tiers'] : [] as $bands) {
                if (($why = $this->unshownOnEitherSide($bands, $old[$bands] ?? null, $new[$bands] ?? null)) !== null) {
                    $this->refuseField($new, $field, 'its '.self::STAFF_NAMES[$bands].' cannot be shown, because '.$why);
                }
            }
            // A Fixed line whose quantity or basis changed prints its quantity. A counted one prints no number, so its quantity is
            // not checked; from one counted basis to another there is no Quantity cell at all. Only the new quantity is checked,
            // so a signed fraction can be corrected.
            if (in_array($field, ['quantity_type', 'fixed_quantity'], true) && ($why = $this->unbillableQuantity($new)) !== null) {
                $this->refuseField($new, 'fixed_quantity', $why);
            }
            // An unchanged mode has no Pricing row here, and without one new bands read as graduated. A changed mode refuses as itself, above.
            if ($field === 'pricing_tiers' && ! $this->hasBands($old) && $this->hasBands($new)
                && PricingMode::fromStored($new['pricing_mode'] ?? null) === PricingMode::Volume
                && $this->same('pricing_mode', $old['pricing_mode'] ?? null, $new['pricing_mode'] ?? null)) {
                $this->refuseField($new, $field, 'the client would not see how the new bands are charged');
            }
            if (! $this->isVisible($field, $old, $new)) {
                $this->refuseField($new, $field, 'the client would not see it in the table of changes');
            }
            $fields[$field] = ['was' => $was, 'becomes' => $becomes, 'applies_at_signing' => ! in_array($field, self::NOT_APPLIED_AT_SIGNING, true)];
        }
        if (isset($fields['quantity_type'], $fields['fixed_quantity'])) {
            $fields['fixed_quantity']['applies_at_signing'] = false;
        }

        return $fields;
    }

    /**
     * Would the client see this change in the table? One Rate cell stands for
     * three keys and a counted line shows no number, so a changed value can be
     * absent from the cell, or hidden behind another change in the same cell.
     */
    private function isVisible(string $field, array $old, array $new): bool
    {
        $inCell = match ($field) {
            'unit_price' => ! $this->hasBands($new) && empty($new['sku_volume_tiers']),
            'pricing_tiers' => $this->hasBands($old) || $this->hasBands($new),
            'sku_volume_tiers' => (empty($old[$field]) || ! $this->hasBands($old)) && (empty($new[$field]) || ! $this->hasBands($new)),
            'fixed_quantity' => ! $this->basis($new)->isDynamic() || ($new[$field] ?? null) === null,
            default => true,
        };

        return $inCell && $this->text(self::SHOWN[$field], $old) !== $this->text(self::SHOWN[$field], $new);
    }

    private function refuseField(array $line, string $field, string $why): never
    {
        throw new ChangeOrderRefused('change_order_field_unsupported', 'A change order cannot change the '.self::staffName($field).' on '.$this->name($line).': '.$why.'.', $field);
    }

    /** An added line was not there before, so nothing on it is being changed. */
    private function refuseNewLine(array $line, string $field, string $why): never
    {
        throw new ChangeOrderRefused('change_order_field_unsupported', 'A change order cannot add '.$this->name($line).': '.$why.'.', $field);
    }

    /** What staff call a key. */
    public static function staffName(string $field): string
    {
        return self::STAFF_NAMES[$field] ?? '"'.$field.'" value';
    }

    /** Do two values of a key mean the same, by the rules at the top of this class? */
    public function same(string $field, mixed $a, mixed $b): bool
    {
        return $this->meaning($field, $a) === $this->meaning($field, $b);
    }

    private function meaning(string $field, mixed $value): mixed
    {
        return match ($field) {
            'unit_price', 'fixed_quantity', 'sku_id', 'sort_order' => $this->number($value),
            'is_taxable' => (bool) $value,
            'pricing_mode' => PricingMode::fromStored($value)->value,
            'option_group', 'term' => $value === '' ? null : $value,
            'pricing_tiers' => $this->bands($value, 'up_to'),
            'sku_volume_tiers' => $this->bands($value, 'up_to_gb'),
            default => $value,
        };
    }

    /** A plain decimal without leading or trailing zeros; anything that is not one is returned as it is. */
    private function number(mixed $value): mixed
    {
        if (! (is_int($value) || is_float($value) || is_string($value)) || ! preg_match('/^(-?)0*(\d+)(?:\.(\d*?)0*)?$/D', (string) $value, $parts)) {
            return $value;
        }
        $number = $parts[2].(($parts[3] ?? '') === '' ? '' : '.'.$parts[3]);

        return ($number === '0' ? '' : $parts[1]).$number;
    }

    private function bands(mixed $tiers, string $bound): mixed
    {
        if ($tiers === null || $tiers === []) {
            return null;
        }
        if (! is_array($tiers)) {
            return $tiers;
        }

        return array_map(function (mixed $tier) use ($bound): mixed {
            if (! is_array($tier)) {
                return $tier;
            }
            $tier[$bound] = ($tier[$bound] ?? '') === '' ? null : $this->number($tier[$bound]);
            $tier['unit_price'] = $this->number($tier['unit_price'] ?? null);
            ksort($tier);

            return $tier;
        }, $tiers);
    }

    private function link(array $line): ?string
    {
        return isset($line['source_profile_line_id']) ? (string) $line['source_profile_line_id'] : null;
    }

    private function position(array $line): int
    {
        if (! is_numeric($line['sort_order'] ?? null)) {
            $this->refuseField($line, 'sort_order', 'the line has no position');
        }

        return (int) $line['sort_order'];
    }

    private function basis(array $line): QuantityType
    {
        return QuantityType::from($line['quantity_type']);
    }

    private function hasBands(array $line): bool
    {
        return TieredPricing::normalize($line['pricing_tiers'] ?? []) !== [];
    }

    private function name(array $line): string
    {
        return 'the line "'.($line['description'] ?? '').'"';
    }

    /** One cell, in the words the agreement's own rate card uses. */
    private function text(string $label, array $line): string
    {
        return match ($label) {
            'rate_card.description' => (string) $line['description'],
            'rate_card.basis' => __('signing.rate_card.'.$this->basis($line)->value),
            'rate_card.quantity' => $this->basis($line)->isDynamic() ? __('signing.rate_card.variable') : (string) ($line['fixed_quantity'] ?? ''),
            'rate_card.rate' => TemplateMerge::rate($line),
            'change_order.pricing' => __('signing.change_order.pricing_'.PricingMode::fromStored($line['pricing_mode'] ?? null)->value),
            'rate_card.taxable' => __('signing.rate_card.'.(empty($line['is_taxable']) ? 'no' : 'yes')),
        };
    }

    /** An added or removed line in one cell, every number with its label. Its description is in the Line column. */
    private function summary(array $line): string
    {
        $parts = [$this->text('rate_card.basis', $line)];
        if (! $this->basis($line)->isDynamic()) {
            $parts[] = __('signing.rate_card.quantity').': '.$this->text('rate_card.quantity', $line);
        }
        $parts[] = __('signing.rate_card.rate').': '.$this->text('rate_card.rate', $line);
        if ($this->hasBands($line)) {
            $parts[] = __('signing.change_order.pricing').': '.$this->text('change_order.pricing', $line);
        }
        $parts[] = __('signing.rate_card.taxable').': '.$this->text('rate_card.taxable', $line);
        foreach (['option_group', 'term'] as $field) {
            if (($line[$field] ?? '') !== '') {
                $parts[] = __('signing.rate_card.'.$field).': '.$line[$field];
            }
        }

        return implode(' · ', $parts);
    }
}
