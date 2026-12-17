<?php

namespace Tests\Browser;

use App\Services\Growth\OfflineConversionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\GrowthInsightsTest;

// Dedicated subprocess for test-lead-browser.mjs. No HTTP listener or production credentials.
final class LeadBrowserTest extends GrowthInsightsTest
{
    public function test_browser_bridge(): void
    {
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        (require base_path('../leget-db/database/migrations/2026_12_15_200000_lead_id.php'))->up();
        $id = $this->request($this->site, null, ['channel' => 'call']);
        DB::table('lead_visits')->insert(['id' => (string) Str::ulid(), 'license_id' => $this->site, 'counter_id' => '123', 'code' => '048729', 'visitor' => str_repeat('x', 64), 'entry' => '/shop', 'client_id' => '12345678901234567890', 'created_at' => now()->subMinute(), 'expires_at' => now()->addDays(20)]);
        Http::fakeSequence()->push(['uploading' => ['id' => 77, 'status' => 'UPLOADED']])->push(['uploading' => ['id' => 77, 'status' => 'PROCESSED']]);
        $reply = fn ($v) => fwrite(STDOUT, "\nBRIDGE ".json_encode($v)."\n");
        $reply(['id' => $id, 'site' => $this->site]);
        while ($line = fgets(STDIN)) {
            $v = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            if ($v['path'] === 'done') {
                break;
            }
            if ($v['path'] === 'worker') {
                $this->travel(11)->minutes();
                $service = app(OfflineConversionService::class);
                $service->collect($this->site);
                $reply(['sent' => $service->deliver($this->site)]);

                continue;
            }
            $path = $v['path'];
            $this->assertStringStartsWith('/crm/growth/sites/'.$this->site.'/lead', $path);
            $r = isset($v['body']) ? $this->postJson($path, $v['body']) : $this->getJson($path);
            $reply(['status' => $r->status(), 'body' => $r->json()]);
        }
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request->method() === 'POST' && str_contains($request->body(), '12345678901234567890,qualified_lead,'));
        $this->assertDatabaseCount('growth_metrika_deliveries', 1);
        $this->assertDatabaseHas('growth_metrika_deliveries', ['status' => 'delivered']);
    }
}
