<?php

namespace App\Services\Growth;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class LeadEvents
{
    public const STAGES = ['lead_qualified' => 'Квалифицированный лид', 'contact_established' => 'Контакт установлен', 'needs_confirmed' => 'Потребность уточнена', 'proposal_sent' => 'Предложение отправлено', 'terms_agreed' => 'Условия согласованы', 'invoice_issued' => 'Счёт выставлен', 'signed' => 'Договор заключён', 'paid' => 'Оплата получена'];

    public static function config(?object $settings): array
    {
        return json_decode($settings?->lead_config ?? '{}', true) + ['mode' => 'off', 'managers' => true, 'show_code' => true, 'code_style' => 'plain', 'criteria' => 'Подтверждена реальная потребность клиента и возможность выполнить заказ.', 'timezone' => 'Europe/Moscow', 'goals' => ['lead_qualified' => ['target' => 'qualified_lead', 'export' => true]]];
    }

    public function record(object $request, string $root, string $key, ?object $settings, ?CarbonImmutable $at = null): void
    {
        $site = $request->license_id;
        $subject = $key === 'lead_qualified' ? $root : ($request->crm_deal_id ?: $root);
        $q = DB::table('lead_events')->where('license_id', $site)->where('subject_id', $subject)->where('milestone', $key);
        $event = (clone $q)->first();
        if (! $event) {
            $config = self::config($settings);
            $goal = $config['goals'][$key] ?? null;
            $mode = ($goal['export'] ?? false) ? $config['mode'] : 'off';
            $q->insert(['id' => (string) Str::ulid(), 'license_id' => $site, 'subject_id' => $subject, 'request_id' => $root, 'milestone' => $key, 'mode' => $mode, 'counter_id' => $settings?->counter_id, 'goal' => $goal['target'] ?? null, 'occurred_at' => $at ?? now()]);
        } elseif (! $event->active) {
            $q->update(['active' => true]);
            DB::table('growth_metrika_deliveries')->where('license_id', $site)->where('lead_event_id', $event->id)->where('status', 'cancelled')->whereNull('error')->update(['status' => $event->mode === 'live' ? 'queued' : 'dry_run', 'retry_at' => now()]);
        }

    }

    // Called inside the CRM conversion transaction under the license lock.
    public function mergeDeal(string $site, string $deal): void
    {
        $ids = DB::table('service_requests')->where('license_id', $site)->where('crm_deal_id', $deal)->select('id');
        $events = DB::table('lead_events as e')->leftJoin('growth_metrika_deliveries as d', 'd.lead_event_id', '=', 'e.id')
            ->where('e.license_id', $site)->whereIn('e.request_id', $ids)->where('e.active', true)
            ->orderByRaw("case when d.status in ('delivered','uploaded','sending','uncertain') then 0 when d.status='queued' then 1 else 2 end")
            ->orderBy('e.occurred_at')->orderBy('e.id')->get('e.*');
        foreach ($events->groupBy('milestone') as $key => $same) {
            $main = $same->first();
            foreach ($same->skip(1) as $duplicate) {
                $this->cancel($duplicate);
                if ($key === 'lead_qualified') {
                    DB::table('lead_cards')->where('license_id', $site)->where('root_id', $duplicate->request_id)->update(['root_id' => $main->request_id, 'version' => DB::raw('version + 1')]);
                }
            }
            if ($key !== 'lead_qualified' && $main->subject_id !== $deal && ! DB::table('lead_events')->where('license_id', $site)->where('subject_id', $deal)->where('milestone', $key)->exists()) {
                DB::table('lead_events')->where('id', $main->id)->update(['subject_id' => $deal]);
                DB::table('growth_metrika_deliveries')->where('lead_event_id', $main->id)->update(['deal_id' => $deal]);
            }
        }
    }

    public function cancel(object $event): void
    {
        DB::table('lead_events')->where('id', $event->id)->update(['active' => false]);
        $q = DB::table('growth_metrika_deliveries')->where('license_id', $event->license_id)->where('lead_event_id', $event->id);
        $row = $q->lockForUpdate()->first();
        if (! $row) {
            return;
        }
        if (in_array($row->status, ['queued', 'dry_run'], true) && ! $row->upload_id) {
            $q->update(['status' => 'cancelled']);
        } elseif ($row->status !== 'cancelled') {
            $q->update(['status' => 'uncertain', 'error' => 'crm_correction', 'updated_at' => now()]);
        }
    }

    public function dealFact(object $request, object $settings, string $key, CarbonImmutable $at): int
    {
        return DB::transaction(function () use ($request, $settings, $key, $at) {
            $site = $settings->license_id;
            DB::table('licenses')->where('id', $site)->lockForUpdate()->first();
            $fresh = DB::table('growth_metrika_settings')->where('license_id', $site)->first();
            if (! $fresh || $fresh->version !== $settings->version) {
                return 0;
            }
            $cfg = self::config($fresh);
            if (! isset($cfg['goals'][$key]) || $at->isFuture() || $at->timestamp < ($cfg['since'][$key] ?? PHP_INT_MAX)) {
                return 0;
            }
            $root = DB::table('lead_cards')->where('license_id', $site)->where('id', $request->id)->value('root_id') ?: $request->id;
            $this->record($request, $root, $key, $fresh, $at);
            $event = DB::table('lead_events')->where('license_id', $site)->where('subject_id', $request->crm_deal_id)->where('milestone', $key)->first();

            return $this->enqueue($event, $fresh);
        }, 3);
    }

