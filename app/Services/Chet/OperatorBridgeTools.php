<?php

namespace App\Services\Chet;

/**
 * MCP tool definitions for the operator Teams bridge. These are wired only at the
 * staff MCP boundary so they do not leak into the in-app assistant or native Teams
 * teammate tool surfaces.
 */
class OperatorBridgeTools
{
    /** @return array<int, string> */
    public static function names(): array
    {
        return array_column(self::definitions(), 'name');
    }

    public static function handles(string $name): bool
    {
        return in_array($name, self::names(), true);
    }

    /** @return array<int, array<string, mixed>> */
    public static function definitions(): array
    {
        return [
            [
                'name' => 'find_staff',
                'description' => 'Search staff Users (the MSP technicians/operators, not client contacts) by name or email substring. Returns id, name, email, microsoft_id (the Entra object id), and is_active.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'Name or email fragment.'],
                        'limit' => ['type' => 'integer', 'description' => 'Max results (default 10, max 25).'],
                    ],
                    'required' => ['query'],
                ],
            ],
            [
                'name' => 'get_staff',
                'description' => 'Fetch one staff User by id. Returns id, name, email, microsoft_id (the Entra object id), and is_active, or an error if no such user exists.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'integer', 'description' => 'The staff User id.'],
                    ],
                    'required' => ['id'],
                ],
            ],
            [
                'name' => 'post_to_operator',
                'description' => 'URGENT/ESCALATION channel only: for ordinary conversation, answers and updates use teams_post_message instead (markdown kept, no email, no prefix, no @mention unless asked). post_to_operator labels each post with its category (except reply), @mentions the category recipient when the Teams bot can look them up, and also EMAILS them. Post a message to the operator Teams chat. The recipient is resolved server-side from category; callers cannot direct delivery. No output scan runs on the posted text. The message is trimmed, one or more trailing sign-off lines in the name this token posts as are removed ("-- <name>" or "— <name>", any case, optionally ending in "." or "!"), and the text is Teams-escaped: < > [ ] ( ) * _ and backticks become spaces, runs of two or more spaces, tabs, line feeds, carriage returns, vertical tabs or form feeds become one space (a CRLF line break is two characters, so even a single one becomes a space, while a single LF line break is kept), and spaces, tabs, line feeds, carriage returns, vertical tabs and NUL characters at the ends are removed. Removal begins at a line break that is followed, after any further whitespace or blank lines, by a sign-off, and from there the trailing sign-offs are removed; then any spaces, tabs, line feeds, carriage returns, vertical tabs or NUL characters left at the end are removed too. Here a line break is a line feed, a carriage return, a CRLF pair, a vertical tab, a form feed, a next-line character (U+0085) or a Unicode line or paragraph separator. A sign-off with no line break before it, or on the same line as message text before it, is kept, so a message that is only one sign-off keeps it, as does one preceded only by characters the trim removes. The trim does not remove a form feed, a next-line character or a Unicode line or paragraph separator, so a message that begins with one of those and otherwise holds only whitespace and at least one sign-off is left empty. The server then adds the category prefix (none for reply), any ticket context, any @mention and, on a long post, chunk headers, and builds the email subject and the webhook card title and summary itself (posting name, category and any ticket number). Apart from those steps it is posted as written. A non-error result returns {posted, remote_message_id, scan_status, text_withheld, text_truncated, text_total_chars, scan_classes}. posted reports aggregate bot/webhook transport acceptance, not delivery of the original body or human reading; email delivery is not reflected in posted, and remote_message_id is currently null. scan_status is a fixed value, assessed, kept for the receipt shape; no scan runs on the posted text. text_withheld is always false: the body is never replaced by a placeholder. text_truncated indicates a sanitizer prefix cut, not transport chunking; it is currently false for this tool, which does not cap the sanitizer input. text_total_chars counts sanitizer-input characters after existing whitespace trim and trailing persona-signature removal, before escaping; it excludes server-added category, ticket context, mentions and chunk headers. scan_classes is always empty.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'category' => [
                            'type' => 'string',
                            'enum' => ['escalation', 'steer_request', 'daily_report', 'reply'],
                            'description' => 'escalation | steer_request | daily_report | reply',
                        ],
                        'message' => ['type' => 'string', 'description' => 'The message body.'],
                        'ticket_id' => ['type' => 'integer', 'description' => 'Optional PSA ticket id for server-derived context.'],
                    ],
                    'required' => ['category', 'message'],
                ],
            ],
            [
                'name' => 'teams_post_message',
                'description' => 'Post an ordinary conversational message to an allowed Teams chat, as a teammate. Markdown is kept, apart from the neutralization described below: lists, emphasis, code, blank lines and [text](https://...) links render. No email is sent, no category prefix is added, and nobody is @mentioned unless mention is true. chat_or_channel must name an allowed target: "operator" (the operator chat post_to_operator uses) or, for the shared bridge token only, "escalation" (the Day to Day chat); its exact configured conversation id is accepted too. Any other value is refused. No output scan runs: text_withheld is always false, scan_classes is always empty and scan_status is the fixed value assessed, kept for the receipt shape. The body is trimmed at both ends, one or more trailing sign-off lines in the name this token posts as are removed ("-- <name>" or "— <name>", any case, optionally ending in "." or "!"), and the neutralization below is applied. Removal begins at a line break that is followed, after any further whitespace or blank lines, by a sign-off, and from there the trailing sign-offs are removed; then any spaces, tabs, line feeds, carriage returns, vertical tabs or NUL characters left at the end are removed too. Here a line break is a line feed, a carriage return, a CRLF pair, a vertical tab, a form feed, a next-line character (U+0085) or a Unicode line or paragraph separator. A sign-off with no line break before it, or on the same line as body text before it, is kept, so a body that is only one sign-off keeps it, as does one preceded only by characters the trim removes. The trim does not remove a form feed, a next-line character or a Unicode line or paragraph separator, so a body that begins with one of those and otherwise holds only whitespace and at least one sign-off is left empty. Apart from those steps, the ticket reference line (see ticket_id below) and the "<at>name</at> " prefix the server puts in front when mention is true and the operator can be looked up, it is posted as written. Neutralization swaps or drops single characters and never deletes the rest of your text. It applies everywhere in the body, including inside code and in prose that only looks like the syntax. A "<" followed by a letter, "/", "!" or "?" (tags, <at>, autolinks) becomes a fullwidth "＜". Every "!" directly before a "[" is dropped (a run of them all at once, counted as one image), so no markdown image renders. Unless "](" or "]:" is followed by an http(s) URL, that "(" or ":" becomes its fullwidth form, so link syntax cannot point at a non-http(s) target. markdown_neutralized counts each change. ticket_id appends a server-built reference line (ticket number, client and subject, escaped). Bodies over 12000 characters are refused; split them yourself. Returns {posted, remote_message_id, target, mentioned, markdown_neutralized, scan_status, text_withheld, text_truncated, text_total_chars, scan_classes}. For a genuine escalation that needs the operator\'s urgent attention by email too, use post_to_operator.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'chat_or_channel' => ['type' => 'string', 'description' => 'Allowed target: "operator", "escalation" (shared bridge token only), or that target\'s exact conversation id.'],
                        'body' => ['type' => 'string', 'description' => 'The message, in Teams markdown. Sent as written apart from the steps described above.'],
                        'ticket_id' => ['type' => 'integer', 'description' => 'Optional PSA ticket id; appends a server-built reference line.'],
                        'mention' => ['type' => 'boolean', 'description' => 'true to @mention the operator (escalation judgment user). Default false.'],
                    ],
                    'required' => ['chat_or_channel', 'body'],
                ],
            ],
            [
                'name' => 'poll_operator_messages',
                'description' => 'Drain inbound operator messages for the operator Teams chat, scoped to the calling token\'s own persona lane (or the legacy lane for an unlabeled/legacy token) — never another persona\'s messages. Pass cursor equal to the highest message id whose processing was confirmed; the server acks rows up to that cursor and returns the next still-undelivered batch plus next_cursor. A batch holds at most 50 messages, and fewer when reading them takes more than about 5 seconds; the rest comes with a later poll, once next_cursor has been passed. The text returned here is the only form available to you. A message stored while its sender was on the operator allowlist, from the as-typed change onward, is stored as typed and, while the sender stays on the allowlist, returned as typed with nothing redacted, so a password or key the operator typed appears in text. Rows stored before that change, or stored while the sender was not on the allowlist, stay credential-redacted: nothing is backfilled, so a [REDACTED:credential] marker in such a row is redaction, not what the operator typed. If the sender is later removed from the allowlist, their rows are credential-redacted again at poll, but the row is cut to 6,000 characters before redaction, so a credential across the cut can surface as a short fragment. A message from any other sender is credential-redacted. text_redacted true means redaction changed the text at ingest or during this poll; false means both passes recorded no redaction; null means ingest redaction was unrecorded and this poll made no replacement. It is independent of withholding and truncation. text_withheld true means the safety pipeline withheld the body, at ingest or at this poll; a row withheld at ingest stays withheld, whatever the sender\'s allowlist status now. For a message returned as typed, the poll-time withhold is an injection-pattern or marker match or a scan error. text is a placeholder, not a prefix, and there is nothing of the original to recover. text_truncated true means text is an incomplete prefix and text_total_chars is the original character count; null means completeness is unrecorded (a legacy row) and text_total_chars is null. Do not go after a withheld or capped body through another tool — say what you have and ask the operator to resend the part you need. attachments lists images and files the operator sent ([{attachment_id, kind, filename, mime_type, size_bytes}], also marked "[image N]" / "[file N]" ahead of the text; filename is the sender\'s text and comes inside an untrusted fence; null means the row predates attachment capture). To see an image from a message that was not withheld, call get_teams_message_attachment with chat_id = graph_chat_id, message_id = graph_message_id and the attachment_id. A withheld message\'s attachments are not offered: when text_withheld is true, attachments, graph_chat_id and graph_message_id are null, no marker is shown, and attachments_withheld only says whether the message had any (null = unknown). Do not try to fetch them through any tool; ask the operator to resend what you need.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'cursor' => ['type' => 'string', 'description' => 'Last confirmed message id. Omit or leave empty to re-pull the current undelivered batch.'],
                    ],
                    'required' => [],
                ],
            ],
            [
                'name' => 'poll_signals',
                'description' => 'Poll reference-only Alerts Hub signal inbox rows for this scoped token. Each row is a DELIVERY, not an event: the same event can appear more than once (one row per matching route, escalation step or destination carrying this token\'s label), each with its own inbox_id. event_id identifies the occurrence: dedupe on event_id, never on entity id (two separate events on one entity have different event_ids). Pass cursor equal to the highest inbox_id confirmed processed to ack rows up to that cursor; limit defaults to 20 and caps at 50.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'cursor' => ['type' => 'integer', 'description' => 'Highest previously processed signal inbox_id to ack before returning the next batch.'],
                        'limit' => ['type' => 'integer', 'description' => 'Max rows to return (default 20, max 50).'],
                    ],
                    'required' => [],
                ],
            ],
        ];
    }
}
