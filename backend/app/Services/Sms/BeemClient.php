<?php

namespace App\Services\Sms;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Thin client for Beem Africa's v1 /send endpoint (one POST per call).
 *
 * Beem's success body ({"successful": true, "request_id", "valid", "invalid",
 * "duplicates", ...}) does not say WHICH recipients were invalid. So on a 2xx
 * with successful:true every recipient is reported as accepted; the caller must
 * never pass malformed numbers (dest_addr must be 255XXXXXXXXX). The valid and
 * invalid counts are exposed on BeemResult so the caller can detect a mismatch,
 * and when invalid > 0 `warning` is "Beem rejected {n} recipient(s)".
 *
 * Non-2xx, timeout or successful:false means ok=false with every id failed.
 * The API secret and Authorization header are never logged or returned.
 */
class BeemClient
{
    public function isConfigured(): bool
    {
        return filled(config('services.beem.key'))
            && filled(config('services.beem.secret'))
            && filled(config('services.beem.sender'));
    }

    /**
     * @param  list<array{id: string, phone: string}>  $recipients
     */
    public function send(string $text, array $recipients): BeemResult
    {
        $ids = array_map(fn ($r) => (string) $r['id'], $recipients);

        try {
            $response = Http::withBasicAuth((string) config('services.beem.key'), (string) config('services.beem.secret'))
                ->acceptJson()
                ->asJson()
                ->timeout(15)
                ->post((string) config('services.beem.url'), [
                    'source_addr' => config('services.beem.sender'),
                    'encoding' => 0,
                    'schedule_time' => '',
                    'message' => $text,
                    'recipients' => array_map(fn ($r) => [
                        'recipient_id' => (string) $r['id'],
                        'dest_addr' => $r['phone'],
                    ], $recipients),
                ]);
        } catch (ConnectionException) {
            return new BeemResult(false, failedIds: $ids, error: 'Could not reach Beem');
        }

        $body = $response->json();
        $body = is_array($body) ? $body : [];

        if (! $response->successful()) {
            return new BeemResult(false, failedIds: $ids, error: 'Beem returned HTTP ' . $response->status());
        }

        if (($body['successful'] ?? false) !== true) {
            return new BeemResult(false, failedIds: $ids, error: (string) ($body['message'] ?? 'Beem did not accept the message'));
        }

        $invalid = (int) ($body['invalid'] ?? 0);

        return new BeemResult(
            ok: true,
            requestId: isset($body['request_id']) ? (string) $body['request_id'] : null,
            acceptedIds: $ids,
            validCount: (int) ($body['valid'] ?? count($ids) - $invalid),
            invalidCount: $invalid,
            warning: $invalid > 0 ? "Beem rejected {$invalid} recipient(s)" : null,
        );
    }
}
