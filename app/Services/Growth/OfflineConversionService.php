<?php

declare(strict_types=1);

namespace App\Services\Growth;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class OfflineConversionService
{
    private const API = 'https://api-metrika.yandex.net/management/v1/counter/';

    /** Persist confirmed milestones before any network call. No contact or form content is exported. */
    public function collect(?string $site = null): int
    {
        $leadSchema = Schema::hasTable('lead_events');
        $count = $leadSchema ? app(LeadEvents::class)->pending($site) : 0;
        foreach (DB::table('growth_metrika_settings')->where(function ($q) use ($leadSchema) {
            $q->where('enabled', true);
            if ($leadSchema) {
                $q->orWhereNotNull('lead_config');
            }
        })->when($site, fn ($q) => $q->where('license_id', $site))->get() as $settings) {
            if (! empty($settings->lead_config) && ! array_intersect(['paid', 'signed'], array_keys(LeadEvents::config($settings)['goals']))) {
                continue;
            }
            DB::table('crm_deals')->where('license_id', $settings->license_id)->whereNotNull('signed_at')->orderBy('id')->chunkById(100, function ($deals) use ($settings, &$count) {
                foreach ($deals as $deal) {
                    if (! $deal->contract_number || ! $deal->contract_date) {
                        continue;
                    }
                    $request = DB::table('service_requests')->where('license_id', $settings->license_id)->where('service_type', '!=', 'manager-access')->where('crm_deal_id', $deal->id)->orderBy('created_at')->orderBy('id')->first();
                    if (! $request) {
                        continue;
                    }
                    $attribution = empty($settings->lead_config) ? app(InsightsService::class)->attribution($request) : [];
                    $identifier = isset($attribution['yclid']) && preg_match('/^\d{1,128}$/D', (string) $attribution['yclid']) ? ['Yclid', (string) $attribution['yclid']]
                        : (isset($attribution['metrika_client_id']) && preg_match('/^\d{1,128}$/D', (string) $attribution['metrika_client_id']) ? ['ClientId', (string) $attribution['metrika_client_id']] : null);
                    if (! $identifier && empty($settings->lead_config)) {
                        continue;
                    }
                    $signed = null;
                    foreach (DB::table('crm_events')->where('license_id', $settings->license_id)->where('entity_type', 'deals')->where('entity_id', $deal->id)->where('action', 'updated')->orderBy('created_at')->orderBy('id')->get() as $event) {
                        $data = json_decode($event->data, true) ?: [];
                        if (! empty($data['after']['signed_at']) && empty($data['before']['signed_at'])) {
                            $signed = $event->created_at;
                            break;
                        }
                    }
                    // Existing dated contracts cannot acquire a new conversion time from an unrelated edit.
                    $signed ??= CarbonImmutable::parse($deal->signed_at, config('app.timezone'))->startOfDay()->format('Y-m-d H:i:s');
                    $net = '0.00';
                    $paid = null;
                    foreach (DB::table('crm_payments')->where('license_id', $settings->license_id)->where('deal_id', $deal->id)->orderBy('created_at')->orderBy('id')->get() as $payment) {
                        $net = $payment->kind === 'refund' ? bcsub($net, (string) $payment->amount, 2) : bcadd($net, (string) $payment->amount, 2);
                        $paid = bccomp((string) $deal->amount, '0', 2) > 0 && bccomp($net, (string) $deal->amount, 2) >= 0 ? ($paid ?: $payment->created_at) : null;
                    }
                    foreach (['signed' => $signed, 'paid' => $paid] as $milestone => $occurred) {
                        if (! empty($settings->lead_config)) {
                            if ($occurred) {
                                $count += app(LeadEvents::class)->dealFact($request, $settings, $milestone, CarbonImmutable::parse($occurred, config('app.timezone')));
                            }

                            continue;
                        }
                        $goal = $settings->{$milestone.'_goal'};
                        if (! $occurred || ! $goal) {
                            continue;
                        }
                        $at = CarbonImmutable::parse($occurred, config('app.timezone'));
                        if ($at->isFuture() || $at->lt(CarbonImmutable::parse($settings->enabled_at, config('app.timezone')))) {
                            continue;
                        }
                        $count += DB::table('growth_metrika_deliveries')->insertOrIgnore([
                            'id' => (string) Str::ulid(), 'license_id' => $settings->license_id, 'deal_id' => $deal->id, 'milestone' => $milestone,
                            'counter_id' => $settings->counter_id, 'goal' => $goal,
                            'payload' => json_encode(['identifier' => $identifier[0], 'value' => $identifier[1], 'timestamp' => $at->timestamp, 'price' => $milestone === 'paid' ? $deal->amount : 0, 'currency' => $deal->currency], JSON_THROW_ON_ERROR),
                            'status' => 'queued', 'retry_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                        ]);
                    }
                }
            });
        }

        return $count;
    }

    public function deliver(?string $site = null, int $limit = 100): int
    {
        // A killed upload worker may have transmitted bytes. Never blindly re-upload it.
        DB::table('growth_metrika_deliveries')->where('status', 'sending')->where('locked_at', '<', now()->subMinutes(5))
            ->when($site, fn ($q) => $q->where('license_id', $site))->update(['status' => 'uncertain', 'error' => 'upload_outcome_unknown', 'lock_token' => null, 'locked_at' => null, 'updated_at' => now()]);
        $ids = DB::table('growth_metrika_deliveries')->whereIn('license_id', DB::table('growth_metrika_settings')->where('enabled', true)->select('license_id'))->whereIn('status', ['queued', 'uploaded'])->where('retry_at', '<=', now())
            ->where(fn ($q) => $q->whereNull('locked_at')->orWhere('locked_at', '<', now()->subMinutes(5)))
            ->when($site, fn ($q) => $q->where('license_id', $site))->orderBy('created_at')->limit($limit)->pluck('id');
        $count = 0;
        foreach ($ids as $id) {
            if ($this->send($id)) {
                $count++;
            }
        }

        return $count;
    }

    private function send(string $id): bool
    {
        $claim = DB::transaction(function () use ($id) {
            $row = DB::table('growth_metrika_deliveries')->where('id', $id)->lockForUpdate()->first();
            if (! $row || ! in_array($row->status, ['queued', 'uploaded'], true) || ($row->locked_at && CarbonImmutable::parse($row->locked_at)->gt(now()->subMinutes(5)))) {
                return null;
            }
            $settings = DB::table('growth_metrika_settings')->where('license_id', $row->license_id)->where('enabled', true)->first();
            if (! $settings || $settings->counter_id !== $row->counter_id) {
                return null;
            }
            if (! $row->upload_id) {
                $payload = json_decode($row->payload, true);
                if (empty($payload['timestamp'])) {
                    DB::table('growth_metrika_deliveries')->where('id', $id)->update(['status' => 'cancelled', 'error' => 'stale_event']);

                    return null;
                }
                if ($payload['timestamp'] > now()->timestamp) {
                    return null;
                }
                $valid = ! empty($row->lead_event_id) ? app(LeadEvents::class)->current($row, $settings) : $this->validDeal($row, $settings, $payload);
                if ($valid && ! empty($row->lead_event_id) && in_array($row->milestone, ['paid', 'signed'], true)) {
                    $valid = $this->validDeal($row, $settings, $payload);
                }
                if (! $valid) {
                    DB::table('growth_metrika_deliveries')->where('id', $id)->update(['status' => 'cancelled', 'error' => 'stale_event']);

                    return null;
                }
            }
            $token = (string) Str::uuid();
            DB::table('growth_metrika_deliveries')->where('id', $id)->update(['status' => $row->upload_id ? 'uploaded' : 'sending', 'locked_at' => now(), 'lock_token' => $token, 'attempts' => $row->attempts + 1, 'updated_at' => now()]);

            return [$row, $settings, $token];
        }, 3);
        if (! $claim) {
            return false;
        }
        [$row, $settings, $token] = $claim;
        $update = ['locked_at' => null, 'lock_token' => null, 'updated_at' => now()];
        try {
            $http = Http::withoutRedirecting()->acceptJson()->withHeaders(['Authorization' => 'OAuth '.Crypt::decryptString($settings->oauth_token)])->connectTimeout(5)->timeout(20);
            if ($row->upload_id) {
                $response = $http->get(self::API.$row->counter_id.'/offline_conversions/uploading/'.$row->upload_id);
            } else {
                $response = $http->attach('file', $this->csv($row), 'leget'.$row->id.'.csv', ['Content-Type' => 'text/csv'])
                    ->post(self::API.$row->counter_id.'/offline_conversions/upload?comment=LEGET'.$row->id);
            }
            if (! $response->successful()) {
                $status = $response->status();
                $retryablePoll = $status === 429 || $status >= 500;
                $update += ['status' => $row->upload_id ? ($retryablePoll ? 'uploaded' : 'failed') : ($status === 429 ? 'queued' : (($status >= 500 || $status === 408) ? 'uncertain' : 'failed')),
                    'error' => 'metrika_http_'.$status, 'retry_at' => now()->addMinutes(min(360, 2 ** min(8, $row->attempts + 1)))];
            } else {
                $upload = $response->json('uploading');
                if (! is_array($upload) || ($row->upload_id && (string) ($upload['id'] ?? '') !== (string) $row->upload_id) || ! preg_match('/^\d+$/D', (string) ($upload['id'] ?? ''))) {
                    $update += ['status' => $row->upload_id ? 'uploaded' : 'uncertain', 'error' => 'invalid_provider_response', 'retry_at' => now()->addMinutes(10)];
                } else {
                    $provider = (string) ($upload['status'] ?? 'UPLOADED');
                    $complete = $provider === 'PROCESSED';
                    $failed = $provider === 'LINKAGE_FAILURE' || ($complete && isset($upload['line_quantity']) && (int) $upload['line_quantity'] < 1);
                    $update += ['upload_id' => (string) $upload['id'], 'provider_status' => mb_substr($provider, 0, 40), 'status' => $failed ? 'failed' : ($complete ? 'delivered' : 'uploaded'),
                        'error' => $failed ? 'identifier_not_matched' : null, 'delivered_at' => $complete && ! $failed ? now() : null, 'retry_at' => now()->addMinutes(10)];
                }
            }
        } catch (ConnectionException) {
            $update += ['status' => $row->upload_id ? 'uploaded' : 'uncertain', 'error' => $row->upload_id ? 'metrika_unavailable' : 'upload_outcome_unknown', 'retry_at' => now()->addMinutes(10)];
        } catch (\Throwable) {
            $update += ['status' => $row->upload_id ? 'uploaded' : 'failed', 'error' => 'delivery_configuration_error', 'retry_at' => now()->addMinutes(10)];
        }
        if ($row->attempts >= 11 && in_array($update['status'], ['queued', 'uploaded'], true)) {
            $update['status'] = 'failed';
            $update['error'] ??= 'attempt_limit';
        }
        DB::transaction(function () use ($id, $token, $update) {
            $q = DB::table('growth_metrika_deliveries')->where('id', $id)->where('lock_token', $token);
            if ($q->lockForUpdate()->value('error') === 'crm_correction') {
                $update['status'] = 'uncertain';
                $update['error'] = 'crm_correction';
            }
            $q->update($update);
        });

        return true;
    }

    private function validDeal(object $row, object $settings, array $payload): bool
    {
        if (($settings->{$row->milestone.'_goal'} ?? null) !== $row->goal) {
            return false;
        }
        if (! empty($payload['visit']) && ! DB::table('lead_visits')->where('license_id', $row->license_id)->where('id', $payload['visit'])->where('expires_at', '>', now())->exists()) {
            return false;
        }
        $deal = DB::table('crm_deals')->where('license_id', $row->license_id)->where('id', $row->deal_id)->first();
        if (! $deal?->signed_at || ! $deal->contract_number || ! $deal->contract_date) {
            return false;
        }
        if ($row->milestone === 'signed') {
            return true;
        }
        $net = '0';
        foreach (DB::table('crm_payments')->where('license_id', $row->license_id)->where('deal_id', $deal->id)->get() as $payment) {
            $net = $payment->kind === 'refund' ? bcsub($net, (string) $payment->amount, 2) : bcadd($net, (string) $payment->amount, 2);
        }

        return $row->milestone === 'paid' && bccomp($net, (string) $deal->amount, 2) >= 0 && bccomp((string) $deal->amount, (string) $payload['price'], 2) === 0 && $deal->currency === $payload['currency'];
    }

    public function csv(object $row): string
    {
        $payload = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
        $stream = fopen('php://temp', 'r+');
        if ($row->milestone !== 'paid') {
            fputcsv($stream, [$payload['identifier'], 'Target', 'DateTime'], ',', '"', '');
            fputcsv($stream, [$payload['value'], $row->goal, $payload['timestamp']], ',', '"', '');
        } else {
            fputcsv($stream, [$payload['identifier'], 'Target', 'DateTime', 'Price', 'Currency'], ',', '"', '');
            fputcsv($stream, [$payload['value'], $row->goal, $payload['timestamp'], $payload['price'], $payload['currency']], ',', '"', '');
        }
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);

        return $csv;
    }
}
