<?php

namespace Tests\Feature\Email;

use App\Services\Email\RecipientCandidates;
use App\Services\Email\ResolvedRecipients;
use Tests\TestCase;

class EmailRecipientResolverTest extends TestCase
{
    use \Illuminate\Foundation\Testing\RefreshDatabase;

    public function test_candidates_value_object_exposes_union_and_lookups(): void
    {
        $c = new RecipientCandidates(
            contactEmail: 'contact@acme.test',
            contactName: 'Contact Person',
            clientContacts: [['person_id' => 7, 'email' => 'other@acme.test', 'name' => 'Other']],
            threadParticipants: [['email' => 'sender@vendor.test', 'name' => 'Vendor']],
            ourAddresses: ['support@msp.test'],
        );

        $this->assertEqualsCanonicalizing(
            ['contact@acme.test', 'other@acme.test', 'sender@vendor.test'],
            $c->allEmails(),
        );
        $this->assertTrue($c->isThreadParticipant('SENDER@vendor.test'));
        $this->assertFalse($c->isThreadParticipant('contact@acme.test'));
        $this->assertSame('Other', $c->nameFor('other@acme.test'));
        $this->assertSame('other@acme.test', $c->personEmail(7));

        $r = new ResolvedRecipients('to@acme.test', 'To Name', ['cc1@acme.test', 'cc2@acme.test']);
        $this->assertSame('To 1, CC 2', $r->auditDescriptor());
    }

    private function seedThreadTicket(): \App\Models\Ticket
    {
        \App\Models\Setting::setValue('graph_mailbox', 'support@msp.test');
        $client = \App\Models\Client::factory()->create();
        $contact = \App\Models\Person::create([
            'client_id' => $client->id, 'person_type' => \App\Enums\PersonType::User,
            'first_name' => 'Ada', 'last_name' => 'Contact', 'email' => 'ada@acme.test', 'is_active' => true,
        ]);
        // A second, active client contact NOT on the thread (source b, off-thread).
        \App\Models\Person::create([
            'client_id' => $client->id, 'person_type' => \App\Enums\PersonType::User,
            'first_name' => 'Bob', 'last_name' => 'Boss', 'email' => 'bob@acme.test', 'is_active' => true,
        ]);
        $ticket = \App\Models\Ticket::factory()->for($client)->create([
            'contact_id' => $contact->id, 'status' => \App\Enums\TicketStatus::InProgress, 'closed_at' => null,
        ]);
        // Inbound: from Ada, To support (us) + Carl, CC Dana.
        \App\Models\Email::create([
            'graph_id' => 'g1', 'direction' => \App\Enums\EmailDirection::Inbound,
            'from_address' => 'ada@acme.test', 'from_name' => 'Ada',
            'to_recipients' => [['address' => 'support@msp.test', 'name' => 'Support'], ['address' => 'carl@acme.test', 'name' => 'Carl']],
            'cc_recipients' => [['address' => 'Dana@acme.test', 'name' => 'Dana']],
            'subject' => 'Help', 'body_preview' => 'hi', 'body_text' => 'hi', 'body_html' => '<p>hi</p>',
            'has_attachments' => false, 'importance' => 'normal', 'received_at' => now()->subMinutes(5),
            'is_read' => true, 'client_id' => $client->id, 'person_id' => $contact->id, 'ticket_id' => $ticket->id,
        ]);

        return $ticket->fresh('contact');
    }

    public function test_candidates_derive_thread_participants_excluding_our_mailbox(): void
    {
        $ticket = $this->seedThreadTicket();
        $c = app(\App\Services\Email\EmailRecipientResolver::class)->candidates($ticket);

        $this->assertSame('ada@acme.test', $c->contactEmail);
        // Thread participants = ada, carl, dana (lowercased); support@msp.test (us) excluded.
        $tp = array_map(fn ($p) => $p['email'], $c->threadParticipants);
        $this->assertEqualsCanonicalizing(['ada@acme.test', 'carl@acme.test', 'dana@acme.test'], $tp);
        $this->assertNotContains('support@msp.test', $tp);
        // Source b includes bob (off-thread client contact).
        $this->assertContains('bob@acme.test', array_map(fn ($p) => $p['email'], $c->clientContacts));
        $this->assertSame(['support@msp.test'], $c->ourAddresses);
    }

