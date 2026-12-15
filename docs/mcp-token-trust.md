# Staff MCP token trust controls

Staff tokens are not bound to a client. Their grants restrict tools and execution modes, not a tenant list. Tool-specific ownership checks, required identifiers and confirmation still apply.

## Retired explicit-client setting

`require_explicit_client_scope` is retired. Its database column and historical migration remain for non-destructive upgrade/rollback, but runtime authentication, settings and UI do not read or write it. Existing true/false values have identical behavior. New rows use the unchanged database default; it is not an active security default.

Compatibility:
- Settings requests containing the retired key ignore it, return the ordinary success response, and leave stored legacy values untouched. It is not mass assignable.
- PHP `McpConfig::rotateStaffToken(..., requireExplicitClientScope: ...)` and the `McpStaffToken` constructor retain that argument in its original position as an ignored compatibility parameter. Named and positional callers keep working. The DTO no longer exposes a property of that name; consumers must not inspect it as an authorization signal.
- `add_ticket_note` still requires a valid client ID because its executor needs client context. `propose_close` and `send_reply` derive context from the ticket when the client argument is absent. For all three, a supplied malformed client ID is refused and a valid supplied ID must match the ticket. Held actions stay held. Other tools retain their existing identifier/ownership rules.

This supersedes historical design notes describing the flag as active; it does not implement per-client token binding.

## Attribution, grants and lifecycle

The Trust & scope list links to Tools for grants and modes and to the existing lifecycle controls. Only active tokens authenticate; draft, paused and revoked credentials cannot call tools. Staged-only grants do not authorize immediate execution. An immediate grant is not a bypass of confirmation or tool-specific restrictions.

`ai_actor` selects strict configured-AI-user attribution for `add_ticket_note`, `wiki_add_fact`, `wiki_create_page` and `wiki_update_page`. With it off, those calls use the service-account resolver (including its first-user fallback). The assistant note executor still marks notes AI-authored in either case. This switch does not govern replies or every action and does not grant any tool.

Tests pair rendered copy with actual requests, legacy-value matrices, the exact attribution cohort, inactive credential rejection and staged downgrade. No production setting/grant changes are required to retire the flag.

## Large wiki pages: size cap, append mode and readback

These notes cover `wiki_create_page` and `wiki_update_page`. Grants are unchanged: a token that holds `wiki_update_page` can use both modes, and append mode is not a separate tool.

- **Cap.** A stored page body is capped at 200000 bytes, and one call's `body_md` is capped at the same figure. The PSA accepts bodies up to that size. A 41 KB body is inside every server-side limit in front of the app. If a client fails to send a body far below the cap, the limit is on the client's side, not the PSA's. This is inferred: the client was not read.
- **Append mode.** `wiki_update_page` with `mode: "append"` adds `body_md` verbatim to the end of the stored body. No separator is added, so the caller sends any leading newline. This is the supported way to write a large page in bounded calls: one `wiki_create_page`, then appends. Each append reads the page, joins, redacts, checks the cap and writes in one transaction with the page row locked. The write also only goes through if the stored body is still exactly the one the append read, so two concurrent appends do not lose one: if another write lands in between, the append is refused with a message saying the page changed during the call and should be retried. A refused or failed append writes nothing, and its message says the page was not changed. An append that would take the stored body past 200000 bytes is refused. The cap is measured after redaction and the AI-draft marker. `mode` defaults to `replace`, which behaves as before. Any other value is refused. For an append call only, the app does not apply its usual leading and trailing whitespace trim to string inputs; the tool still trims the slug, title and change summary.
- **Redaction.** In append mode the credential redactor runs on the whole joined body, so a credential split across two calls is still caught. Redaction can therefore change text stored before the call, for example text saved through the web editor, which does not redact. When that happens the response gives a separate count (`stored_text_redactions`) and a sentence saying so. When a call redacts anything, `redactions` gives the count of new `[REDACTED:credential]` replacements across title, body and change summary, and `warning` gives a sentence. The redacted text is never returned. When nothing was redacted, these keys are absent.
- **Readback.** Both modes, and `wiki_create_page`, return `body_sha256` and `body_bytes`. These describe the body as stored, read back from the database after the write. They are taken after redaction and after the AI-draft marker is added. A caller comparing them with its own copy of the text it sent will see a mismatch whenever anything was redacted or the marker was added. That mismatch does not mean the write failed.
- **User-agent refusals.** The app does not check the request's user-agent. The hosting edge refuses some HTTP clients' default user-agents with a 403 before the request reaches the app. A client that gets a 403 with no JSON-RPC body should send an explicit user-agent.
