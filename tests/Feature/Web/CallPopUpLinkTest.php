<?php

namespace Tests\Feature\Web;

use Tests\TestCase;

/**
 * The call pop-up links to, and opens, only pages of our own origin. The repo has no
 * JavaScript test runner, so these tests read the script; they do not run it.
 */
class CallPopUpLinkTest extends TestCase
{
    private function script(): string
    {
        return preg_replace('/\s+/', ' ', file_get_contents(public_path('js/softphone-parent.js')));
    }

    public function test_only_an_http_address_of_our_own_origin_is_kept(): void
    {
        $this->assertStringContainsString(
            "function ownPageUrl(value) { if (typeof value !== 'string' || value.trim() === '') return null; "
            .'try { var url = new URL(value, window.location.origin); '
            ."var isHttp = url.protocol === 'http:' || url.protocol === 'https:'; "
            .'return isHttp && url.origin === window.location.origin ? url.href : null; '
            .'} catch (e) { return null; } }',
            $this->script()
        );
    }

    public function test_the_received_address_is_checked_once_before_the_link_and_the_notification_use_it(): void
    {
        $js = $this->script();

        $this->assertSame(1, substr_count($js, 'call_url'));
        $this->assertStringContainsString('pendingCallUrl = ownPageUrl(data.call_url);', $js);
        $this->assertStringContainsString('showCallToast(label, pendingCallUrl);', $js);
        $this->assertStringContainsString("showBrowserNotification('Incoming Call', label, pendingCallUrl);", $js);

        // Every other assignment clears it.
        $this->assertSame(1, preg_match_all('/pendingCallUrl = (?!null;)/', $js));
        $this->assertSame(1, substr_count($js, 'window.open(popUrl'));
        $this->assertStringContainsString("if (popUrl) { window.open(popUrl, '_blank'); } else { window.focus(); }", $js);
    }

    public function test_without_an_address_the_notice_has_no_link(): void
    {
        $js = $this->script();

        $this->assertStringContainsString('var viewLink = popUrl ? \'<a target="_blank" class="btn btn-sm btn-light ms-2">View</a>\' : \'<div class="spinner-border', $js);
        $this->assertStringContainsString("if (popUrl) callToastEl.querySelector('a').href = popUrl;", $js);
    }
}