    public function test_reply_all_to_is_original_sender_cc_is_rest_minus_self(): void
    {
        $ticket = $this->seedThreadTicket();
        $r = app(\App\Services\Email\EmailRecipientResolver::class)->replyAll($ticket);

        $this->assertSame('ada@acme.test', $r['to']);            // original inbound sender
        $this->assertEqualsCanonicalizing(['carl@acme.test', 'dana@acme.test'], $r['cc']); // rest − To − self
        $this->assertNotContains('support@msp.test', $r['cc']);
    }

    public function test_resolve_defaults_to_contact_with_no_cc_when_nothing_supplied(): void
    {
        $ticket = $this->seedThreadTicket();
        $r = app(\App\Services\Email\EmailRecipientResolver::class)->resolve(
            $ticket, [], [], \App\Services\Email\RecipientContext::Direct, false, false,
        );
        $this->assertSame('ada@acme.test', $r->to);
        $this->assertSame([], $r->cc);
    }

    public function test_resolve_accepts_thread_participant_cc_on_direct_path(): void
    {
        $ticket = $this->seedThreadTicket();
        $r = app(\App\Services\Email\EmailRecipientResolver::class)->resolve(
            $ticket, [], ['carl@acme.test'], \App\Services\Email\RecipientContext::Direct, false, false,
        );
        $this->assertSame(['carl@acme.test'], $r->cc);
    }

    public function test_resolve_rejects_arbitrary_address_when_knob_off(): void
    {
        $ticket = $this->seedThreadTicket();
        $this->expectException(\App\Services\Email\RecipientValidationException::class);
        app(\App\Services\Email\EmailRecipientResolver::class)->resolve(
            $ticket, [], ['attacker@evil.test'], \App\Services\Email\RecipientContext::Staged, false, false,
        );
    }

    public function test_resolve_allows_arbitrary_address_when_knob_on_but_requires_valid_email(): void
    {
        $ticket = $this->seedThreadTicket();
        $resolver = app(\App\Services\Email\EmailRecipientResolver::class);
        $r = $resolver->resolve($ticket, [], ['outsider@partner.test'], \App\Services\Email\RecipientContext::Staged, true, false);
        $this->assertSame(['outsider@partner.test'], $r->cc);

        $this->expectException(\App\Services\Email\RecipientValidationException::class);
        $resolver->resolve($ticket, [], ['not-an-email'], \App\Services\Email\RecipientContext::Staged, true, false);
    }

    public function test_resolve_direct_refuses_offthread_client_contact_unless_knob_on(): void
    {
        $ticket = $this->seedThreadTicket();
        $resolver = app(\App\Services\Email\EmailRecipientResolver::class);
        // bob@acme.test is a client contact (source b) but NOT on the thread.
        try {
            $resolver->resolve($ticket, [], ['bob@acme.test'], \App\Services\Email\RecipientContext::Direct, false, false);
            $this->fail('expected refusal');
        } catch (\App\Services\Email\RecipientValidationException $e) {
            $this->assertStringContainsString('stage_email', $e->getMessage());
        }
        // Staged path allows it.
        $staged = $resolver->resolve($ticket, [], ['bob@acme.test'], \App\Services\Email\RecipientContext::Staged, false, false);
        $this->assertSame(['bob@acme.test'], $staged->cc);
        // Direct with the new-recipients knob on allows it.
        $direct = $resolver->resolve($ticket, [], ['bob@acme.test'], \App\Services\Email\RecipientContext::Direct, false, true);
        $this->assertSame(['bob@acme.test'], $direct->cc);
    }

    public function test_resolve_dedups_cc_against_to_and_our_mailbox_and_resolves_person_id(): void
    {
        $ticket = $this->seedThreadTicket();
        $bob = \App\Models\Person::where('email', 'bob@acme.test')->firstOrFail();
        $r = app(\App\Services\Email\EmailRecipientResolver::class)->resolve(
            $ticket,
            ['ada@acme.test'],
            ['ada@acme.test', 'support@msp.test', $bob->id],   // To dup, our mailbox, + person_id
            \App\Services\Email\RecipientContext::Staged, false, false,
        );
        $this->assertSame('ada@acme.test', $r->to);
        $this->assertSame(['bob@acme.test'], $r->cc); // ada (==To) and support (ours) dropped; person_id resolved
    }

