<?php

namespace App\Services\Signing;

use App\Enums\QuantityType;
use App\Models\AgreementTemplate;
use App\Models\Contract;
use App\Models\ContractActivity;
use App\Models\SignableDocument;
use App\Models\Sku;
use App\Services\Graph\GraphClientException;
use App\Services\Graph\GraphMailboxMissingException;
use App\Services\Graph\GraphTokenException;
use App\Support\PortalConfig;
use App\Support\PricingModelOverride;
use App\Support\TieredPricing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class SigningService
{
    public function __construct(private PdfRenderer $renderer, private TemplateMerge $merge, private ChangeOrderDiff $changes) {}

    /**
     * The answers from Microsoft Graph to the mail request that mean it did not take the mail.
     * Any other answer, and no answer at all, leaves open whether the mail went out.
     */
    private const MAIL_REFUSED = [400, 401, 403, 404, 413, 429];

    /**
     * Commit first, then mail (#8788): the client must never hold a link that a rollback has
     * cancelled, and no lock is held while Microsoft answers. The signing_sent row says
     * mail_confirmed=false until the mail step has finished, so a document whose send stopped
     * halfway can be told from one whose mail was accepted.
     */
    public function send(SignableDocument $document): void
    {
        [$document, $sent, $mail] = DB::transaction(function () use ($document): array {
            // The contract first, as generate() and the billing apply do. Without this lock the record
            // written below could wait for an apply on this contract while that apply waits for this document.
            Contract::withTrashed()->whereKey($document->contract_id)->lockForUpdate()->first();
            $document = SignableDocument::query()->lockForUpdate()->findOrFail($document->id);
            if (! config('signing.enabled') || $document->status !== 'draft') {
                throw new RuntimeException('signing_send_unavailable');
            }
            // The page where a client would sign a change order is not built. A sent link would open the agreement page, and signing there would fail.
            if ($document->kind === 'change_order') {
                throw new RuntimeException('change_order_send_not_built');
            }
            $token = Str::random(48);
            $url = url('/sign/'.$token);
            // Everything the mail needs is made here, so a failure in it writes nothing.
            try {
                $email = app(\App\Services\EmailService::class);
                $subject = __('signing.mail.'.$document->kind.'.subject', ['company' => self::senderName()]);
                $body = __('signing.mail.'.$document->kind.'.body', ['url' => $url]);
            } catch (Throwable $error) {
                throw new RuntimeException('signing_mail_failed', 0, $error);
            }
            $document->update([
                'token_hash' => hash('sha256', $token), 'token_expires_at' => now()->addDays(config('signing.token_ttl_days', 14)),
                'status' => 'sent', 'sent_at' => now(),
            ]);
            // Option A (card 6b18387c): the client at send, in the same transaction as status=sent.
            $sent = ContractActivity::create([
                'contract_id' => $document->contract_id, 'user_id' => auth()->id(), 'action' => BillingApplyOnSign::SENT,
                'changes' => [
                    'document_id' => $document->id, 'client_id' => Contract::query()->whereKey($document->contract_id)->value('client_id'),
                    'mail_confirmed' => false,
                ],
                'created_at' => now(),
            ]);

            return [$document, $sent, fn () => $email->sendNew(
                $document->recipient_email, $subject, $body, $document->recipient_name,
                redact: [$url, htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')],
                // A 429 is a refusal, so the document goes back to draft at once and staff send again.
                waitOnRateLimit: false,
            )];
        });
        try {
            $mail();
            $sent->update(['changes' => ['mail_confirmed' => true] + $sent->changes]);
        } catch (Throwable $error) {
            $undone = self::mailRefused($error) && $this->undoSend($document, $sent);
            throw new RuntimeException($undone ? 'signing_mail_failed' : 'signing_mail_unconfirmed', 0, $error);
        }
    }

    /** True only where the mail cannot have gone out: Graph refused it, or it was never asked. */
    private static function mailRefused(Throwable $error): bool
    {
        return $error instanceof GraphMailboxMissingException
            || $error instanceof GraphTokenException
            || ($error instanceof GraphClientException && in_array($error->getHttpStatus(), self::MAIL_REFUSED, true));
    }

    /**
     * Take back what send() wrote, and only if nothing has moved since: the document is still
     * "sent" with the same token, so not viewed, signed or voided. Never throws; false means
     * the document was left alone.
     */
    private function undoSend(SignableDocument $written, ContractActivity $sent): bool
    {
        try {
            return DB::transaction(function () use ($written, $sent): bool {
                Contract::withTrashed()->whereKey($written->contract_id)->lockForUpdate()->first();
                $document = SignableDocument::query()->lockForUpdate()->findOrFail($written->id);
                if ($document->status !== 'sent' || $document->token_hash !== $written->token_hash) {
                    return false;
                }
                $document->update(['status' => 'draft', 'sent_at' => null, 'token_hash' => null, 'token_expires_at' => null]);
                $sent->delete();

                return true;
            });
        } catch (Throwable) {
            return false;
        }
    }

    /** True for a sent document whose mail step did not finish: the mail may or may not have gone out. */
    public static function mailUnconfirmed(SignableDocument $document): bool
    {
        // Read without a lock: this is for a page, which must not wait for a billing apply.
        return $document->status === 'sent' && ContractActivity::query()
            ->where('contract_id', $document->contract_id)->where('action', BillingApplyOnSign::SENT)->get()
            ->contains(fn (ContractActivity $row) => ($row->changes['document_id'] ?? null) === $document->id
                && ($row->changes['mail_confirmed'] ?? true) === false);
    }

    /**
     * The MSP name for signing mail and pages: the Branding company name, trimmed of
     * Unicode whitespace (#7783). Empty and whitespace-only names fall back to the app
     * name here; other PortalConfig consumers are unchanged.
     */
    public static function senderName(): string
    {
        $name = preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', PortalConfig::companyName()) ?? '';

        return $name !== '' ? $name : (string) config('app.name');
    }

    /**
     * senderName() for the public signing pages (#7787). The neutral page is the error
     * fallback and the confirmation pages render after the signature has committed, so
     * a failed Setting read shows the app name instead of turning the page into an error.
     */
    public static function pageSenderName(): string
    {
        try {
            return self::senderName();
        } catch (Throwable) {
            return (string) config('app.name');
        }
    }

    private function liveToken(string $token): SignableDocument
    {
        if (! config('signing.enabled') || ! preg_match('/^[A-Za-z0-9]{48}$/D', $token)) {
            throw new RuntimeException('signing_link_unavailable');
        }
        $hash = hash('sha256', $token);
        $document = SignableDocument::query()->where('token_hash', $hash)->lockForUpdate()->first();
        if (! $document || ! hash_equals($document->token_hash, $hash)
            || ! in_array($document->status, ['sent', 'viewed'], true)
            || ! $document->token_expires_at || $document->token_expires_at->isPast()) {
            throw new RuntimeException('signing_link_unavailable');
        }

        return $document;
    }

    public function view(string $token): SignableDocument
    {
        return DB::transaction(function () use ($token) {
            $document = $this->liveToken($token);
            if ($document->viewed_at === null) {
                $document->update(['viewed_at' => now(), 'status' => 'viewed']);
            }

            return $document;
        });
    }

    public function bytes(SignableDocument $document): string
    {
        $bytes = Storage::disk('local')->get($document->pdf_path);
        if (! hash_equals($document->pdf_sha256, hash('sha256', $bytes))) {
            throw new RuntimeException('signing_pdf_mismatch');
        }

        return $bytes;
    }

    public function sign(string $token, string $typedName, string $shownHash, string $ip, string $userAgent): void
    {
        $signed = DB::transaction(function () use ($token, $typedName, $shownHash, $ip, $userAgent): SignableDocument {
            $document = $this->liveToken($token);
            if ($document->kind !== 'agreement') {
                throw new RuntimeException('signing_kind_mismatch');
            }
            $this->bytes($document);
            if (! hash_equals($document->pdf_sha256, $shownHash) || trim($typedName) === '' || mb_strlen($typedName) > 255) {
                throw new RuntimeException('signing_form_invalid');
            }
            $this->snapshot($document, 'client', $document->recipient_name, $document->recipient_email, $typedName, $ip, $userAgent);
            $document->update(['status' => 'signed', 'token_hash' => null, 'token_expires_at' => null]);

            return $document;
        });
        // Condition A: billing runs only after the signature has committed. A client signature acts as the system (user_id null).
        $this->applyBilling($signed, null);
    }

    private function applyBilling(SignableDocument $document, ?int $actorUserId): void
    {
        try {
            if ($document->isFinal()) {
                app(BillingApplyOnSign::class)->afterFinal($document, $actorUserId);
            }
        } catch (Throwable $error) {
            try {
                \Illuminate\Support\Facades\Log::warning('signing_billing_apply_failed', ['exception_class' => $error::class]);
            } catch (Throwable) {
                // The signature has committed; a failing logger must not turn it into an error for the signer.
            }
        }
    }

    public function accept(string $token, string $typedName, string $shownHash, string $ip, string $userAgent): void
    {
        DB::transaction(function () use ($token, $typedName, $shownHash, $ip, $userAgent): void {
            $document = $this->liveToken($token);
            if ($document->kind !== 'proposal') {
                throw new RuntimeException('signing_kind_mismatch');
            }
            $this->bytes($document);
            if (! hash_equals($document->pdf_sha256, $shownHash) || trim($typedName) === '' || mb_strlen($typedName) > 255) {
                throw new RuntimeException('signing_form_invalid');
            }
            $this->snapshot($document, 'acceptance', $document->recipient_name, $document->recipient_email, $typedName, $ip, $userAgent);
            $document->update(['status' => 'accepted', 'token_hash' => null, 'token_expires_at' => null]);
        });
    }

    private function snapshot(SignableDocument $document, string $role, string $name, string $email, string $typedName, string $ip, string $agent, ?int $userId = null): void
    {
        $document->snapshots()->create([
            'role' => $role, 'lines' => $document->rendered_lines,
            'lines_sha256' => $document->rendered_lines_sha256, 'pdf_sha256' => $document->pdf_sha256,
            'signer_name' => $name, 'signer_email' => $email, 'typed_name' => $typedName,
            'ip' => $ip, 'user_agent' => mb_substr($agent, 0, 512), 'user_id' => $userId, 'signed_at' => now(),
        ]);
    }

    public function countersign(SignableDocument $document, \App\Models\User $user, string $ip, string $agent): void
    {
        if (! $user->isAdmin() || ! config('signing.enabled')) {
            throw new RuntimeException('signing_countersign_forbidden');
        }
        $countersigned = DB::transaction(function () use ($document, $user, $ip, $agent): SignableDocument {
            $document = SignableDocument::query()->lockForUpdate()->findOrFail($document->id);
            if ($document->kind !== 'agreement' || $document->status !== 'signed' || ! $document->requires_countersign) {
                throw new RuntimeException('signing_countersign_unavailable');
            }
            $this->bytes($document);
            $this->snapshot($document, 'msp', $user->name, $user->email, $user->name, $ip, $agent, $user->id);
            $document->update(['status' => 'countersigned']);

            return $document;
        });
        $this->applyBilling($countersigned, $user->id);
    }

    public function void(SignableDocument $document): void
    {
        if (! config('signing.enabled')) {
            throw new RuntimeException('signing_disabled');
        }
        DB::transaction(function () use ($document): void {
            $document = SignableDocument::query()->lockForUpdate()->findOrFail($document->id);
            if (! $document->isVoidable()) {
                throw new RuntimeException('signing_void_unavailable');
            }
            $document->update(['status' => 'void', 'voided_at' => now(), 'token_hash' => null, 'token_expires_at' => null]);
        });
    }

    /** The product's volume rate card as a line freezes it, or null where billing would not read it for that line. */
    public static function volumeCard(?array $bands, ?QuantityType $basis, ?Sku $sku): ?array
    {
        if (TieredPricing::normalize($bands ?? []) !== [] || ! PricingModelOverride::volumeRateCardApplies($basis, $sku)) {
            return null;
        }

        return $sku->backupStorageTiers->map(fn ($tier) => [
            'up_to_gb' => $tier->up_to_gb, 'unit_price' => $tier->unit_price,
        ])->all();
    }

    private function renderedLine(\App\Models\ContractLine $line): array
    {
        $attributes = $line->attributesToArray();
        $sku = $line->sku_id ? Sku::find($line->sku_id) : null;
        $card = self::volumeCard($line->pricing_tiers, $line->quantity_type, $sku);
        if ($card !== null) {
            $attributes['sku_volume_tiers'] = $card;
        }

        return $attributes;
    }

    public function generate(Contract $contract, AgreementTemplate $template, array $recipient): SignableDocument
    {
        if (! config('signing.enabled')) {
            throw new RuntimeException('signing_disabled');
        }
        $path = null;
        try {
            return DB::transaction(function () use ($contract, $template, $recipient, &$path) {
                $contract = Contract::query()->lockForUpdate()->findOrFail($contract->id);
                $template = AgreementTemplate::query()->lockForUpdate()->findOrFail($template->id);
                if (! in_array($template->signing_steps, [1, 2], true)) {
                    throw new RuntimeException('signing_multistep_unsupported');
                }
                if (! $template->is_active || ! in_array($template->kind, ['agreement', 'proposal'], true) || $template->contract_type !== $contract->type->value) {
                    throw new RuntimeException('signing_template_unavailable');
                }
                $linesVersion = $contract->lines()->max('version');
                $lines = $contract->lines()->where('version', $linesVersion)->orderBy('sort_order')->orderBy('id')->get();
                $acceptance = null;
                if ($template->kind === 'agreement' && $template->signing_steps === 2) {
                    $proposal = SignableDocument::where('contract_id', $contract->id)->where('kind', 'proposal')->orderByDesc('version')->lockForUpdate()->first();
                    if (! $proposal || $proposal->status !== 'accepted') {
                        throw new RuntimeException('signing_acceptance_missing');
                    }
                    $acceptance = $proposal->snapshots()->where('role', 'acceptance')->first();
                    if (! $acceptance || ! hash_equals($acceptance->lines_sha256, hash('sha256', $acceptance->getRawOriginal('lines')))
                        || ! is_string($proposal->rendered_lines_sha256) || ! hash_equals($proposal->rendered_lines_sha256, $acceptance->lines_sha256)) {
                        \Illuminate\Support\Facades\Log::warning('signing_acceptance_integrity', ['exception_class' => RuntimeException::class]);
                        throw new RuntimeException('signing_acceptance_integrity');
                    }
                    $diff = (new AcceptanceDiff)->compare($acceptance->lines, $lines->map(fn ($line) => $this->renderedLine($line))->all());
                    if ($diff !== []) {
                        throw new SigningAcceptanceStale($diff, $proposal, $acceptance);
                    }
                    $linesVersion = $proposal->lines_version;
                }
                if ($lines->isEmpty()) {
                    throw new RuntimeException('signing_lines_missing');
                }
                $renderedLines = $acceptance ? $acceptance->lines : $lines->map(fn ($line) => $this->renderedLine($line))->all();
                $lines = $renderedLines;
                $json = json_encode($lines, JSON_THROW_ON_ERROR);
                $version = 1 + (int) SignableDocument::where('contract_id', $contract->id)->where('kind', $template->kind)->max('version');
                $document = new SignableDocument([
                    'contract_id' => $contract->id, 'agreement_template_id' => $template->id,
                    'kind' => $template->kind, 'version' => $version, 'lines_version' => $linesVersion,
                    'accepted_snapshot_id' => $acceptance?->id,
                    'status' => 'draft', 'rendered_lines' => $lines,
                    'rendered_lines_sha256' => $acceptance ? $acceptance->lines_sha256 : hash('sha256', $json),
                    'requires_countersign' => $template->requires_countersign,
                    'recipient_name' => $recipient['name'], 'recipient_email' => $recipient['email'],
                    'created_by' => auth()->id(),
                ]);
                $merged = $this->merge->merge($template->body, [
                    'client.name' => $contract->client->name, 'contract.name' => $contract->name,
                    'contract.type' => $contract->type->value, 'today' => now()->toAppTz()->toDateString(),
                    'signer.name' => $recipient['name'],
                ], $document);
                if ($merged['unknown_tokens'] !== []) {
                    throw new RuntimeException('signing_unknown_merge_token');
                }
                if (! $merged['lines_table']) {
                    throw new RuntimeException('signing_lines_table_missing');
                }
                $this->storeWithPdf($document, $merged['html'], $path);
                SignableDocument::where('contract_id', $contract->id)->where('kind', $template->kind)
                    ->where('id', '!=', $document->id)->lockForUpdate()->get()
                    ->filter(fn (SignableDocument $previous) => $previous->isVoidable())
                    ->each(fn (SignableDocument $previous) => $previous->update(['status' => 'void', 'voided_at' => now(), 'token_hash' => null, 'token_expires_at' => null]));

                return $document;
            });
        } catch (Throwable $error) {
            if ($path !== null) {
                Storage::disk('local')->delete($path);
            }
            throw $error;
        }
    }

    /** Writes the PDF, then the row. $path is set before the write, so the caller can delete the file on any failure. */
    private function storeWithPdf(SignableDocument $document, string $html, ?string &$path): void
    {
        $bytes = $this->renderer->render($html);
        $document->pdf_sha256 = hash('sha256', $bytes);
        $path = 'signing/'.Str::uuid().'-v'.$document->version.'.pdf';
        $document->pdf_path = $path;
        if (! Storage::disk('local')->put($path, $bytes)) {
            throw new RuntimeException('signing_pdf_write_failed');
        }
        $document->save();
    }

    /**
     * A draft change order: what the newest contract lines change on the last
     * final document of the contract's chain (the agreement, or the last final
     * change order on it). It refuses while another change order is open. It
     * stores the full resulting lines; the PDF shows only the changes. Nothing is
     * stored on any refusal.
     *
     * Like generate(), this checks signing.enabled and leaves the admin check to
     * the caller. Nothing calls it yet; a route to it must sit behind the admin
     * middleware, as signing.generate does.
     *
     * @throws ChangeOrderRefused
     */
    public function generateChangeOrder(Contract $contract, array $recipient): SignableDocument
    {
        if (! config('signing.enabled')) {
            throw new RuntimeException('signing_disabled');
        }
        $path = null;
        try {
            return DB::transaction(function () use ($contract, $recipient, &$path) {
                $contract = Contract::query()->lockForUpdate()->findOrFail($contract->id);
                [$agreement, $parent] = $this->changeOrderChain($contract);
                $raw = $parent->getRawOriginal('rendered_lines');
                if (! is_string($raw) || ! is_string($parent->rendered_lines_sha256) || ! hash_equals($parent->rendered_lines_sha256, hash('sha256', $raw))) {
                    throw new ChangeOrderRefused('change_order_parent_hash_mismatch', 'The stored lines of the signed document do not match their recorded hash, so they cannot be used as the starting point.');
                }
                $signedAt = $agreement->snapshots()->where('role', 'client')->first()?->signed_at;
                if ($signedAt === null) {
                    throw new ChangeOrderRefused('change_order_signature_missing', 'The agreement has no record of the client signing it, so its date cannot be shown. A change order cannot be made for this contract until that record is repaired.');
                }
                $linesVersion = $contract->lines()->max('version');
                $lines = $contract->lines()->where('version', $linesVersion)->orderBy('sort_order')->orderBy('id')->get();
                if ($lines->isEmpty()) {
                    throw new ChangeOrderRefused('signing_lines_missing', 'The contract has no lines to show.');
                }
                // Compare and hash the lines as they will be read back, not as the models hold them now.
                $renderedLines = json_decode(json_encode($lines->map(fn ($line) => $this->renderedLine($line))->all(), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
                $diff = $this->changes->compare($parent->rendered_lines, $renderedLines);
                $this->changes->assertRebuilds($parent->rendered_lines, $diff, $renderedLines);
                if ($diff['lines'] === []) {
                    throw new ChangeOrderRefused('change_order_no_changes', 'The contract lines are the same as the signed lines, so there is nothing to change.');
                }
                $document = new SignableDocument([
                    'contract_id' => $contract->id, 'agreement_template_id' => $agreement->agreement_template_id,
                    'kind' => 'change_order', 'parent_document_id' => $parent->id, 'lines_version' => $linesVersion,
                    'version' => 1 + (int) SignableDocument::where('contract_id', $contract->id)->where('kind', 'change_order')->max('version'),
                    'status' => 'draft', 'rendered_lines' => $renderedLines,
                    'rendered_lines_sha256' => hash('sha256', json_encode($renderedLines, JSON_THROW_ON_ERROR)),
                    'requires_countersign' => AgreementTemplate::query()->findOrFail($agreement->agreement_template_id)->requires_countersign,
                    'recipient_name' => $recipient['name'], 'recipient_email' => $recipient['email'],
                    'created_by' => auth()->id(),
                ]);
                $this->storeWithPdf($document, view('signing.change-order-pdf', [
                    'number' => $document->version, 'agreementVersion' => $agreement->version,
                    'agreementDate' => $signedAt->toAppTz()->format('M j, Y'), 'rows' => $this->changes->table($diff),
                ])->render(), $path);

                return $document;
            });
        } catch (Throwable $error) {
            if ($path !== null) {
                Storage::disk('local')->delete($path);
            }
            throw $error;
        }
    }

    /**
     * The contract's one final agreement and the last final document of its
     * chain: the agreement, or the change order at the end of a single line.
     *
     * @return array{0: SignableDocument, 1: SignableDocument}
     */
    private function changeOrderChain(Contract $contract): array
    {
        $chain = ChangeOrderChain::locked($contract->id);
        $finals = $chain->finals();
        if ($chain->hasOpen()) {
            throw new ChangeOrderRefused('change_order_open', 'Another change order is still open. Void it first.');
        }

        return [$finals[0], $finals[count($finals) - 1]];
    }
}
