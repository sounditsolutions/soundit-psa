<?php

namespace App\Services\Agent\Escalation;

final class OperatorDeliveryResult
{
    public function __construct(
        public readonly bool $posted,
        public readonly bool $postedToChat,
        public readonly ?string $remoteMessageId,
        public readonly ?OperatorScanMetadata $scanMetadata = null,
    ) {}

    /**
     * scan_status 'unassessed' marks callers that never build OperatorScanMetadata
     * (notably emergency pages). 'assessed' from the metadata is now a fixed no-scan
     * value kept for the receipt shape: no output scan runs (card 2197PDm2).
     *
     * @return array<string, mixed>
     */
    public function scanReceipt(): array
    {
        return $this->scanMetadata?->toArray() ?? ['scan_status' => 'unassessed'];
    }
}
