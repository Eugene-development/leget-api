<?php

namespace App\Http\Controllers\Growth;

use App\Services\Crm\CrmAccess;
use App\Services\Crm\CrmStore;
use App\Services\Growth\LeadEvents;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class LeadController
{
    public function __construct(private CrmAccess $access, private CrmStore $store, private LeadEvents $events) {}

    private function q(string $site, string $table)
    {
        return $this->store->query($table, $site);
    }

    private function settings(string $site)
    {
        return $this->q($site, 'growth_metrika_settings')->first();
    }

    private function check(Request $r, string $site)
    {
        $license = $this->access->site($r->user(), $site);
        $config = LeadEvents::config($this->settings($site));
        abort_unless($config['managers'] || $this->access->manages($r->user(), $license), 403);

        return $config;
    }

    public function config(Request $r, string $site)
    {
        $license = $this->access->site($r->user(), $site, true);
        $s = $this->settings($site);
        $config = LeadEvents::config($s);
        if ($s && ! $s->lead_config) {
            if ($s->enabled) {
                $config['mode'] = 'live';
            }
            foreach (['signed', 'paid'] as $key) {
                if ($target = $s->{$key.'_goal'}) {
                    $config['goals'][$key] = ['target' => $target, 'export' => (bool) $s->enabled];
                }
            }
        }

        return $config + ['domain' => $license->domain, 'counter_id' => $s?->counter_id, 'has_token' => (bool) $s?->oauth_token, 'version' => $s?->version ?? 0, 'labels' => LeadEvents::STAGES];
    }

    public function configure(Request $r, string $site)
    {
        $this->access->site($r->user(), $site, true);
        $v = $r->validate(['mode' => 'required|in:off,dry_run,live', 'counter_id' => 'required|string|regex:/^[1-9]\d{0,19}$/D', 'oauth_token' => 'nullable|string|max:2048', 'version' => 'required|integer|min:0', 'criteria' => 'required|string|max:1500', 'timezone' => 'required|timezone', 'managers' => 'required|boolean', 'show_code' => 'required|boolean', 'code_style' => 'sometimes|in:plain,badge', 'offer' => 'nullable|string|max:500', 'start' => 'required_with:offer|nullable|date', 'end' => 'required_with:offer|nullable|date|after:start', 'goals' => 'required|array:'.implode(',', array_keys(LeadEvents::STAGES)), 'goals.lead_qualified' => 'required|array', 'goals.*' => 'array:target,export', 'goals.*.target' => 'nullable|required_if:goals.*.export,true|string|distinct|regex:/^[a-zA-Z][a-zA-Z0-9_-]{0,119}$/D', 'goals.*.export' => 'required|boolean']);
        foreach ($v['goals'] as $key => $g) {
            abort_if(($g['export'] && empty($g['target'])) || ($key !== 'lead_qualified' && ($g['target'] ?? '') === 'qualified_lead'), 422);
        }

        return $this->store->mutate($r, $site, function () use ($site, $r, $v) {
            $this->access->site($r->user()->fresh(), $site, true);
            $s = $this->settings($site);
            abort_if((int) $v['version'] !== ($s?->version ?? 0), 409);
            $changed = $s && $s->counter_id !== $v['counter_id'];
            if ($changed) {
                abort_if($this->q($site, 'growth_metrika_deliveries')->whereIn('status', ['queued', 'uploaded', 'sending', 'uncertain'])->exists(), 409);
            }
            $token = ! empty($v['oauth_token']) ? Crypt::encryptString($v['oauth_token']) : ($changed ? '' : ($s?->oauth_token ?? ''));
            $live = $v['mode'] === 'live';
            abort_if($live && ! $token, 422, 'Введите токен.');
            $cfg = $v;
            unset($cfg['oauth_token'],$cfg['counter_id'],$cfg['version']);
            foreach (['start', 'end'] as $date) {
                if (! empty($cfg[$date])) {
                    $cfg[$date] = CarbonImmutable::parse($cfg[$date], $cfg['timezone'])->toIso8601String();
                }
            }
            $previous = LeadEvents::config($s);
            foreach (['paid', 'signed'] as $stage) {
                $cfg['since'][$stage] = ! $changed && isset($previous['since'][$stage]) && ($previous['goals'][$stage] ?? null) === ($cfg['goals'][$stage] ?? null) && $previous['mode'] === $cfg['mode'] ? $previous['since'][$stage] : now()->timestamp;
            }
            $data = ['lead_config' => json_encode($cfg), 'counter_id' => $v['counter_id'], 'oauth_token' => $token, 'version' => $v['version'] + 1, 'enabled' => $live, 'enabled_at' => $live && (! $s?->enabled || $changed) ? now() : $s?->enabled_at, 'created_at' => $s?->created_at ?? now(), 'updated_at' => now()];
            foreach (['signed', 'paid'] as $key) {
                $data[$key.'_goal'] = ! empty($cfg['goals'][$key]['export']) ? $cfg['goals'][$key]['target'] : null;
            }
            DB::table('growth_metrika_settings')->updateOrInsert(['license_id' => $site], $data);
            $this->store->event($r, $site, 'lead_settings', $site, 'updated', ['mode' => $v['mode'], 'version' => $data['version']]);

            return ['success' => true];
        });
    }

    private function visit(string $site, string $code)
    {
        $code = str_replace(' ', '', $code);
        abort_unless(preg_match('/^\d{6}$/D', $code), 422);
        $matches = $this->q($site, 'lead_visits')->where('code', $code)->where('counter_id', $this->settings($site)?->counter_id)->where('expires_at', '>', now())->limit(2)->get();
        abort_unless($matches->count() === 1, 404, 'Код не найден или истёк.');

        return $matches->first();
    }

    public function lookup(Request $r, string $site)
    {
        $this->check($r, $site);
        $visit = $this->visit($site, $r->validate(['code' => 'required|string|max:12'])['code']);

        return ['id' => $visit->id, 'entry' => $visit->entry, 'channel' => json_decode($visit->campaign ?? '{}', true)['utm_source'] ?? ($visit->yclid ? 'Директ' : 'Не определён'), 'time' => CarbonImmutable::parse($visit->created_at)->toIso8601String()];
    }

    private function source(string $site, string $id)
    {
        return $this->q($site, 'service_requests')->where('id', $id)->where('service_type', '!=', 'manager-access')->firstOrFail();
    }

    private function card(string $site, string $id)
    {
        return $this->q($site, 'lead_cards')->where('id', $id)->first() ?? (object) ['id' => $id, 'root_id' => $id, 'version' => 0, 'state' => 'unchecked', 'visit_id' => null, 'comment' => null, 'reason' => null];
    }

    public function show(Request $r, string $site, string $id)
    {
        $cfg = $this->check($r, $site);
        $source = $this->source($site, $id);
        $card = $this->card($site, $id);
        $visit = $this->q($site, 'lead_visits')->where('counter_id', $this->settings($site)?->counter_id)->where('id', $card->visit_id)->first();
        $events = DB::table('lead_events as e')->leftJoin('growth_metrika_deliveries as d', 'd.lead_event_id', '=', 'e.id')->where('e.license_id', $site)->where('e.request_id', $card->root_id)->get(['e.milestone', 'e.active', 'e.occurred_at', 'e.mode', 'd.status', 'd.error']);
        foreach ($events as $event) {
            $event->occurred_at = CarbonImmutable::parse($event->occurred_at)->toIso8601String();
        }
        $history = $this->q($site, 'crm_events')->where('entity_type', 'lead')->where('entity_id', $id)->latest('created_at')->limit(50)->get()->map(fn ($row) => ['time' => CarbonImmutable::parse($row->created_at)->toIso8601String()] + json_decode($row->data, true));

        return ['card' => $card, 'channel' => $source->channel, 'entry' => $visit?->entry, 'linked' => (bool) ($visit && ($visit->client_id || $visit->yclid) && $visit->expires_at > now()->toDateTimeString()), 'criteria' => $cfg['criteria'], 'timezone' => $cfg['timezone'], 'labels' => array_intersect_key(LeadEvents::STAGES, $cfg['goals']), 'events' => $events, 'history' => $history];
    }

    public function save(Request $r, string $site, string $id)
    {
        $this->check($r, $site);
        $v = $r->validate(['version' => 'required|integer|min:0', 'state' => 'required|in:unchecked,qualified,rejected', 'reason' => 'required_if:state,rejected|nullable|in:spam,duplicate,irrelevant,invalid,other', 'comment' => 'nullable|string|max:1500', 'correction' => 'nullable|string|max:500', 'visit_id' => 'nullable|ulid', 'code' => 'required_with:visit_id|nullable|string|max:12', 'duplicate' => 'nullable|ulid', 'stages' => 'present|array', 'stages.*' => ['string', 'distinct', Rule::in(array_diff(array_keys(LeadEvents::STAGES), ['lead_qualified', 'paid', 'signed']))]]);

        return $this->store->mutate($r, $site, function () use ($r, $site, $id, $v) {
            $cfg = $this->check($r, $site);
            $source = $this->source($site, $id);
            $card = $this->card($site, $id);
            abort_if($card->version !== (int) $v['version'] || $card->root_id !== $id, 409);
            $root = $id;
            $visit = $card->visit_id;
            $reason = $v['state'] === 'rejected' ? $v['reason'] : null;
            if (! empty($v['visit_id'])) {
                $match = $this->visit($site, $v['code']);
                abort_if($match->id !== $v['visit_id'] || ($visit && $visit !== $match->id), 409);
                abort_if($this->q($site, 'lead_events')->where('request_id', $id)->where('active', true)->where('occurred_at', '<', $match->created_at)->exists(), 422);
                $visit = $match->id;
            }
            if (! empty($v['duplicate'])) {
                abort_unless($reason === 'duplicate' && $v['duplicate'] !== $id, 422);
                $main = $this->source($site, $v['duplicate']);
                $root = $this->card($site, $main->id)->root_id;
                abort_if($root === $id || ($source->crm_deal_id && $main->crm_deal_id && $source->crm_deal_id !== $main->crm_deal_id), 409);
                $this->q($site, 'lead_cards')->where('root_id', $id)->update(['root_id' => $root]);
            }
            if ($source->crm_deal_id && $root === $id) {
                $shared = $this->q($site, 'service_requests')->where('crm_deal_id', $source->crm_deal_id)->where('id', '!=', $id)->pluck('id');
                $existing = $this->q($site, 'lead_cards')->whereIn('id', $shared)->whereColumn('id', 'root_id')->where('state', 'qualified')->first();
                if ($existing && $v['state'] === 'qualified') {
                    $root = $existing->root_id;
                }
            }
            $data = ['root_id' => $root, 'visit_id' => $visit, 'state' => $v['state'], 'reason' => $reason, 'comment' => $v['comment'] ?? null, 'version' => $card->version + 1];
            DB::table('lead_cards')->updateOrInsert(['license_id' => $site, 'id' => $id], $data);
            $keys = $v['stages'];
            abort_if(array_diff($keys, array_keys($cfg['goals'])) !== [], 422);
            if ($v['state'] === 'qualified') {
                $keys[] = 'lead_qualified';
            }
            if ($root !== $id || $v['state'] === 'rejected') {
                $keys = [];
            }
            $prior = $this->q($site, 'lead_events')->where('request_id', $id)->where('active', true)->get();
            foreach ($prior as $e) {
                if (! in_array($e->milestone, ['signed', 'paid'], true) && ! in_array($e->milestone, $keys, true) && ($root !== $id || $v['state'] === 'rejected' || isset($cfg['goals'][$e->milestone]))) {
                    abort_if(empty($v['correction']), 422, 'Укажите причину исправления.');
                    $this->events->cancel($e);
                }
            }
            if ($card->state !== 'unchecked' && $card->state !== $v['state']) {
                abort_if(empty($v['correction']), 422);
            }
            foreach ($keys as $key) {
                if ($prior->contains('milestone', $key)) {
                    continue;
                }
                $this->events->record($source, $root, $key, $this->settings($site));
            }
            foreach ($this->q($site, 'lead_events')->where('request_id', $root)->where('active', true)->get() as $event) {
                $this->events->enqueue($event, $this->settings($site));
            }
            $this->store->event($r, $site, 'lead', $id, 'updated', ['before' => $card->state, 'after' => $v['state'], 'previous' => $prior->pluck('milestone'), 'stages' => $keys, 'reason' => $reason, 'comment' => $data['comment'], 'correction' => $v['correction'] ?? null, 'root' => $root, 'linked' => (bool) $visit]);

            return ['success' => true];
        });
    }

    public function reconcile(Request $r, string $site, string $id)
    {
        $this->access->site($r->user(), $site, true);
        $v = $r->validate(['note' => 'required|string|max:500', 'upload_id' => 'nullable|string|regex:/^\d{1,32}$/D']);

        return $this->store->mutate($r, $site, function () use ($site, $id, $r, $v) {
            $this->access->site($r->user()->fresh(), $site, true);
            $row = $this->store->row('growth_metrika_deliveries', $site, $id, true);
            abort_unless($row->status === 'uncertain' && (! $row->locked_at || $row->locked_at < now()->subMinutes(5)->toDateTimeString()), 409);
            $upload = $v['upload_id'] ?? null;
            abort_if($upload && ($row->error === 'crm_correction' || $this->settings($site)?->counter_id !== $row->counter_id || $this->q($site, 'growth_metrika_deliveries')->where('upload_id', $upload)->where('id', '!=', $id)->exists()), 409);
            $this->q($site, 'growth_metrika_deliveries')->where('id', $id)->update(['status' => $upload ? 'uploaded' : 'reviewed', 'upload_id' => $upload ?: $row->upload_id, 'error' => null, 'locked_at' => null, 'lock_token' => null, 'attempts' => 0, 'retry_at' => now(), 'updated_at' => now()]);
            $this->store->event($r, $site, 'metrika_deliveries', $id, 'reconciled', ['note' => $v['note'], 'poll' => (bool) $upload]);

            return ['success' => true];
        });
    }

    public function summary(Request $r, string $site)
    {
        $this->check($r, $site);
        $counter = $this->settings($site)?->counter_id;
        $query = DB::table('service_requests as s')->leftJoin('lead_cards as c', fn ($join) => $join->on('c.id', '=', 's.id')->on('c.license_id', '=', 's.license_id'))->leftJoin('lead_visits as v', fn ($join) => $join->on('v.id', '=', 'c.visit_id')->on('v.license_id', '=', 's.license_id')->where('v.counter_id', $counter))->where('s.license_id', $site)->where('s.service_type', '!=', 'manager-access');
        $missing = '(v.id is null or (v.yclid is null and v.client_id is null) or v.expires_at <= ?)';
        $errors = $this->q($site, 'lead_events')->whereIn('id', $this->q($site, 'growth_metrika_deliveries')->whereIn('status', ['failed', 'uncertain'])->select('lead_event_id'))->select('request_id');
        $channels = (clone $query)->groupBy('s.channel')->selectRaw("s.channel,count(*) total,sum(case when c.state='qualified' and c.id=c.root_id then 1 else 0 end) qualified,sum(case when c.state='rejected' then 1 else 0 end) rejected,sum(case when c.visit_id is not null then 1 else 0 end) linked,sum(case when $missing then 1 else 0 end) missing", [now()])->get();
        $reasons = (clone $query)->whereNotNull('c.reason')->groupBy('s.channel', 'c.reason')->selectRaw('s.channel,c.reason,count(*) total')->get();
        $deliveries = DB::table('growth_metrika_deliveries as d')->join('lead_events as e', 'e.id', '=', 'd.lead_event_id')->join('service_requests as s', 's.id', '=', 'e.request_id')->where('d.license_id', $site)->groupBy('s.channel', 'd.status')->selectRaw('s.channel,d.status,count(*) total')->get();
        match ($r->query('filter')) {
            'unchecked' => $query->whereRaw("coalesce(c.state,'unchecked')='unchecked'"),
            'missing' => $query->whereRaw($missing, [now()]),
            'errors' => $query->whereIn('s.id', $errors),
            default => null
        };

        return ['timezone' => LeadEvents::config($this->settings($site))['timezone'], 'channels' => $channels, 'reasons' => $reasons, 'deliveries' => $deliveries, 'items' => $query->orderByDesc('s.created_at')->paginate(30, ['s.id', 's.name', 's.created_at', 's.channel'])->through(function ($item) {
            $item->created_at = CarbonImmutable::parse($item->created_at)->toIso8601String();

            return $item;
        })];
    }
}
