<?php

namespace App\Support;

/**
 * What is known about a client reply send (EmailService::sendTicketReplyNote) after it
 * returns or throws (card lA3Go3Sb, r2 diff:6). Only two things prove that nothing went:
 * the null return (no mailbox, or no address to send to) and a refusal raised before the
 * Graph call (ContactIntakeContainedException). Any other throw can come from the Graph
 * call itself or from recording the send after Graph accepted it, so the email may have
 * gone. The required status is applied only on Sent.
 */
enum ClientSendOutcome
{
    /** Graph accepted it, it is recorded, and the note carries the email. */
    case Sent;

    /** Nothing went: the null return, or a refusal before the Graph call. */
    case NotSent;

    /** It may have gone: a throw from the Graph call or from recording it afterwards. */
    case Unconfirmed;

    /** Graph accepted it and the Email row exists, but linking it to the note failed. */
    case SentNotRecorded;

    /**
     * Send the reply and classify the result. $onFailure receives any throw (for the
     * caller's own log line).
     *
     * @param  \Closure(): ?\App\Models\Email  $send
     * @param  \Closure(\App\Models\Email): void  $record
     * @param  \Closure(\Throwable, self): void  $onFailure
     * @return array{0: self, 1: ?\App\Models\Email}
     */
    public static function attempt(\Closure $send, \Closure $record, \Closure $onFailure): array
    {
        try {
            $email = $send();
        } catch (\App\Services\ContactIntakeContainedException $e) {
            $onFailure($e, self::NotSent);

            return [self::NotSent, null];
        } catch (\Throwable $e) {
            $onFailure($e, self::Unconfirmed);

            return [self::Unconfirmed, null];
        }

        if ($email === null) {
            return [self::NotSent, null];
        }

        try {
            $record($email);
        } catch (\Throwable $e) {
            $onFailure($e, self::SentNotRecorded);

            return [self::SentNotRecorded, $email];
        }

        return [self::Sent, $email];
    }

    /** email_sent in a tool result: true, false, or null when it could not be confirmed. */
    public function emailSent(): ?bool
    {
        return match ($this) {
            self::Sent, self::SentNotRecorded => true,
            self::NotSent => false,
            self::Unconfirmed => null,
        };
    }

    /**
     * The plain-words account of the send, when it is not a clean Sent. $current is the
     * status the ticket has now; $status is the one the caller asked for.
     */
    public function faultSentence(string $current, string $status): string
    {
        return match ($this) {
            self::Sent => '',
            self::NotSent => "The email was NOT sent: nothing went (no mailbox is configured, there was no address to send to, or outbound mail is withheld for this ticket). The reply note was kept on the ticket. The status was NOT changed (still {$current}); {$status} is applied only after a successful send.",
            self::Unconfirmed => "The email may have gone: the send could not be confirmed; check the ticket before sending again. The reply note was kept on the ticket. The status was NOT changed (still {$current}); {$status} is applied only after a confirmed send.",
            self::SentNotRecorded => "The email was sent, but linking it to the reply note failed. Do not send it again. The status was NOT changed (still {$current}); set it on the ticket if {$status} is still right.",
        };
    }
}
