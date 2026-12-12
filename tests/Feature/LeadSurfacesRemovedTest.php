<?php

declare(strict_types=1);

namespace Tests\Feature;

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
 * The Lead model is gone too. The leads table and subscriptions.lead_id stay,
 * so these tests write their lead rows straight to the table.
 *
 * What a removed URL answers: Route::fallback (routes/web.php) registers
 * {fallbackPlaceholder} for GET and HEAD only. So a GET to a removed URL gets
 * the fallback's 404, and a POST matches the fallback's path but not its
 * method and gets 405 with "Allow: GET, HEAD". Production and the test
 * environment behave the same (measured 2026-12-11; routes not cached in
 * either), so a 405 is accepted only with that Allow header, which shows the
 * fallback produced it.
 */
class LeadSurfacesRemovedTest extends TestCase
{
    use RefreshDatabase;

    private const VALID_LEAD = [
        'name' => 'Invented Advisor',
        'phone' => '9000000001',
        'email' => 'invented.advisor@example.test',
    ];

    private const TRIAL_START_URLS = ['/api/v1/trial-start', '/api/trial-start'];

    public function test_a_post_to_either_trial_start_url_is_rejected_and_writes_nothing(): void
    {
        foreach (self::TRIAL_START_URLS as $url) {
            $this->assertNoRoute($this->postJson($url, self::VALID_LEAD), "POST {$url}");
        }

        $this->assertDatabaseCount('leads', 0);
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('client_intakes', 0);
    }

    public function test_a_get_to_either_trial_start_url_is_a_404(): void
    {
        foreach (self::TRIAL_START_URLS as $url) {
            $this->get($url)->assertNotFound();
        }
    }

    public function test_the_admin_lead_pipeline_is_gone(): void
    {
        $admin = adminUserFixture();
        $leadId = DB::table('leads')->insertGetId(['name' => 'Invented Lead', 'phone' => '9000000002', 'status' => 'new']);

        $this->assertNoRoute($this->actingAs($admin)->get('/admin/intakes'));
        $this->assertNoRoute($this->actingAs($admin)->get("/admin/intakes/{$leadId}"));
        $this->assertNoRoute($this->actingAs($admin)->post("/admin/intakes/{$leadId}/status", ['status' => 'lost']));

        $this->assertSame('new', DB::table('leads')->where('id', $leadId)->value('status'));
    }

    public function test_the_admin_dashboard_shows_no_lead_figures_and_reads_no_leads(): void
    {
        DB::table('leads')->insert(['name' => 'Invented Lead', 'phone' => '9000000003', 'status' => 'new', 'selected_plan' => 'starter']);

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

    /**
     * No route answers: 404, or 405 from the GET/HEAD-only fallback route
     * (which the Allow header identifies).
     */
    private function assertNoRoute(TestResponse $response, string $request = 'request'): void
    {
        $status = $response->getStatusCode();

        $this->assertContains($status, [404, 405], "{$request}: a route still answers, with {$status}");

        if ($status === 405) {
            $this->assertSame('GET, HEAD', $response->headers->get('Allow'), "{$request}: 405 not from the fallback route");
        }
    }
}
