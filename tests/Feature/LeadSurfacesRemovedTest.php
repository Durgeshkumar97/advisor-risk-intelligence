<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

require_once __DIR__.'/../Support/SharedFixtures.php';

/**
 * The trial-start API (/api/v1/trial-start and its legacy /api/trial-start
 * alias) was an unauthenticated, captcha-free endpoint that also told a caller
 * whether a phone number was already known. It was the only writer of the
 * leads table, which has never held a row in production, so the admin lead
 * pipeline (/admin/intakes) and the dashboard's lead figures went with it.
 *
 * The Lead model and the leads table stay; nothing here drops data.
 */
class LeadSurfacesRemovedTest extends TestCase
{
    use RefreshDatabase;

    private const VALID_LEAD = [
        'name' => 'Invented Advisor',
        'phone' => '9000000001',
        'email' => 'invented.advisor@example.test',
    ];

    public function test_the_versioned_trial_start_api_is_gone(): void
    {
        $this->assertNoRoute($this->postJson('/api/v1/trial-start', self::VALID_LEAD));
        $this->assertDatabaseCount('leads', 0);
    }

    public function test_the_legacy_trial_start_alias_is_gone(): void
    {
        $this->assertNoRoute($this->postJson('/api/trial-start', self::VALID_LEAD));
        $this->assertDatabaseCount('leads', 0);
    }

    public function test_the_admin_lead_pipeline_is_gone(): void
    {
        $admin = adminUserFixture();
        $lead = Lead::create(['name' => 'Invented Lead', 'phone' => '9000000002', 'status' => 'new']);

        $this->assertNoRoute($this->actingAs($admin)->get('/admin/intakes'));
        $this->assertNoRoute($this->actingAs($admin)->get("/admin/intakes/{$lead->id}"));
        $this->assertNoRoute($this->actingAs($admin)->post("/admin/intakes/{$lead->id}/status", ['status' => 'lost']));

        $this->assertSame('new', $lead->fresh()->status);
    }

    public function test_the_admin_dashboard_shows_no_lead_figures_and_reads_no_leads(): void
    {
        Lead::create(['name' => 'Invented Lead', 'phone' => '9000000003', 'status' => 'new', 'selected_plan' => 'starter']);

        $leadQueries = [];
        DB::listen(function ($query) use (&$leadQueries) {
            if (preg_match('/\bfrom\s+["`]?leads["`]?/i', $query->sql)) {
                $leadQueries[] = $query->sql;
            }
        });

        $html = $this->actingAs(adminUserFixture())->get('/admin/dashboard')->assertOk()->getContent();

        $this->assertSame([], $leadQueries, 'the dashboard still queries the leads table');

        foreach (['Total Leads', 'Pipeline MRR', 'Potential from leads', 'Lead &rarr; paid', 'Lead → paid',
            'Revenue Pipeline', 'Upgrade Opportunities', 'High intent leads', 'Invented Lead', '/admin/intakes'] as $gone) {
            $this->assertStringNotContainsString($gone, $html, "dashboard still shows \"{$gone}\"");
        }
    }

    public function test_no_admin_page_links_to_the_lead_pipeline(): void
    {
        $admin = adminUserFixture();

        foreach (['/admin/dashboard', '/admin/users', '/admin/payments', "/admin/users/{$admin->id}"] as $page) {
            $this->actingAs($admin)->get($page)->assertOk()->assertDontSee('/admin/intakes', false);
        }
    }

    /** No route answers: 404, or 405 where the GET-only fallback route matches the path. */
    private function assertNoRoute(TestResponse $response): void
    {
        $this->assertContains($response->getStatusCode(), [404, 405], 'route still answers with '.$response->getStatusCode());
    }
}
