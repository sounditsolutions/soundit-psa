<?php

namespace App\Services\Signing;

use App\Models\SignableDocument;
use Illuminate\Support\Collection;

/**
 * One contract's agreements and change orders, read under lock, and the single
 * line they must form: one final agreement, then change orders that each point
 * to the document before them. Generating a change order and applying one to
 * billing both read the chain here, so a chain that finals() refuses stops
 * both. Each also has refusals of its own.
 *
 * The caller locks the contract first.
 */
class ChangeOrderChain
{
    /** @param  Collection<int, SignableDocument>  $documents  keyed by id */
    private function __construct(private Collection $documents) {}

    public static function locked(int $contractId): self
    {
        return new self(SignableDocument::query()->where('contract_id', $contractId)->whereIn('kind', ['agreement', 'change_order'])
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id'));
    }

    /**
     * The final document a change order was made from.
     *
     * @throws ChangeOrderRefused
     */
    public function parentOf(SignableDocument $changeOrder): SignableDocument
    {
        // Only this contract's agreements and change orders are in $documents.
        $parent = $this->documents->get($changeOrder->parent_document_id);
        if ($parent === null || $parent->status === 'void') {
            throw new ChangeOrderRefused('chain_broken_link', 'Change order '.$changeOrder->version.' does not point to a usable agreement or change order on this contract.');
        }
        if (! $parent->isFinal()) {
            throw new ChangeOrderRefused('chain_parent_not_final', 'Change order '.$changeOrder->version.' is final, but the document it changes is not.');
        }

        return $parent;
    }

    /**
     * The final documents in order, the agreement first.
     *
     * @return non-empty-list<SignableDocument>
     *
     * @throws ChangeOrderRefused
     */
    public function finals(): array
    {
        $agreements = $this->documents->filter(fn (SignableDocument $document) => $document->kind === 'agreement' && $document->isFinal());
        if ($agreements->isEmpty()) {
            throw new ChangeOrderRefused('chain_no_final_agreement', 'This contract has no final agreement to change. An agreement is final once the client has signed it and, if that agreement needs a countersignature, it has been countersigned.');
        }
        if ($agreements->count() > 1) {
            throw new ChangeOrderRefused('chain_second_final_agreement', 'This contract has more than one signed agreement, so it is not clear which one to change.');
        }
        $finals = $this->documents->filter(fn (SignableDocument $document) => $document->kind === 'change_order' && $document->isFinal());
        foreach ($finals as $final) {
            $this->parentOf($final);
        }
        if ($this->live()->countBy('parent_document_id')->max() > 1) {
            throw new ChangeOrderRefused('chain_fork', 'Two change orders change the same document, so it is not clear which one comes next.');
        }
        $line = [$agreements->first()];
        while (($next = $finals->firstWhere('parent_document_id', end($line)->id)) !== null) {
            $line[] = $next;
        }
        if (count($line) - 1 !== $finals->count()) {
            throw new ChangeOrderRefused('chain_orphan_final', 'A final change order does not lead back to the signed agreement.');
        }

        return $line;
    }

    /** Is a change order still draft, sent, viewed, or waiting for our countersignature? */
    public function hasOpen(): bool
    {
        return $this->live()->contains(fn (SignableDocument $document) => ! $document->isFinal());
    }

    /**
     * Every document made from this one, directly or through another. Checks
     * nothing, so it also answers for a chain that finals() refuses.
     *
     * @return list<SignableDocument>
     */
    public function after(SignableDocument $document): array
    {
        $found = [];
        $from = [$document->id];
        while ($from !== []) {
            // A row already found is not followed again, so a loop of links ends.
            $next = $this->documents->filter(fn (SignableDocument $later) => in_array((int) $later->parent_document_id, $from, true) && ! isset($found[$later->id]));
            $found += $next->all();
            $from = $next->modelKeys();
        }

        return array_values($found);
    }

    /** Change orders that are final or open: a void one takes no place in the chain. */
    private function live(): Collection
    {
        return $this->documents->filter(fn (SignableDocument $document) => $document->kind === 'change_order' && $document->status !== 'void');
    }
}