    private function seedNoThreadTicket(): \App\Models\Ticket
    {
        \App\Models\Setting::setValue('graph_mailbox', 'support@msp.test');
        $client = \App\Models\Client::factory()->create();
        $contact = \App\Models\Person::create([
            'client_id' => $client->id, 'person_type' => \App\Enums\PersonType::User,
            'first_name' => 'Nora', 'last_name' => 'NoThread', 'email' => 'nora@acme.test', 'is_active' => true,
        ]);

        return \App\Models\Ticket::factory()->for($client)->create([
            'contact_id' => $contact->id, 'status' => \App\Enums\TicketStatus::InProgress, 'closed_at' => null,
        ])->fresh('contact');
    }

    public function test_resolve_direct_allows_the_ticket_contact_even_when_not_on_any_thread(): void
    {
        // M3: no inbound email, so the contact is NOT a thread participant. Naming the
        // ticket's own contact explicitly on the direct path must NOT be refused.
        $ticket = $this->seedNoThreadTicket();
        $r = app(\App\Services\Email\EmailRecipientResolver::class)->resolve(
            $ticket, ['nora@acme.test'], [], \App\Services\Email\RecipientContext::Direct, false, false,
        );
        $this->assertSame('nora@acme.test', $r->to);
    }

    public function test_resolve_direct_refuses_arbitrary_offthread_even_when_arbitrary_allowed(): void
    {
        // M4: allow_arbitrary=ON must not bypass the direct off-thread gate. An arbitrary
        // address is off-thread, so the direct path refuses it unless direct_new is ON.
        $ticket = $this->seedThreadTicket();
        $resolver = app(\App\Services\Email\EmailRecipientResolver::class);

        try {
            $resolver->resolve($ticket, [], ['outsider@partner.test'], \App\Services\Email\RecipientContext::Direct, true, false);
            $this->fail('expected off-thread refusal on the direct path');
        } catch (\App\Services\Email\RecipientValidationException $e) {
            $this->assertStringContainsString('stage_email', $e->getMessage());
        }
        // direct_new ON allows it; Staged allows it too.
        $direct = $resolver->resolve($ticket, [], ['outsider@partner.test'], \App\Services\Email\RecipientContext::Direct, true, true);
        $this->assertSame(['outsider@partner.test'], $direct->cc);
        $staged = $resolver->resolve($ticket, [], ['outsider@partner.test'], \App\Services\Email\RecipientContext::Staged, true, false);
        $this->assertSame(['outsider@partner.test'], $staged->cc);
    }

    public function test_resolve_rejects_non_scalar_recipient_ref_cleanly(): void
    {
        // M5: a nested/object element must raise a clean RecipientValidationException,
        // never a TypeError.
        $ticket = $this->seedThreadTicket();
        $this->expectException(\App\Services\Email\RecipientValidationException::class);
        app(\App\Services\Email\EmailRecipientResolver::class)->resolve(
            $ticket, [], [['address' => 'x@evil.test']], \App\Services\Email\RecipientContext::Staged, false, false,
        );
    }

    public function test_resolve_surfaces_custom_recipients_outside_known_sources(): void
    {
        // psa-w4e0: when arbitrary addresses are allowed, the resolved set names which
        // of them sit OUTSIDE sources a/b/c so approval readouts and audits can flag them.
        $ticket = $this->seedThreadTicket();
        $resolver = app(\App\Services\Email\EmailRecipientResolver::class);

        $r = $resolver->resolve(
            $ticket, ['outsider@partner.test'], ['carl@acme.test', 'second@partner.test'],
            \App\Services\Email\RecipientContext::Staged, true, false,
        );
        $this->assertSame('outsider@partner.test', $r->to);
        $this->assertEqualsCanonicalizing(['outsider@partner.test', 'second@partner.test'], $r->custom);
        $this->assertSame('To 1, CC 2, 2 outside known contacts', $r->auditDescriptor());

        // The same custom address in To and CC (any case) collapses to ONE entry —
        // the cc loop dedups against To before customs are computed.
        $dup = $resolver->resolve(
            $ticket, ['outsider@partner.test'], ['Outsider@Partner.test'],
            \App\Services\Email\RecipientContext::Staged, true, false,
        );
        $this->assertSame([], $dup->cc);
        $this->assertSame(['outsider@partner.test'], $dup->custom);

        // A known-sources-only resolution carries no customs; the descriptor is unchanged.
        $known = $resolver->resolve(
            $ticket, [], ['carl@acme.test'], \App\Services\Email\RecipientContext::Staged, false, false,
        );
        $this->assertSame([], $known->custom);
        $this->assertSame('To 1, CC 1', $known->auditDescriptor());
    }

