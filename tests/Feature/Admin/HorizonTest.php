<?php

namespace Tests\Feature\Admin;

use App\Enums\WorkspaceRole;
use App\Jobs\DispatchEvents;
use App\Models\EventTransport;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ADR 0003: the queue panel is for instance administrators only.
 */
class HorizonTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_instance_admins_open_the_queue_panel(): void
    {
        $this->get('/admin/horizon')->assertRedirect('/login');

        $user = User::factory()->create();
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])
            ->get('/admin/horizon')->assertForbidden();

        // Owning a workspace is not enough: the queue is shared by every tenant.
        $owner = User::factory()->create();
        $workspace = Workspace::factory()->for($owner, 'owner')->create();
        $this->assertSame(WorkspaceRole::Owner, $workspace->members()->first()?->pivot?->getAttribute('workspace_role'));
        $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()])
            ->get('/admin/horizon')->assertForbidden();
        $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()])
            ->getJson('/admin/horizon/api/stats')->assertForbidden();

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])
            ->get('/admin/horizon')->assertOk();
    }

    public function test_the_panel_asks_for_the_password_again(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get('/admin/horizon')->assertRedirect(route('password.confirm'));
    }

    public function test_only_horizon_pages_get_the_relaxed_script_policy(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);

        $panel = $this->get('/admin/horizon')->assertOk();
        $policy = (string) $panel->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("'unsafe-eval'", $policy);
        $this->assertMatchesRegularExpression("/'nonce-([^']+)'/", $policy);
        preg_match("/'nonce-([^']+)'/", $policy, $nonce);
        // Horizon's inline module script and styles carry this request's nonce.
        $this->assertStringContainsString('<script type="module" nonce="'.$nonce[1].'"', (string) $panel->getContent());

        $console = (string) $this->get('/admin/users')->headers->get('Content-Security-Policy');
        $this->assertStringNotContainsString("'unsafe-eval'", $console);
        $this->assertStringNotContainsString('fonts.bunny.net', $console);
    }

    public function test_supervisor_limits_fit_the_delivery_job_and_the_queue(): void
    {
        $supervisor = config('horizon.defaults.supervisor-1');
        $job = new DispatchEvents(new EventTransport);

        $this->assertSame(['default'], $supervisor['queue']);
        $this->assertGreaterThan($job->timeout, $supervisor['timeout']);
        $this->assertLessThan(config('queue.connections.redis.retry_after'), $supervisor['timeout']);
        $this->assertSame(120, config('horizon.waits')['redis:default']);
    }
}
