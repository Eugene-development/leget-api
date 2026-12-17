<?php

namespace Tests\Browser;

use App\Services\Crm\CrmDefaults;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Unit\GraphQL\Queries\RenderPageTest;

final class LeadSiteTest extends RenderPageTest
{
    // Build a disposable site using the same render and intake schemas as the feature suite.
    public function test_export_local_lead_site(): void
    {
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $path = getenv('LEAD_FIXTURE');
        $this->assertTrue($path && ! file_exists($path) && str_ends_with($path, '/lead.sqlite'));
        foreach (['2026_05_21_000001_create_service_requests_table.php', '2026_08_08_000001_create_conversions_table.php', '2026_09_15_120000_unify_form_submissions.php', '2026_09_23_180000_create_crm_tables.php', '2026_09_23_180100_snapshot_crm_template_metadata.php', '2026_08_30_100006_create_user_notifications_table.php', '2026_10_03_100000_growth_insights_and_automation.php', '2026_11_03_120000_create_service_request_mail_deliveries.php', '2026_12_15_200000_lead_id.php'] as $file) {
            (require base_path('../leget-db/database/migrations/'.$file))->up();
        }
        Schema::table('licenses', function ($t) {
            $t->json('header_data')->nullable();
            $t->json('footer_data')->nullable();
        });
        DB::table('users')->insert(['id' => 1, 'name' => 'Проверка LeadID', 'role' => 'superadmin', 'email' => 'lead@example.test', 'password' => Hash::make(getenv('LEAD_PASSWORD')), 'email_verified_at' => now(), 'created_at' => now()]);
        $site = (string) Str::ulid();
        DB::table('licenses')->insert(['id' => $site, 'user_id' => 1, 'name' => 'Тест LeadID', 'domain' => '127.0.0.1', 'template_id' => 1, 'header_data' => json_encode(['yandexMetrica' => '12345678', 'phone' => '+7 (999) 000-00-00'])]);
        foreach (['/', '/contacts', '/contact', '/privacy'] as $slug) {
            DB::table('pages')->insert(['slug' => $slug, 'license_id' => $site]);
        }
        app(CrmDefaults::class)->seed($site);
        $db = new \PDO('sqlite:'.$path);
        $db->exec('PRAGMA foreign_keys=OFF');
        $db->beginTransaction();
        foreach (DB::select("select type,name,sql from sqlite_master where type in ('table','index') and name not like 'sqlite_%' and sql is not null order by type desc") as $item) {
            $db->exec($item->sql);
            if ($item->type === 'table') {
                foreach (DB::table($item->name)->get() as $row) {
                    $values = array_values((array) $row);
                    $db->prepare('insert into "'.$item->name.'" values ('.implode(',', array_fill(0, count($values), '?')).')')->execute($values);
                }
            }
        }
        $db->commit();
    }
}
