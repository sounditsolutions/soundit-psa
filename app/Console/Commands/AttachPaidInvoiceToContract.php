<?php

namespace App\Console\Commands;

use App\Enums\ContractStatus;
use App\Enums\InvoiceStatus;
use App\Models\Contract;
use App\Models\Invoice;
use App\Models\PrepayTransaction;
use App\Services\PrepayService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Attach one paid invoice that has no contract to one of its client's contracts.
 *
 * Dry run by default; --write opts in. The only invoice column written is
 * contract_id (updated_at keeps its value), through the query builder, so no
 * invoice event runs. With --deposit, the ledger row and the contract are saved
 * through their models, and their events do run.
 *
 * With --deposit, PrepayService::depositFromInvoice() runs in the same
 * transaction. It can return null without throwing; null or an exception rolls
 * the attach back.
 *
 * A write makes every check itself, inside one transaction, holding row locks
 * on the invoice and then the contract. That is the order depositFromInvoice()
 * takes them in.
 */
class AttachPaidInvoiceToContract extends Command
{
    protected $signature = 'invoices:attach-contract
        {invoice : Invoice id}
        {contract : Contract id}
        {--deposit : Also deposit the prepaid hours on the invoice lines to the contract}
        {--write : Write the change; without it the command only reports}';

    protected $description = 'Attach one paid invoice that has no contract to one hours-based contract of the same client (dry run unless --write)';

    protected $help = <<<'HELP'
        This command is approved for one run, on one invoice and one contract.
        Do not use it for any other invoice until these two gaps are decided:
        - Hours already credited by hand would be added a second time.
        - An invoice from another contract's recurring profile could be attached to the wrong contract.
        HELP;

    public function handle(PrepayService $prepay): int
    {
        $write = (bool) $this->option('write');
        $deposit = (bool) $this->option('deposit');
        $invoiceId = $this->id('invoice');
        $contractId = $this->id('contract');

        if ($invoiceId === null || $contractId === null) {
            return $this->refuse('invoice and contract must each be a positive whole number');
        }

        if (! $write) {
            $plan = $this->plan($invoiceId, $contractId, $deposit, false);
            if (is_string($plan)) {
                return $this->refuse($plan);
            }
            $this->report($plan, $deposit, 'DRY RUN');
            $this->info('Nothing was written. Add --write to make this change.');

            return self::SUCCESS;
        }

        $declined = false;
        $finished = false;
        try {
            $plan = DB::transaction(function () use ($prepay, $invoiceId, $contractId, $deposit, &$declined, &$finished) {
                $plan = $this->plan($invoiceId, $contractId, $deposit, true);
                if (is_string($plan)) {
                    return $plan;
                }

                $attached = DB::table('invoices')->where('id', $invoiceId)->whereNull('contract_id')
                    ->update(['contract_id' => $contractId]);
                if ($attached !== 1) {
                    throw new RuntimeException('Attach wrote no row.');
                }

                if ($deposit) {
                    $row = $prepay->depositFromInvoice($plan['invoice'], $plan['contract']);
                    if ($row === null) {
                        $declined = true;
                        throw new RuntimeException('Deposit declined.');
                    }
                    $plan['transaction_id'] = $row->id;
                    $plan['hours'] = (float) $row->hours;
                    $plan['balance_after'] = (float) $plan['contract']->fresh()->prepay_balance;
                    $plan['expiry'] = $row->expiry_date;
                }
                $finished = true;

                return $plan;
            });
        } catch (\Throwable $e) {
            // The class only: an exception message can carry row values.
            $this->error('Failed: '.($declined ? 'the prepay deposit was declined' : $e::class).'.');
            $this->error($finished
                ? 'The error came after the last write, so the change may have been kept. Read the invoice and the ledger before running this again.'
                : 'Everything was rolled back. Nothing was written.');

            return self::FAILURE;
        }

        if (is_string($plan)) {
            return $this->refuse($plan);
        }

        Log::info('[Invoice] Paid invoice attached to contract', [
            'invoice_id' => $invoiceId,
            'contract_id' => $contractId,
            'prepay_transaction_id' => $plan['transaction_id'],
        ]);
        $this->report($plan, $deposit, 'WRITTEN');

        return self::SUCCESS;
    }