    // A duplicate may be identified only after its upload. Keep that delivery as evidence.
    private function alreadyTransferred(object $event): bool
    {
        if ($event->milestone !== 'lead_qualified') {
            return false;
        }

        return DB::table('lead_cards as c')
            ->join('lead_events as e', 'e.request_id', '=', 'c.id')
            ->join('growth_metrika_deliveries as d', 'd.lead_event_id', '=', 'e.id')
            ->where('c.license_id', $event->license_id)->where('e.license_id', $event->license_id)->where('d.license_id', $event->license_id)
            ->where('c.root_id', $event->request_id)->where('e.id', '!=', $event->id)
            ->where('e.milestone', 'lead_qualified')
            ->whereIn('d.status', ['uploaded', 'sending', 'delivered', 'uncertain', 'reviewed'])->exists();
    }

    public function enqueue(object $e, ?object $settings): int
    {
        if (! $e->active || $e->mode === 'off' || ! $settings || $settings->counter_id !== $e->counter_id) {
            return 0;
        }
        $config = self::config($settings);
        $goal = $config['goals'][$e->milestone] ?? null;
        if ($config['mode'] !== $e->mode || empty($goal['export']) || $goal['target'] !== $e->goal) {
            return 0;
        }
        if ($this->alreadyTransferred($e)) {
            DB::table('lead_events')->where('id', $e->id)->update(['mode' => 'duplicate']);

            return 0;
        }
        $card = DB::table('lead_cards')->where('license_id', $e->license_id)->where('id', $e->request_id)->first();
        if (! $card || ! $card->visit_id) {
            return 0;
        }
        $visit = DB::table('lead_visits')->where('license_id', $e->license_id)->where('id', $card->visit_id)->where('counter_id', $e->counter_id)->where('created_at', '<=', $e->occurred_at)->where('expires_at', '>', now())->first();
        if (! $visit || ! ($visit->yclid ?: $visit->client_id)) {
            return 0;
        }
        $payload = ['identifier' => $visit->yclid ? 'Yclid' : 'ClientId', 'value' => $visit->yclid ?: $visit->client_id, 'timestamp' => CarbonImmutable::parse($e->occurred_at)->timestamp, 'visit' => $visit->id];
        if ($e->milestone === 'paid') {
            $deal = DB::table('crm_deals')->where('license_id', $e->license_id)->where('id', $e->subject_id)->first();
            if (! $deal) {
                return 0;
            }
            $payload += ['price' => $deal->amount, 'currency' => $deal->currency];
        }

        return DB::table('growth_metrika_deliveries')->insertOrIgnore(['id' => (string) Str::ulid(), 'lead_event_id' => $e->id, 'license_id' => $e->license_id, 'deal_id' => $e->subject_id === $e->request_id ? null : $e->subject_id, 'milestone' => $e->milestone, 'counter_id' => $e->counter_id, 'goal' => $e->goal, 'payload' => json_encode($payload), 'status' => $e->mode === 'live' ? 'queued' : 'dry_run', 'retry_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    public function current(object $row, object $settings): bool
    {
        $config = self::config($settings);
        $goal = $config['goals'][$row->milestone] ?? null;
        if ($config['mode'] !== 'live' || empty($goal['export']) || $goal['target'] !== $row->goal) {
            return false;
        }
        $event = DB::table('lead_events')->where('license_id', $row->license_id)->where('id', $row->lead_event_id)->where('active', true)->where('mode', 'live')->first();
        if (! $event || $this->alreadyTransferred($event)) {
            return false;
        }
        $visit = json_decode($row->payload, true)['visit'];

        return DB::table('lead_cards')->where('license_id', $row->license_id)->where('id', $event->request_id)->when($row->milestone === 'lead_qualified', fn ($q) => $q->where('state', 'qualified')->whereColumn('id', 'root_id'))->where('visit_id', $visit)->exists()
        && DB::table('lead_visits')->where('license_id', $row->license_id)->where('id', $visit)->where('expires_at', '>', now())->exists();
    }

    public function pending(?string $site): int
    {
        // Retain exhausted codes for 69 additional days without retaining visit identifiers.
        DB::table('lead_visits')->when($site, fn ($q) => $q->where('license_id', $site))->where('expires_at', '<=', now())->where('visitor', '!=', '-')->update(['client_id' => null, 'yclid' => null, 'visitor' => '-', 'entry' => '/', 'campaign' => null]);
        DB::table('lead_visits')->when($site, fn ($q) => $q->where('license_id', $site))->where('expires_at', '<', now()->subDays(69))->delete();
        DB::table('growth_metrika_deliveries')->when($site, fn ($q) => $q->where('license_id', $site))->whereNotNull('lead_event_id')->where('created_at', '<', now()->subDays(21))->where('status', 'queued')->update(['status' => 'cancelled', 'error' => 'stale_event']);
        DB::table('growth_metrika_deliveries')->when($site, fn ($q) => $q->where('license_id', $site))->whereNotNull('lead_event_id')->where('created_at', '<', now()->subDays(21))->whereNotIn('status', ['sending', 'queued'])->whereNotNull('payload->value')->update(['payload' => '{}']);
        $count = 0;
        DB::table('lead_events')->where('active', true)->whereIn('mode', ['live', 'dry_run'])->where('occurred_at', '>=', now()->subDays(21))->when($site, fn ($q) => $q->where('license_id', $site))->whereNotIn('id', DB::table('growth_metrika_deliveries')->whereNotNull('lead_event_id')->select('lead_event_id'))->chunkById(100, function ($events) use (&$count) {
            foreach ($events as $event) {
                $count += $this->enqueue($event, DB::table('growth_metrika_settings')->where('license_id', $event->license_id)->first());
            }
        });

        return $count;
    }
}
