<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use App\Services\Crm\CrmDefaults;
use App\Services\Growth\AutomationService;
use App\Services\Growth\LeadEvents;
use App\Services\Growth\OfflineConversionService;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class GrowthInsightsTest extends TestCase
{
    private User $owner;

    private User $manager;

    protected string $site;

    private string $other;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('licenses', function (Blueprint $t) {
            $t->softDeletes();
            $t->ulid('id')->primary();
            $t->string('domain');
            $t->unsignedBigInteger('user_id');
        });
        foreach (['2026_05_21_000001_create_service_requests_table.php', '2026_08_08_000001_create_conversions_table.php', '2026_09_15_120000_unify_form_submissions.php', '2026_09_23_180000_create_crm_tables.php', '2026_08_30_100006_create_user_notifications_table.php', '2026_10_03_100000_growth_insights_and_automation.php'] as $file) {
            (require base_path('../leget-db/database/migrations/'.$file))->up();
        }
        require base_path('routes/growth-insights.php');
        $this->owner = User::create(['name' => 'Owner', 'email' => 'growth-owner@test.local', 'password' => 'secret']);
        $this->manager = User::create(['name' => 'Manager', 'email' => 'growth-manager@test.local', 'password' => 'secret']);
        $this->manager->forceFill(['role' => Role::Manager])->save();
        $this->site = (string) Str::ulid();
        $this->other = (string) Str::ulid();
        DB::table('licenses')->insert([['id' => $this->site, 'domain' => 'growth.test', 'user_id' => $this->owner->id], ['id' => $this->other, 'domain' => 'other.test', 'user_id' => $this->owner->id]]);
        foreach ([$this->site, $this->other] as $site) {
            app(CrmDefaults::class)->seed($site);
        }
        DB::table('crm_memberships')->insert(['id' => (string) Str::ulid(), 'license_id' => $this->site, 'user_id' => $this->manager->id, 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->owner, 'api');
        Http::preventStrayRequests();
    }

    public function test_cohort_deduplicates_deals_and_payments_and_isolates_tenants(): void
    {
        $deal = $this->deal($this->site, ['signed_at' => now()->toDateString(), 'contract_number' => '100', 'contract_date' => now()->toDateString(), 'amount' => 100]);
        $this->request($this->site, $deal, ['source_url' => 'https://growth.test/?utm_source=yandex&utm_campaign=kitchen']);
        $this->request($this->site, $deal, ['source_url' => 'https://growth.test/?utm_source=yandex&utm_campaign=kitchen']);
        $this->payment($this->site, $deal, 'payment', 120);
        $this->payment($this->site, $deal, 'refund', 20);
        $foreign = $this->deal($this->other, ['amount' => 900]);
        $this->request($this->other, $foreign);
        $r = $this->getJson($this->path('insights').'?from='.now()->subDay()->toDateString().'&to='.now()->toDateString())->assertOk();
        $r->assertJsonPath('totals.requests', 2)->assertJsonPath('totals.deals', 1)->assertJsonPath('totals.signed', 1)->assertJsonPath('totals.paid_orders', 1);
        $this->assertEquals(100, $r->json('totals.net_paid'));
        $r->assertJsonPath('sources.0.source', 'yandex');
        $this->actingAs($this->manager, 'api')->getJson($this->path('insights', $this->other))->assertForbidden();
        $this->getJson($this->path('insights').'?from=2026-10-03&to=2026-10-01')->assertUnprocessable();
    }

    public function test_rules_are_owner_only_and_task_and_notification_commit_once(): void
    {
        $id = $this->request($this->site, null, ['created_at' => now()->subHours(2), 'updated_at' => now()->subHours(2)]);
        $body = ['name' => 'Не разобрана заявка', 'trigger' => 'unassigned', 'delay_minutes' => 60, 'due_minutes' => 120, 'task_title' => 'Назначить ответственного', 'enabled' => true, 'request_key' => (string) Str::uuid()];
        $a = $this->postJson($this->path('automation'), $body)->assertOk();
        $this->postJson($this->path('automation'), $body)->assertOk()->assertJsonPath('item.id', $a->json('item.id'));
        $service = app(AutomationService::class);
        $this->assertSame(1, $service->run($this->site));
        $this->assertSame(0, $service->run($this->site));
        $this->assertDatabaseCount('crm_tasks', 1);
        $this->assertDatabaseCount('user_notifications', 1);
        $this->assertDatabaseHas('growth_automation_runs', ['entity_id' => $id]);
        $this->actingAs($this->manager, 'api')->postJson($this->path('automation'), $body)->assertForbidden();
        $this->getJson($this->path('automation', $this->other))->assertForbidden();
    }

    public function test_first_request_outside_range_is_not_reattributed_and_manual_deals_are_separate(): void
    {
        $deal = $this->deal($this->site);
        $this->request($this->site, $deal, ['created_at' => now()->subMonth(), 'source_url' => 'https://growth.test/?utm_source=yandex']);
        $this->request($this->site, $deal, ['source_url' => 'https://growth.test/?utm_source=email']);
        $manual = $this->deal($this->site);
        $this->payment($this->site, $deal, 'payment', 900);
        $this->payment($this->site, $manual, 'payment', 100);
        $r = $this->getJson($this->path('insights').'?from='.now()->toDateString().'&to='.now()->toDateString())->assertOk();
        $r->assertJsonPath('totals.requests', 1)->assertJsonPath('totals.deals', 1);
        $this->assertEquals(100, $r->json('totals.net_paid'));
        $r->assertJsonPath('sources.0.source', 'manual');
    }

    public function test_metrika_settings_encrypt_secret_and_validate_optimistic_version(): void
    {
        $body = ['counter_id' => '999', 'oauth_token' => 'private-oauth-token', 'signed_goal' => 'crm_signed', 'paid_goal' => null, 'enabled' => true, 'request_key' => (string) Str::uuid()];
        $this->postJson($this->path('metrika'), $body)->assertOk();
        $this->postJson($this->path('metrika'), $body)->assertOk();
        $stored = DB::table('growth_metrika_settings')->where('license_id', $this->site)->first();
        $this->assertSame('private-oauth-token', Crypt::decryptString($stored->oauth_token));
        $this->assertStringNotContainsString('private-oauth-token', json_encode(DB::table('crm_operations')->get()));
        $this->getJson($this->path('metrika'))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $body['request_key'] = (string) Str::uuid();
        $body['version'] = 99;
        $this->postJson($this->path('metrika'), $body)->assertConflict();
        $body['request_key'] = (string) Str::uuid();
        $body['version'] = 1;
        $body['oauth_token'] = null;
        $this->postJson($this->path('metrika'), $body)->assertOk();
        $this->assertSame('private-oauth-token', Crypt::decryptString(DB::table('growth_metrika_settings')->where('license_id', $this->site)->value('oauth_token')));
    }

    public function test_automation_failure_rolls_back_task_and_run_marker(): void
    {
        $this->request($this->site, null, ['created_at' => now()->subHours(2)]);
        $this->postJson($this->path('automation'), ['name' => 'Разобрать', 'trigger' => 'unassigned', 'delay_minutes' => 60, 'due_minutes' => 120, 'task_title' => 'Задача', 'enabled' => true, 'request_key' => (string) Str::uuid()])->assertOk();
        Schema::drop('user_notifications');
        try {
            app(AutomationService::class)->run($this->site);
            $this->fail('Notification persistence failure must propagate.');
        } catch (QueryException) { /* The surrounding transaction must roll back. */
        }
        $this->assertDatabaseCount('crm_tasks', 0);
        $this->assertDatabaseCount('growth_automation_runs', 0);
    }

    public function test_stale_stage_clock_uses_transition_not_unrelated_edits_and_reentry_is_new_occurrence(): void
    {
        $deal = $this->deal($this->site, ['updated_at' => now()]);
        $stage = DB::table('crm_deals')->where('id', $deal)->value('stage_id');
        $this->postJson($this->path('automation'), ['name' => 'Этап задержался', 'trigger' => 'stale_stage', 'stage_id' => $stage, 'delay_minutes' => 60, 'due_minutes' => 120, 'enabled' => true, 'request_key' => (string) Str::uuid()])->assertOk();
        $this->stageEvent($deal, now()->subHours(3));
        $service = app(AutomationService::class);
        $this->assertSame(1, $service->run($this->site));
        $this->assertSame(0, $service->run($this->site));
        $this->stageEvent($deal, now()->subHours(2));
        $this->assertSame(1, $service->run($this->site));
        DB::table('crm_deals')->where('id', $deal)->update(['paused' => true]);
        $this->stageEvent($deal, now()->subHours(1));
        $this->assertSame(0, $service->run($this->site));
    }

    public function test_confirmed_conversion_queue_upload_poll_and_retry_use_no_form_content(): void
    {
        $deal = $this->configuredDeal();
        $service = app(OfflineConversionService::class);
        $this->assertSame(2, $service->collect($this->site));
        $this->assertSame(0, $service->collect($this->site));
        $this->assertDatabaseCount('growth_metrika_deliveries', 2);
        $payload = DB::table('growth_metrika_deliveries')->where('milestone', 'paid')->first();
        $csv = $service->csv($payload);
        $this->assertStringContainsString('Yclid,Target,DateTime,Price,Currency', $csv);
        $this->assertStringNotContainsString('private@test', $csv);
        $calls = 0;
        Http::fake(function ($r) use (&$calls) {
            if (++$calls === 1) {
                return Http::response(['error' => 'rate_limit'], 429);
            }

            return Http::response(['uploading' => ['id' => 123, 'status' => str_contains($r->url(), '/uploading/') ? 'PROCESSED' : 'UPLOADED', 'line_quantity' => 1]], 200);
        });
        $this->assertSame(2, $service->deliver($this->site));
        $this->assertDatabaseHas('growth_metrika_deliveries', ['status' => 'queued', 'error' => 'metrika_http_429']);
        $this->assertDatabaseHas('growth_metrika_deliveries', ['status' => 'uploaded', 'upload_id' => '123']);
        DB::table('growth_metrika_deliveries')->update(['retry_at' => now()->subMinute()]);
        $service->deliver($this->site);
        $this->assertDatabaseHas('growth_metrika_deliveries', ['status' => 'delivered']);
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'OAuth test-token') && ! str_contains($r->body(), 'private@test'));
        $response = $this->getJson($this->path('metrika'))->assertOk();
        $this->assertStringNotContainsString('test-token', $response->getContent());
        $this->actingAs($this->manager, 'api')->getJson($this->path('metrika'))->assertForbidden();
        $this->getJson($this->path('insights', $this->other))->assertForbidden();
    }

    public function test_ambiguous_upload_never_retries_automatically_and_requires_explicit_retry_flag(): void
    {
        $this->configuredDeal();
        $service = app(OfflineConversionService::class);
        $service->collect($this->site);
        Http::fake(fn () => throw new ConnectionException('Timeout after sending'));
        $service->deliver($this->site);
        $this->assertSame(0, $service->deliver($this->site));
        $row = DB::table('growth_metrika_deliveries')->first();
        $this->assertSame('uncertain', $row->status);
        $this->postJson($this->path('metrika/'.$row->id.'/retry'), ['request_key' => (string) Str::uuid()])->assertUnprocessable();
        $this->postJson($this->path('metrika/'.$row->id.'/retry'), ['confirm_possible_duplicate' => true, 'request_key' => (string) Str::uuid()])->assertOk();
        $this->assertDatabaseHas('growth_metrika_deliveries', ['id' => $row->id, 'status' => 'queued']);
    }

    public function test_permanent_poll_404_is_actionable_and_recovery_preserves_upload_without_new_post(): void
    {
        $row = $this->acceptedUpload();
        $recovered = false;
        Http::fake(function () use (&$recovered) {
            return $recovered ? Http::response(['uploading' => ['id' => 123, 'status' => 'PROCESSED', 'line_quantity' => 1]], 200) : Http::response([], 404);
        });
        $service = app(OfflineConversionService::class);
        $this->assertSame(1, $service->deliver($this->site));
        $this->assertDatabaseHas('growth_metrika_deliveries', ['id' => $row->id, 'status' => 'failed', 'upload_id' => '123', 'error' => 'metrika_http_404']);
        $this->assertSame(0, $service->deliver($this->site));
        // Current goals may change, but an already accepted file remains an immutable event.
        DB::table('growth_metrika_settings')->where('license_id', $this->site)->update(['paid_goal' => 'changed_goal']);
        $this->postJson($this->path('metrika/'.$row->id.'/retry'), ['request_key' => (string) Str::uuid()])->assertOk();
        $this->assertDatabaseHas('growth_metrika_deliveries', ['id' => $row->id, 'status' => 'uploaded', 'upload_id' => '123', 'goal' => 'crm_paid']);
        $recovered = true;
        $service->deliver($this->site);
        $this->assertDatabaseHas('growth_metrika_deliveries', ['id' => $row->id, 'status' => 'delivered', 'upload_id' => '123']);
        Http::assertNotSent(fn ($r) => $r->method() === 'POST');
    }

    public function test_poll_403_resumes_after_credential_repair_without_reupload(): void
    {
        $row = $this->acceptedUpload();
        Http::fake(fn ($r) => $r->hasHeader('Authorization', 'OAuth repaired-token')
            ? Http::response(['uploading' => ['id' => 123, 'status' => 'PROCESSED', 'line_quantity' => 1]], 200)
            : Http::response([], 403));
        $service = app(OfflineConversionService::class);
        $service->deliver($this->site);
        $this->assertDatabaseHas('growth_metrika_deliveries', ['id' => $row->id, 'status' => 'failed', 'upload_id' => '123', 'error' => 'metrika_http_403']);
        $this->assertSame(0, $service->deliver($this->site));
        $this->postJson($this->path('metrika'), ['counter_id' => '123', 'oauth_token' => 'repaired-token', 'signed_goal' => null, 'paid_goal' => 'crm_paid', 'enabled' => true, 'version' => 1, 'request_key' => (string) Str::uuid()])->assertOk();
        $this->assertDatabaseHas('growth_metrika_deliveries', ['id' => $row->id, 'status' => 'uploaded', 'upload_id' => '123']);
        $service->deliver($this->site);
        $this->assertDatabaseHas('growth_metrika_deliveries', ['id' => $row->id, 'status' => 'delivered']);
        Http::assertNotSent(fn ($r) => $r->method() === 'POST');
    }

    public function test_poll_rate_limit_and_server_error_retry_existing_upload(): void
    {
        $row = $this->acceptedUpload();
        Http::fakeSequence()->push([], 429)->push([], 503)->push(['uploading' => ['id' => 123, 'status' => 'PROCESSED', 'line_quantity' => 1]], 200);
        $service = app(OfflineConversionService::class);
        foreach (['metrika_http_429', 'metrika_http_503'] as $error) {
            $service->deliver($this->site);
            $this->assertDatabaseHas('growth_metrika_deliveries', ['id' => $row->id, 'status' => 'uploaded', 'upload_id' => '123', 'error' => $error]);
            $this->assertSame(0, $service->deliver($this->site));
            DB::table('growth_metrika_deliveries')->where('id', $row->id)->update(['retry_at' => now()->subMinute()]);
        }
        $service->deliver($this->site);
        $this->assertDatabaseHas('growth_metrika_deliveries', ['id' => $row->id, 'status' => 'delivered']);
        Http::assertNotSent(fn ($r) => $r->method() === 'POST');
    }

    private function acceptedUpload(): object
    {
        $this->configuredDeal();
        DB::table('growth_metrika_settings')->where('license_id', $this->site)->update(['signed_goal' => null]);
        app(OfflineConversionService::class)->collect($this->site);
        $row = DB::table('growth_metrika_deliveries')->first();
        DB::table('growth_metrika_deliveries')->where('id', $row->id)->update(['status' => 'uploaded', 'upload_id' => '123']);

        return $row;
    }

    public function test_leadid_once_late_binding_version_and_delivery(): void
    {
        (require base_path('../leget-db/database/migrations/2026_12_15_200000_lead_id.php'))->up();
        $id = $this->request($this->site, null, ['channel' => 'call']);
        $path = $this->path("lead/$id");
        $this->postJson($this->path('lead/config'), ['counter_id' => '123', 'oauth_token' => 'test', 'mode' => 'live', 'version' => 0, 'criteria' => 'Подтверждена потребность', 'timezone' => 'Europe/Moscow', 'managers' => true, 'show_code' => true, 'goals' => ['lead_qualified' => ['target' => 'qualified_lead', 'export' => true]], 'request_key' => Str::uuid()->toString()])->assertOk();
        $this->assertDatabaseCount('growth_metrika_deliveries', 0);
        $body = ['request_key' => (string) Str::uuid(), 'version' => 0, 'state' => 'qualified', 'stages' => []];
        $this->postJson($path, $body)->assertOk();
        $this->postJson($path, $body)->assertOk();
        $this->postJson($path, ['request_key' => (string) Str::uuid()] + $body)->assertConflict();
        $this->assertDatabaseCount('lead_events', 1);
        $time = now()->timestamp;
        $visit = (string) Str::ulid();
        DB::table('lead_visits')->insert(['id' => $visit, 'license_id' => $this->site, 'counter_id' => '123', 'code' => '048729', 'visitor' => str_repeat('x', 64), 'entry' => '/', 'yclid' => '12345678901234567890', 'created_at' => now()->subMinute(), 'expires_at' => now()->addDays(20)]);
        $this->travel(3)->minutes();
        $this->postJson($this->path('lead/lookup'), ['code' => '048 729'])->assertOk()->assertJsonPath('id', $visit);
        $this->postJson($path, ['request_key' => (string) Str::uuid(), 'version' => 1, 'visit_id' => $visit, 'code' => '048729'] + $body)->assertOk();
        $this->assertDatabaseCount('growth_metrika_deliveries', 1);
        $row = DB::table('growth_metrika_deliveries')->first();
        $service = app(OfflineConversionService::class);
        $this->assertStringContainsString("12345678901234567890,qualified_lead,$time", $service->csv($row));
        Http::fakeSequence()->push(['uploading' => ['id' => 77, 'status' => 'UPLOADED']])->push(['uploading' => ['id' => 77, 'status' => 'PROCESSED']]);
        $service->deliver();
        $this->travel(12)->minutes();
        $service->deliver();
        Http::assertSentCount(2);
        $this->assertDatabaseHas('growth_metrika_deliveries', ['status' => 'delivered', 'upload_id' => '77']);
        $this->getJson($this->path('metrika'))->assertOk()
            ->assertJsonPath('deliveries.0.request_id', $id)
            ->assertJsonMissingPath('deliveries.0.payload');
        $this->actingAs($this->manager, 'api')->getJson($this->path("lead/$id", $this->other))->assertForbidden();
    }

    private function leadFixture(string $mode = 'live'): array
    {
        (require base_path('../leget-db/database/migrations/2026_12_15_200000_lead_id.php'))->up();
        $config = ['counter_id' => '123', 'oauth_token' => 'fixture', 'mode' => $mode, 'version' => 0, 'criteria' => 'Подтверждена потребность', 'timezone' => 'Asia/Vladivostok', 'managers' => true, 'show_code' => true, 'goals' => ['lead_qualified' => ['target' => 'qualified_lead', 'export' => true], 'contact_established' => ['target' => 'contact', 'export' => false], 'proposal_sent' => ['target' => 'offer', 'export' => true]], 'request_key' => (string) Str::uuid()];
        $this->postJson($this->path('lead/config'), $config)->assertOk();
        $visit = (string) Str::ulid();
        DB::table('lead_visits')->insert(['id' => $visit, 'license_id' => $this->site, 'counter_id' => '123', 'code' => '048729', 'visitor' => str_repeat('x', 64), 'entry' => '/', 'client_id' => '12345678901234567890', 'created_at' => now()->subMinute(), 'expires_at' => now()->addDays(20)]);
        $id = $this->request($this->site, null);
        DB::table('lead_cards')->insert(['id' => $id, 'license_id' => $this->site, 'root_id' => $id, 'visit_id' => $visit]);

        return [$id, $visit, $config];
    }

    private function qualify(string $id, int $version = 0, array $options = [])
    {
        return $this->postJson($this->path('lead/'.$id), $options + ['state' => 'qualified', 'version' => $version, 'stages' => [], 'request_key' => (string) Str::uuid()]);
    }

    public function test_leadid_dry_run_and_local_stages_do_not_leak_into_live(): void
    {
        [$id,$visit,$config] = $this->leadFixture('dry_run');
        $this->qualify($id, 0, ['stages' => ['contact_established', 'proposal_sent']])->assertOk();
        $this->assertDatabaseCount('lead_events', 3);
        $this->assertDatabaseCount('growth_metrika_deliveries', 2);
        $this->assertDatabaseHas('growth_metrika_deliveries', ['goal' => 'offer', 'status' => 'dry_run']);
        $this->postJson($this->path('lead/config'), ['version' => 1, 'mode' => 'live', 'request_key' => (string) Str::uuid()] + $config)->assertOk();
        $this->artisan('growth:metrika')->assertSuccessful();
        Http::assertNothingSent();
        $this->getJson($this->path('lead?filter=errors'))->assertOk()->assertJsonPath('items.total', 0);
    }

    public function test_leadid_reject_cancel_resume_and_uncertain_correction(): void
    {
        [$id,$visit,$config] = $this->leadFixture();
        $this->qualify($id, 0, ['state' => 'rejected'])->assertUnprocessable();
        $this->qualify($id, 0, ['state' => 'unchecked', 'comment' => 'Недозвон'])->assertOk();
        $this->qualify($id, 1, ['state' => 'rejected', 'reason' => 'spam'])->assertOk();
        $this->assertDatabaseCount('lead_events', 0);
        $this->qualify($id, 2, ['correction' => 'Проверен'])->assertOk();
        $this->postJson($this->path('lead/config'), ['counter_id' => '124', 'version' => 1, 'request_key' => (string) Str::uuid()] + $config)->assertConflict();
        $this->qualify($id, 3, ['state' => 'unchecked', 'correction' => 'Ошибка'])->assertOk();
        $this->assertDatabaseHas('growth_metrika_deliveries', ['status' => 'cancelled']);
        $this->qualify($id, 4, ['correction' => 'Подтверждено'])->assertOk();
        Http::fake(function () use ($id) {
            $this->qualify($id, 5, ['state' => 'rejected', 'reason' => 'invalid', 'correction' => 'Ошибка'])->assertOk();

            return Http::response(['uploading' => ['id' => 71, 'status' => 'UPLOADED']]);
        });
        $this->travel(2)->seconds();
        app(OfflineConversionService::class)->deliver();
        $this->assertDatabaseHas('growth_metrika_deliveries', ['status' => 'uncertain', 'upload_id' => '71']);
        $this->qualify($id, 6, ['correction' => 'Повторный разговор'])->assertOk();
        app(OfflineConversionService::class)->deliver();
        $this->assertDatabaseCount('growth_metrika_deliveries', 1);
        Http::assertSentCount(1);
    }

    public function test_leadid_expired_future_foreign_visits_and_duplicate(): void
    {
        [$id,$visit] = $this->leadFixture();
        $second = $this->request($this->site, null, ['channel' => 'call']);
        $this->qualify($second)->assertOk();
        $this->postJson($this->path('lead/lookup', $this->other), ['code' => '048729'])->assertNotFound();
        DB::table('lead_visits')->update(['created_at' => now()->addMinute()]);
        $this->qualify($second, 1, ['visit_id' => $visit, 'code' => '048729'])->assertUnprocessable();
        DB::table('lead_visits')->update(['expires_at' => now()->subMinute()]);
        $this->postJson($this->path('lead/lookup'), ['code' => '048729'])->assertNotFound();
        $this->qualify($second, 1, ['state' => 'rejected', 'reason' => 'duplicate', 'duplicate' => $id, 'correction' => 'Один запрос'])->assertOk();
        $this->assertDatabaseHas('lead_cards', ['id' => $second, 'root_id' => $id]);
        $this->assertDatabaseCount('growth_metrika_deliveries', 0);
        $this->actingAs($this->manager, 'api')->getJson($this->path('lead/config'))->assertForbidden();
    }

    public function test_leadid_linking_two_qualified_requests_to_one_deal_cancels_second_upload(): void
    {
        [$id,$visit] = $this->leadFixture();
        $deal = $this->deal($this->site);
        DB::table('service_requests')->where('id', $id)->update(['crm_deal_id' => $deal]);
        $second = $this->request($this->site, null, ['channel' => 'call']);
        $this->qualify($id)->assertOk();
        $this->qualify($second, 0, ['visit_id' => $visit, 'code' => '048729'])->assertOk();
        DB::table('service_requests')->where('id', $second)->update(['crm_deal_id' => $deal]);
        app(LeadEvents::class)->mergeDeal($this->site, $deal);
        $this->assertSame(1, DB::table('growth_metrika_deliveries')->where('status', 'queued')->count());
        $this->assertSame(1, DB::table('lead_events')->where('active', true)->count());
    }

    public function test_leadid_schema_rolls_back_without_removing_existing_deliveries(): void
    {
        $this->configuredDeal();
        app(OfflineConversionService::class)->collect();
        $m = require base_path('../leget-db/database/migrations/2026_12_15_200000_lead_id.php');
        $m->up();
        $m->down();
        $this->assertFalse(Schema::hasTable('lead_events'));
        $this->assertDatabaseCount('growth_metrika_deliveries', 2);
    }

    public function test_leadid_deal_facts_use_verified_visit_and_no_historical_replay(): void
    {
        [$id,$visit,$cfg] = $this->leadFixture();
        $deal = $this->deal($this->site, ['contract_number' => '100', 'contract_date' => now()->toDateString(), 'amount' => 100, 'signed_at' => now()->toDateString()]);
        DB::table('service_requests')->where('id', $id)->update(['crm_deal_id' => $deal]);
        $cfg['goals']['paid'] = ['target' => 'money', 'export' => true];
        $cfg['goals']['signed'] = ['target' => 'contract', 'export' => false];
        $this->postJson($this->path('lead/config'), ['version' => 1, 'request_key' => (string) Str::uuid()] + $cfg)->assertOk();
        $this->travel(2)->minutes();
        DB::table('crm_events')->insert(['id' => (string) Str::ulid(), 'license_id' => $this->site, 'entity_type' => 'deals', 'entity_id' => $deal, 'action' => 'updated', 'data' => json_encode(['after' => ['signed_at' => now()->toDateString()]]), 'created_at' => now()]);
        $this->payment($this->site, $deal, 'payment', 100);
        $service = app(OfflineConversionService::class);
        $service->collect();
        $service->collect();
        $this->assertDatabaseCount('lead_events', 2);
        $this->assertDatabaseCount('growth_metrika_deliveries', 1);
        $this->assertStringContainsString('Price,Currency', $service->csv(DB::table('growth_metrika_deliveries')->first()));
        $this->payment($this->site, $deal, 'refund', 10);
        $service->deliver();
        Http::assertNothingSent();
        $this->assertDatabaseHas('growth_metrika_deliveries', ['status' => 'cancelled']);
    }

    public function test_leadid_stale_worker_and_reconciliation_never_repeat_post(): void
    {
        [$id] = $this->leadFixture();
        $this->qualify($id)->assertOk();
        DB::table('growth_metrika_deliveries')->update(['status' => 'sending', 'locked_at' => now()->subMinutes(6)]);
        $service = app(OfflineConversionService::class);
        $service->deliver();
        $row = DB::table('growth_metrika_deliveries')->first();
        $this->assertSame('uncertain', $row->status);
        $this->postJson($this->path('lead/reconcile/'.$row->id), ['request_key' => (string) Str::uuid(), 'note' => 'Проверен журнал загрузок', 'upload_id' => '99'])->assertOk();
        Http::fakeSequence()->push(['uploading' => ['id' => 99, 'status' => 'PROCESSED']]);
        $service->deliver();
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->method() === 'GET');
    }

    public function test_leadid_http_failures_midnight_and_expiration(): void
    {
        $this->travelTo(now()->setTime(23, 59, 58));
        [$id,$visit] = $this->leadFixture();
        $instant = now()->timestamp;
        $this->qualify($id)->assertOk();
        foreach ([1, 2] as $i) {
            $other = $this->request($this->site, null, ['channel' => 'call']);
            $this->qualify($other, 0, ['code' => '048 729', 'visit_id' => $visit])->assertOk();
        }
        $this->travel(5)->minutes();
        Http::fakeSequence()->push([], 400)->push([], 401)->push([], 503);
        $service = app(OfflineConversionService::class);
        $service->deliver();
        $service->deliver();
        Http::assertSentCount(3);
        Http::assertSent(fn ($r) => str_contains($r->body(), "qualified_lead,$instant") && ! str_contains($r->body(), 'Price'));
        $this->assertSame(2, DB::table('growth_metrika_deliveries')->where('status', 'failed')->count());
        $this->assertDatabaseHas('growth_metrika_deliveries', ['status' => 'uncertain']);
        $this->travel(22)->days();
        $service->collect();
        $this->assertDatabaseHas('lead_visits', ['id' => $visit, 'client_id' => null]);
        $this->assertDatabaseHas('growth_metrika_deliveries', ['payload' => '{}']);
    }

    public function test_leadid_duplicate_after_upload_suppresses_primary_reexport(): void
    {
        [$id,$visit] = $this->leadFixture();
        $this->qualify($id)->assertOk();
        Http::fakeSequence()->push(['uploading' => ['id' => 71, 'status' => 'PROCESSED']]);
        $this->travel(2)->seconds();
        $service = app(OfflineConversionService::class);
        $service->deliver();
        $main = $this->request($this->site, null, ['channel' => 'call']);
        $this->qualify($id, 1, ['state' => 'rejected', 'reason' => 'duplicate', 'duplicate' => $main, 'correction' => 'Выбрана основная заявка'])->assertOk();
        $this->qualify($main, 0, ['visit_id' => $visit, 'code' => '048729'])->assertOk();
        $this->assertDatabaseCount('growth_metrika_deliveries', 1);
        $this->assertDatabaseHas('growth_metrika_deliveries', ['status' => 'uncertain', 'error' => 'crm_correction']);
    }

    private function configuredDeal(): string
    {
        $deal = $this->deal($this->site, ['signed_at' => now()->subDay()->toDateString(), 'contract_number' => '100', 'contract_date' => now()->subDay()->toDateString(), 'amount' => 100]);
        $this->request($this->site, $deal, ['email' => 'private@test.local', 'details' => json_encode(['attribution' => ['yclid' => '123456789']])]);
        $this->payment($this->site, $deal, 'payment', 100);
        DB::table('growth_metrika_settings')->insert(['license_id' => $this->site, 'counter_id' => '123', 'oauth_token' => Crypt::encryptString('test-token'), 'signed_goal' => 'crm_signed', 'paid_goal' => 'crm_paid', 'enabled' => true, 'enabled_at' => now()->subWeek(), 'created_at' => now(), 'updated_at' => now()]);

        return $deal;
    }

    private function path(string $path, ?string $site = null): string
    {
        return '/crm/growth/sites/'.($site ?: $this->site).'/'.$path;
    }

    private function deal(string $site, array $data = []): string
    {
        $client = (string) Str::ulid();
        $id = (string) Str::ulid();
        DB::table('crm_clients')->insert(['id' => $client, 'license_id' => $site, 'name' => 'Client', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('crm_deals')->insert($data + ['id' => $id, 'license_id' => $site, 'client_id' => $client, 'stage_id' => DB::table('crm_stages')->where('license_id', $site)->where('system_key', 'lead')->value('id'), 'title' => 'Order', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    protected function request(string $site, ?string $deal, array $data = []): string
    {
        $id = (string) Str::ulid();
        DB::table('service_requests')->insert($data + ['id' => $id, 'license_id' => $site, 'crm_deal_id' => $deal, 'service_type' => 'consultation', 'name' => 'Private', 'phone' => '79991234567', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function payment(string $site, string $deal, string $kind, int $amount): void
    {
        DB::table('crm_payments')->insert(['id' => (string) Str::ulid(), 'license_id' => $site, 'deal_id' => $deal, 'kind' => $kind, 'amount' => $amount, 'paid_at' => now()->toDateString(), 'comment' => 'Receipt', 'created_by' => $this->owner->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function stageEvent(string $deal, $at): void
    {
        DB::table('crm_events')->insert(['id' => (string) Str::ulid(), 'license_id' => $this->site, 'entity_type' => 'deals', 'entity_id' => $deal, 'deal_id' => $deal, 'action' => 'stage', 'data' => '{}', 'created_at' => $at]);
    }
}