    private function addAdditionalEmail(string $primary, string $additional, bool $active = true): \App\Models\Person
    {
        $person = \App\Models\Person::where('email', $primary)->firstOrFail();
        if (! $active) {
            $person->update(['is_active' => false]);
        }
        \App\Models\PersonEmail::create([
            'person_id' => $person->id, 'email' => $additional, 'is_primary' => false, 'label' => 'Work', 'source' => 'manual',
        ]);

        return $person;
    }

    public function test_staged_send_accepts_a_client_contacts_additional_email(): void
    {
        $ticket = $this->seedThreadTicket();
        $bob = $this->addAdditionalEmail('bob@acme.test', 'Bob.Other@Partner.test');
        $resolver = app(\App\Services\Email\EmailRecipientResolver::class);

        $c = $resolver->candidates($ticket);
        $this->assertContains('bob.other@partner.test', $c->allEmails());
        $this->assertSame('Bob Boss', $c->nameFor('bob.other@partner.test'));
        // A person id still resolves to the primary address.
        $this->assertSame('bob@acme.test', $c->personEmail($bob->id));
        // The additional address resolves to Bob's person id, listed once.
        $this->assertSame([$bob->id], $this->personIdsFor($c, 'bob.other@partner.test'));

        $r = $resolver->resolve(
            $ticket, ['bob.other@partner.test'], [], \App\Services\Email\RecipientContext::Staged, false, false,
        );
        $this->assertSame('bob.other@partner.test', $r->to);
        $this->assertSame('Bob Boss', $r->toName);
        $this->assertSame([], $r->custom);
    }

    public function test_additional_email_of_the_ticket_contact_is_allowed_in_cc(): void
    {
        $ticket = $this->seedThreadTicket();
        $this->addAdditionalEmail('ada@acme.test', 'ada.home@acme.test');

        $r = app(\App\Services\Email\EmailRecipientResolver::class)->resolve(
            $ticket, [], ['ada.home@acme.test'], \App\Services\Email\RecipientContext::Staged, false, false,
        );
        $this->assertSame('ada@acme.test', $r->to);
        $this->assertSame(['ada.home@acme.test'], $r->cc);
    }

    public function test_additional_email_of_an_inactive_contact_stays_refused(): void
    {
        $ticket = $this->seedThreadTicket();
        $bob = $this->addAdditionalEmail('bob@acme.test', 'bob.other@partner.test', active: false);
        $resolver = app(\App\Services\Email\EmailRecipientResolver::class);

        $this->assertRefused(
            fn () => $resolver->resolve($ticket, ['bob.other@partner.test'], [], \App\Services\Email\RecipientContext::Staged, false, false),
            'is not a known contact or thread participant',
        );
        $this->assertRefused(
            fn () => $resolver->resolve($ticket, [$bob->id], [], \App\Services\Email\RecipientContext::Staged, false, false),
            'is not a contact of this client',
        );
    }

    public function test_additional_email_off_thread_still_needs_review_on_direct_path(): void
    {
        $ticket = $this->seedThreadTicket();
        $this->addAdditionalEmail('bob@acme.test', 'bob.other@partner.test');

        // Holds only while direct_new is off; see the test below for direct_new on.
        $this->assertRefused(
            fn () => app(\App\Services\Email\EmailRecipientResolver::class)->resolve(
                $ticket, ['bob.other@partner.test'], [], \App\Services\Email\RecipientContext::Direct, false, false,
            ),
            'is not already on this email thread. Adding a new recipient needs review',
        );
    }

    public function test_shared_primary_still_resolves_each_person_id_to_the_primary(): void
    {
        // people.email is not unique: two active contacts of one client may share a
        // primary. Each person id must still resolve to that primary.
        $ticket = $this->seedThreadTicket();
        $first = $this->addPerson($ticket, 'Fay', 'shared@acme.test');
        $second = $this->addPerson($ticket, 'Gus', 'Shared@Acme.test');
        $this->assertGreaterThan($first->id, $second->id);
        $resolver = app(\App\Services\Email\EmailRecipientResolver::class);

        $c = $resolver->candidates($ticket);
        $this->assertSame('shared@acme.test', $c->personEmail($first->id));
        $this->assertSame('shared@acme.test', $c->personEmail($second->id));

        $r = $resolver->resolve($ticket, [$second->id], [], \App\Services\Email\RecipientContext::Staged, false, false);
        $this->assertSame('shared@acme.test', $r->to);
    }

