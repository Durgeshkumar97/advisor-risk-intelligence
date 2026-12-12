<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The privacy policy carries commitments that were previously absent or vague:
 * a concrete retention period, a way to exercise data rights, and a named
 * Grievance Officer (DPDP Act 2023 §13). These assertions exist so a future
 * edit cannot quietly drop them.
 *
 * This checks the page states them — not that a lawyer has approved them.
 */
class PrivacyPolicyContentTest extends TestCase
{
    public function test_it_states_a_concrete_retention_period(): void
    {
        // users:purge runs once an account has been deleted for 30 days, and
        // backup:database keeps its dumps for 7: the page must not promise less.
        $page = preg_replace('/\s+/', ' ', strip_tags($this->get(route('privacy'))->assertOk()->getContent()));

        $this->assertStringContainsString('Upon account deletion, permanent deletion of your data runs after a 30-day window. Database backups containing the data expire within 7 further days.', $page);
        $this->assertStringContainsString('Upon account closure, permanent deletion runs after the same 30-day window, and database backups containing the data expire within 7 further days.', $page);
        $this->assertStringNotContainsString('purged within 30 days', $page);
        $this->assertStringNotContainsString('deleted within 30 days', $page);
    }

    public function test_it_names_a_grievance_officer_with_a_response_window(): void
    {
        $this->get(route('privacy'))
            ->assertOk()
            ->assertSee('Grievance Officer')
            ->assertSee('Digital Personal Data Protection Act')
            ->assertSee('acknowledgement within 48 hours');
    }

    public function test_it_gives_a_mechanism_for_exercising_data_rights(): void
    {
        $this->get(route('privacy'))
            ->assertOk()
            ->assertSee('To exercise these rights')
            ->assertSee('support@risksignal.in');
    }

    public function test_the_postal_address_placeholder_is_still_flagged(): void
    {
        // Deliberately asserts the placeholder is PRESENT. When the real
        // address is filled in this test should fail — that failure is the
        // reminder to delete this test, not a regression.
        $this->get(route('privacy'))
            ->assertOk()
            ->assertSee('[ADD YOUR POSTAL ADDRESS]');
    }
}