    /**
     * Every check, and the figures to print. With $lock, both rows are read
     * FOR UPDATE, invoice first; the caller holds the transaction.
     *
     * @return string|array<string, mixed> why the run is refused, or the plan
     */
    private function plan(int $invoiceId, int $contractId, bool $deposit, bool $lock): string|array
    {
        $invoice = Invoice::withTrashed()->whereKey($invoiceId)->when($lock, fn ($q) => $q->lockForUpdate())->first();
        if ($invoice === null) {
            return "invoice {$invoiceId} does not exist";
        }
        $contract = Contract::whereKey($contractId)->when($lock, fn ($q) => $q->lockForUpdate())->first();

        if ($invoice->trashed()) {
            return "invoice {$invoiceId} is deleted";
        }
        if ($invoice->status !== InvoiceStatus::Paid) {
            return "invoice {$invoiceId} is not paid (status {$invoice->status->value})";
        }
        if ($invoice->contract_id !== null) {
            return "invoice {$invoiceId} already has contract {$invoice->contract_id}";
        }
        $ledgerId = $this->ledgerRowNaming($invoice);
        if ($ledgerId !== null) {
            return "prepay ledger row {$ledgerId} already names invoice {$invoiceId}";
        }
        if ($contract === null) {
            return "contract {$contractId} does not exist or is deleted";
        }
        if ($contract->status !== ContractStatus::Active) {
            return "contract {$contractId} is not active (status {$contract->status->value})";
        }
        if (! $contract->has_prepay || $contract->prepay_as_amount) {
            return "contract {$contractId} is not an hours-based prepay contract";
        }
        if ((int) $invoice->client_id !== (int) $contract->client_id) {
            return "invoice {$invoiceId} and contract {$contractId} belong to different clients";
        }

        // The same sum and rounding as PrepayService::depositFromInvoice().
        $minutes = (int) $invoice->lines->sum('prepaid_time_minutes');
        if ($deposit && $minutes <= 0) {
            return "--deposit was given but the lines of invoice {$invoiceId} carry no prepaid minutes";
        }
        $hours = $deposit ? round($minutes / 60, 4) : 0.0;
        $balance = (float) $contract->prepay_balance;

        return [
            'invoice' => $invoice,
            'contract' => $contract,
            'minutes' => $minutes,
            'hours' => $hours,
            'balance_before' => $balance,
            'balance_after' => $balance + $hours,
            // A first deposit's expiry; a write prints the ledger row's own date instead.
            'expiry' => $contract->prepay_expiry_months
                ? $invoice->invoice_date->copy()->addMonths((int) $contract->prepay_expiry_months)
                : null,
            'transaction_id' => null,
        ];
    }

    /** By invoice id on any contract, or by invoice number on the client's contracts, deleted ones included. */
    private function ledgerRowNaming(Invoice $invoice): ?int
    {
        return PrepayTransaction::query()
            ->where('invoice_id', $invoice->id)
            ->orWhere(fn ($q) => $q
                ->where('invoice_number', $invoice->invoice_number)
                ->whereIn('contract_id', Contract::withTrashed()->where('client_id', $invoice->client_id)->select('id')))
            ->orderBy('id')
            ->value('id');
    }

    /** @param array<string, mixed> $plan */
    private function report(array $plan, bool $deposit, string $mode): void
    {
        $invoice = $plan['invoice'];
        $money = fn ($value) => number_format((float) $value, 2, '.', '');

        $this->info("Mode: {$mode}");
        $this->line("Invoice: {$invoice->id} (".OutputFormatter::escape((string) $invoice->invoice_number).')');
        $this->line("Contract on the invoice: none -> {$plan['contract']->id}");
        // ProfitabilityService sums invoices.subtotal and invoices.total_cost by contract_id.
        $this->line("Added to the contract's profitability: revenue {$money($invoice->subtotal)}, cost {$money($invoice->total_cost)} (the whole invoice)");
        $this->line("Prepaid minutes on the lines: {$plan['minutes']}");
        $this->line('Hours added: '.match (true) {
            $deposit => $money($plan['hours']),
            $plan['minutes'] > 0 => 'none (--deposit was not given)',
            default => 'none (the lines carry no prepaid minutes)',
        });
        $this->line("Prepay balance: {$money($plan['balance_before'])} -> {$money($plan['balance_after'])} hours");
        $this->line('Deposit expires: '.($deposit ? $this->expiry($plan['expiry']) : 'no deposit'));

        if (! $deposit && $plan['minutes'] > 0) {
            $this->warn('No hours are added.');
            $this->warn('This command cannot add them later, because it refuses an invoice that has a contract.');
            $this->warn('If the invoice is later marked unpaid and then paid again, the normal payment path adds them, unless the contract has been deleted or changed to dollar prepay by then.');
        }
    }

    private function expiry(?Carbon $expiry): string
    {
        return $expiry === null
            ? 'never'
            : $expiry->format('Y-m-d').($expiry->lte(now()) ? ' (already past)' : ' (not yet past)');
    }

    private function id(string $argument): ?int
    {
        return filter_var($this->argument($argument), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
    }

    private function refuse(string $reason): int
    {
        $this->error("Refused: {$reason}.");
        $this->line('Nothing was written.');

        return self::FAILURE;
    }
}