    public function test_additional_email_equal_to_another_contacts_primary_stays_with_that_primary(): void
    {
        // Ada (lower id) records Bob's primary as one of her additional addresses.
        // Primaries are listed first, so the address resolves to Bob, listed once.
        $ticket = $this->seedThreadTicket();
        $ada = $this->addAdditionalEmail('ada@acme.test', 'bob@acme.test');
        $bob = \App\Models\Person::where('email', 'bob@acme.test')->firstOrFail();
        $this->assertLessThan($bob->id, $ada->id);

        $c = app(\App\Services\Email\EmailRecipientResolver::class)->candidates($ticket);
        $this->assertSame([$bob->id], $this->personIdsFor($c, 'bob@acme.test'));
        $this->assertSame('Bob Boss', $c->nameFor('bob@acme.test'));
        $this->assertSame('bob@acme.test', $c->personEmail($bob->id));
        $this->assertSame('ada@acme.test', $c->personEmail($ada->id));
    }

    public function test_stale_primary_row_with_a_different_address_is_refused(): void
    {
        // Only is_primary = false rows count as additional addresses. A primary row
        // that no longer matches people.email is stale and is not a known contact.
        $ticket = $this->seedThreadTicket();
        $bob = \App\Models\Person::where('email', 'bob@acme.test')->firstOrFail();
        $updated = \Illuminate\Support\Facades\DB::table('person_emails')
            ->where('person_id', $bob->id)->where('is_primary', true)
            ->update(['email' => 'bob.old@acme.test']);
        $this->assertSame(1, $updated);
        $resolver = app(\App\Services\Email\EmailRecipientResolver::class);

        $this->assertNotContains('bob.old@acme.test', $resolver->candidates($ticket)->allEmails());
        $this->assertRefused(
            fn () => $resolver->resolve($ticket, ['bob.old@acme.test'], [], \App\Services\Email\RecipientContext::Staged, false, false),
            'is not a known contact or thread participant',
        );
    }

    public function test_contact_without_primary_resolves_to_lowest_id_additional_address(): void
    {
        // Design A: a contact with no primary resolves by person id to their own
        // additional address with the lowest person_emails id.
        $ticket = $this->seedThreadTicket();
        $nop = $this->addPerson($ticket, 'Nell', null);
        $this->addRow($nop, 'zed.first@partner.test');
        $this->addRow($nop, 'amy.second@partner.test');
        $resolver = app(\App\Services\Email\EmailRecipientResolver::class);

        $c = $resolver->candidates($ticket);
        $this->assertSame('zed.first@partner.test', $c->personEmail($nop->id));
        $this->assertSame([$nop->id], $this->personIdsFor($c, 'amy.second@partner.test'));

        $r = $resolver->resolve($ticket, [$nop->id], [], \App\Services\Email\RecipientContext::Staged, false, false);
        $this->assertSame('zed.first@partner.test', $r->to);
        $this->assertSame('Nell Extra', $r->toName);
    }

    public function test_additional_address_shared_by_two_contacts_lists_once_under_the_lower_person_id(): void
    {
        // People are walked in id order, then each person's rows in id order; the first
        // listing wins. Bob (higher person id) owns the LOWER person_emails id, so a
        // row-id order would list the address under Bob.
        $ticket = $this->seedThreadTicket();
        $ada = \App\Models\Person::where('email', 'ada@acme.test')->firstOrFail();
        $bob = \App\Models\Person::where('email', 'bob@acme.test')->firstOrFail();
        $this->assertLessThan($bob->id, $ada->id);
        $bobRow = $this->addRow($bob, 'shared.extra@partner.test');
        $adaRow = $this->addRow($ada, 'Shared.Extra@partner.test');
        $this->assertLessThan($adaRow->id, $bobRow->id);

        $c = app(\App\Services\Email\EmailRecipientResolver::class)->candidates($ticket);
        $this->assertSame([$ada->id], $this->personIdsFor($c, 'shared.extra@partner.test'));
        $this->assertSame('Ada Contact', $c->nameFor('shared.extra@partner.test'));
        $this->assertSame('bob@acme.test', $c->personEmail($bob->id));
    }

