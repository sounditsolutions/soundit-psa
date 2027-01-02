@if(config('signing.enabled') && auth()->user()->isAdmin())
<section class="card mb-3">
    <div class="card-header">Signing</div>
    <div class="card-body">
        @if(session('signing_error'))
            <div class="alert alert-danger" role="alert">{{ session('signing_error') }}</div>
        @endif
        <p>Billing changes are applied at signing only when signing is enabled and the agreement's template is set to apply billing on sign. An administrator sets that; there is no screen for it yet.</p>
        <form method="post" action="{{ route('signing.generate', $contract) }}">
            @csrf
            <label>Template <select name="template_id" required>
                @foreach(\App\Models\AgreementTemplate::where('is_active', true)->where('contract_type', $contract->type->value)->get() as $template)
                    <option value="{{ $template->id }}">{{ ucfirst($template->kind) }} · {{ $template->name }}{{ $template->kind === 'agreement' && $template->signing_steps === 2 ? ' (two-step)' : '' }}</option>
                @endforeach
            </select></label>
            <label>Recipient name <input name="recipient_name" required maxlength="255"></label>
            @error('recipient_name')<div class="text-danger" role="alert">{{ $message }}</div>@enderror
            <label>Recipient email <input name="recipient_email" type="email" required maxlength="255"></label>
            @error('recipient_email')<div class="text-danger" role="alert">{{ $message }}</div>@enderror
            <button class="btn btn-outline-primary">Generate</button>
        </form>
        <table class="table"><thead><tr><th>Kind</th><th>Version</th><th>Status</th><th>Actions</th></tr></thead><tbody>
        @foreach(\App\Models\SignableDocument::where('contract_id', $contract->id)->orderBy('kind')->orderByDesc('version')->get() as $document)
            <tr><td>{{ ucfirst($document->kind) }}</td><td>{{ $document->version }}
                @if($document->accepted_snapshot_id)
                    @php($acceptedSnapshot = \App\Models\SigningSnapshot::find($document->accepted_snapshot_id))
                    <small class="d-block">From proposal v{{ \App\Models\SignableDocument::find($acceptedSnapshot->signable_document_id)->version }}</small>
                @endif
            </td><td>{{ $document->status }}
                @if(\App\Services\Signing\SigningService::mailUnconfirmed($document))
                    <small class="d-block text-danger">email not confirmed: ask the client, or void this and generate a new one</small>
                @endif
                @if($document->isFinal() && ($billingRefusal = \App\Services\Signing\BillingApplyOnSign::refusalFor($document)) !== null)
                    <small class="d-block text-danger">signed, billing not applied: {{ $billingRefusal }}</small>
                    @if(($billingHelp = \App\Services\Signing\BillingApplyOnSign::refusalHelpFor($document)) !== null)
                        <small class="d-block text-danger">{{ $billingHelp }}</small>
                    @endif
                @elseif(\App\Services\Signing\BillingApplyOnSign::resultMissing($document))
                    <small class="d-block text-danger">Signed. No billing result was recorded. Check the recurring profile against this document. An administrator can run signing:apply-billing for this document. The first run writes nothing: it lists the changes it would make, or gives the reason billing cannot be applied.</small>
                @endif
                @if($document->kind === 'change_order' && ($leftAlone = \App\Services\Signing\BillingApplyOnSign::leftAloneFor($document)) !== null)
                    <small class="d-block">{{ $leftAlone }}</small>
                @endif
                @if(($billingUndone = \App\Services\Signing\BillingApplyOnSign::undoneFor($document)) !== null)
                    <small class="d-block">{{ $billingUndone }}</small>
                @endif
            </td><td>
                @if($document->isFinal())
                    <a href="{{ route('signing.download', [$contract, $document]) }}">{{ $document->kind === 'proposal' ? 'Download accepted proposal' : 'Download signed PDF' }}</a>
                @endif
                @foreach(['send' => $document->status === 'draft', 'countersign' => $document->kind === 'agreement' && $document->status === 'signed' && $document->requires_countersign, 'void' => $document->isVoidable()] as $action => $available)
                    @if($available)
                        <form class="d-inline" method="post" action="{{ route('signing.action', [$contract, $document, $action]) }}">@csrf<button class="btn btn-outline-primary">{{ ucfirst($action) }}</button></form>
                    @endif
                @endforeach
            </td></tr>
        @endforeach
        </tbody></table>
    </div>
</section>
@endif
