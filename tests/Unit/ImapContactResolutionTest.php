<?php

namespace Tests\Unit;

use App\Importers\Email\ImapLeadSource;
use PHPUnit\Framework\TestCase;

/**
 * Contact-form notifications arrive from one shared sender, so the lead's
 * address must come from the body or Reply-To before falling back to From.
 */
class ImapContactResolutionTest extends TestCase
{
    public function test_body_email_wins_over_headers_and_sender_name_is_not_used(): void
    {
        $this->assertSame(
            ['jane@example.com', null],
            ImapLeadSource::resolveContact('jane@example.com', ['noreply@site.com', 'WordPress'], ['noreply@site.com', 'WordPress']),
        );
    }

    public function test_reply_to_wins_over_from(): void
    {
        $this->assertSame(
            ['jane@example.com', 'Jane Doe'],
            ImapLeadSource::resolveContact(null, ['noreply@site.com', 'WordPress'], ['jane@example.com', 'Jane Doe']),
        );
    }

    public function test_falls_back_to_from_for_a_direct_mail(): void
    {
        $this->assertSame(
            ['jane@example.com', 'Jane Doe'],
            ImapLeadSource::resolveContact(null, ['jane@example.com', 'Jane Doe'], [null, null]),
        );
    }

    public function test_body_email_matching_the_sender_keeps_the_sender_name(): void
    {
        $this->assertSame(
            ['jane@example.com', 'Jane Doe'],
            ImapLeadSource::resolveContact('jane@example.com', ['jane@example.com', 'Jane Doe'], ['jane@example.com', 'Jane Doe']),
        );
    }
}