    public function test_contact_without_primary_whose_only_address_is_already_listed_is_refused(): void
    {
        // Nell has no primary and her only additional address is already listed as an
        // additional address of Ada (lower person id). It stays with Ada, so Nell's
        // person id resolves to nothing and is refused.
        $ticket = $this->seedThreadTicket();
        $ada = \App\Models\Person::where('email', 'ada@acme.test')->firstOrFail();
        $this->addRow($ada, 'ada.extra@partner.test');
        $nell = $this->addPerson($ticket, 'Nell', null);
        $this->assertLessThan($nell->id, $ada->id);
        $this->addRow($nell, 'ada.extra@partner.test');
        $resolver = app(\App\Services\Email\EmailRecipientResolver::class);

        $c = $resolver->candidates($ticket);
        $this->assertNull($c->personEmail($nell->id));
        $this->assertSame([$ada->id], $this->personIdsFor($c, 'ada.extra@partner.test'));
        $this->assertRefused(
            fn () => $resolver->resolve($ticket, [$nell->id], [], \App\Services\Email\RecipientContext::Staged, false, false),
            'is not a contact of this client',
        );
    }

    public function test_additional_email_off_thread_is_accepted_on_direct_path_when_direct_new_on(): void
    {
        // Design B: with direct_new on, an off-thread additional address of an active
        // contact sends on the direct path without review, whatever wrote the row.
        $ticket = $this->seedThreadTicket();
        $bob = \App\Models\Person::where('email', 'bob@acme.test')->firstOrFail();
        $resolver = app(\App\Services\Email\EmailRecipientResolver::class);

        foreach (['manual', 'merge', 'email_link'] as $source) {
            $address = "bob.{$source}@partner.test";
            $this->addRow($bob, $address, $source);

            $r = $resolver->resolve($ticket, [$address], [], \App\Services\Email\RecipientContext::Direct, false, true);
            $this->assertSame($address, $r->to, $source);
            $this->assertSame('Bob Boss', $r->toName, $source);
            $this->assertSame([], $r->custom, $source);
        }
    }

    public function test_additional_email_of_another_clients_contact_is_refused(): void
    {
        $ticket = $this->seedThreadTicket();
        $otherClient = \App\Models\Client::factory()->create();
        $stranger = \App\Models\Person::create([
            'client_id' => $otherClient->id, 'person_type' => \App\Enums\PersonType::User,
            'first_name' => 'Sam', 'last_name' => 'Elsewhere', 'email' => 'sam@other.test', 'is_active' => true,
        ]);
        $this->addRow($stranger, 'sam.extra@other.test');
        $resolver = app(\App\Services\Email\EmailRecipientResolver::class);

        $this->assertRefused(
            fn () => $resolver->resolve($ticket, ['sam.extra@other.test'], [], \App\Services\Email\RecipientContext::Staged, false, false),
            'is not a known contact or thread participant',
        );
        $this->assertRefused(
            fn () => $resolver->resolve($ticket, [$stranger->id], [], \App\Services\Email\RecipientContext::Staged, false, false),
            'is not a contact of this client',
        );
    }

    private function addPerson(\App\Models\Ticket $ticket, string $first, ?string $email): \App\Models\Person
    {
        return \App\Models\Person::create([
            'client_id' => $ticket->client_id, 'person_type' => \App\Enums\PersonType::User,
            'first_name' => $first, 'last_name' => 'Extra', 'email' => $email, 'is_active' => true,
        ]);
    }

    private function addRow(\App\Models\Person $person, string $email, string $source = 'manual'): \App\Models\PersonEmail
    {
        return \App\Models\PersonEmail::create([
            'person_id' => $person->id, 'email' => $email, 'is_primary' => false, 'label' => 'Work', 'source' => $source,
        ]);
    }

    /** @return array<int,int> person ids listed for an address in the client contacts */
    private function personIdsFor(\App\Services\Email\RecipientCandidates $c, string $email): array
    {
        $ids = [];
        foreach ($c->clientContacts as $row) {
            if ($row['email'] === strtolower($email)) {
                $ids[] = $row['person_id'];
            }
        }

        return $ids;
    }

    private function assertRefused(callable $call, string $text): void
    {
        try {
            $call();
        } catch (\App\Services\Email\RecipientValidationException $e) {
            $this->assertStringContainsString($text, $e->getMessage());

            return;
        }
        $this->fail("expected a refusal containing '{$text}'");
    }
}
