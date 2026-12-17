<?php

namespace App\Services\Purchasing;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use JsonException;

final class Glv2PurchaseDelivery
{
    public const URL = 'http://glv2.test/api/v1/internal/v1-purchases/preview';

    public function run(): int
    {
        $token = config('glv2_purchases.token');
        if (! app()->environment(['local', 'testing']) || ! config('glv2_purchases.sync') || ! is_string($token) || strlen($token) < 32) {
            return 0;
        }

        $events = Glv2PurchaseOutbox::query()->where('status', 'pending')->where('available_at', '<=', now())
            ->orderBy('id')->limit(20)->get();

        $processed = 0;
        foreach ($events as $event) {
            $lease = (string) Str::uuid();
            $query = Glv2PurchaseOutbox::query()->where('id', $event->id)->where('status', 'pending');
            if (! (clone $query)->where('available_at', '<=', now())->update([
                'available_at' => now()->addMinute(),
                'lease' => $lease,
                'attempts' => $event->attempts + 1,
                'updated_at' => now(),
            ])) {
                continue;
            }

            try {
                [$status, $result] = $this->send($event, $token);
            } catch (DecryptException|JsonException) {
                [$status, $result] = ['failed', 'invalid_snapshot'];
            }
            if ($status === 'pending' && $event->attempts >= 7) {
                $status = 'failed';
            }
            $updated = $query->where('lease', $lease)->update([
                'status' => $status,
                'result' => $result,
                'lease' => null,
                'available_at' => now()->addSeconds(min(3600, 30 * (2 ** min(7, $event->attempts)))),
                'verified_at' => $status === 'verified' ? now() : null,
                'updated_at' => now(),
            ]);
            if ($updated) {
                $processed++;
                Log::info('glv2_purchase.preview_attempt', [
                    'outbox_id' => $event->id, 'revision' => $event->revision,
                    'attempt' => $event->attempts + 1, 'status' => $status, 'result' => $result,
                ]);
            }
        }

        return $processed;
    }

    /** @return array{string, string} */
    private function send(object $event, string $token): array
    {
        $previous = Glv2PurchaseOutbox::query()->where('source_uuid', $event->source_uuid)
            ->where('revision', $event->revision - 1)->first();
        $snapshot = Glv2PurchaseOutbox::snapshot($event);
        $payload = [
            'source' => $event->source_uuid,
            'revision' => (int) $event->revision,
            'current' => $snapshot,
            'previous' => $previous === null ? null : Glv2PurchaseOutbox::snapshot($previous),
        ];

        try {
            $response = Http::acceptJson()->withToken($token)->withoutRedirecting()->connectTimeout(1)->timeout(5)
                ->withOptions(['proxy' => '', 'curl' => [CURLOPT_RESOLVE => ['glv2.test:80:127.0.0.1']]])
                ->post(self::URL, $payload);
        } catch (ConnectionException) {
            return ['pending', 'v2_unreachable'];
        }

        if ($response->successful()
            && $response->json('source') === $event->source_uuid
            && $response->json('revision') === (int) $event->revision
            && $response->json('rolled_back') === true
            && $response->json('balanced') === true
            && $response->json('invoice_totals_match') === true
            && is_bool($response->json('legacy_payment_matches'))) {
            return ['verified', $response->json('legacy_payment_matches') ? 'matched' : 'legacy_payment_difference'];
        }

        if ($response->serverError() || in_array($response->status(), [408, 429], true)) {
            return ['pending', 'v2_temporarily_unavailable'];
        }

        return ['failed', $response->successful() ? 'invalid_receipt' : 'v2_rejected_'.$response->status()];
    }
}
