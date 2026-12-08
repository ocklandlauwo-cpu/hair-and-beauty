<?php

namespace Tests\Feature\Sms;

use App\Services\Sms\BeemClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BeemClientTest extends TestCase
{
    private array $recipients = [
        ['id' => 'a', 'phone' => '255758997097'],
        ['id' => 'b', 'phone' => '255712345678'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.beem.url' => 'https://beem.test/v1/send',
            'services.beem.key' => 'k',
            'services.beem.secret' => 's',
            'services.beem.sender' => 'BIASHARA',
        ]);
        Http::preventStrayRequests();
    }

    public function test_sends_expected_request_and_accepts_all(): void
    {
        Http::fake(['beem.test/*' => Http::response(['successful' => true, 'request_id' => 42, 'valid' => 2, 'invalid' => 0], 200)]);

        $r = (new BeemClient)->send('Hello', $this->recipients);

        $this->assertTrue($r->ok);
        $this->assertSame('42', $r->requestId);
        $this->assertSame(['a', 'b'], $r->acceptedIds);
        $this->assertSame([], $r->failedIds);
        $this->assertNull($r->warning);
        $this->assertSame(2, $r->validCount);

        Http::assertSent(function (Request $req) {
            $d = $req->data();
            return $req->hasHeader('Authorization', 'Basic ' . base64_encode('k:s'))
                && $d['source_addr'] === 'BIASHARA'
                && $d['encoding'] === 0
                && $d['message'] === 'Hello'
                && $d['recipients'] === [
                    ['recipient_id' => 'a', 'dest_addr' => '255758997097'],
                    ['recipient_id' => 'b', 'dest_addr' => '255712345678'],
                ];
        });
    }

    public function test_invalid_count_sets_warning_but_stays_ok(): void
    {
        Http::fake(['beem.test/*' => Http::response(['successful' => true, 'request_id' => 7, 'valid' => 1, 'invalid' => 1], 200)]);

        $r = (new BeemClient)->send('Hello', $this->recipients);

        $this->assertTrue($r->ok);
        $this->assertSame(['a', 'b'], $r->acceptedIds);
        $this->assertSame(1, $r->invalidCount);
        $this->assertSame('Beem rejected 1 recipient(s)', $r->warning);
    }

    public function test_server_error_fails_all(): void
    {
        Http::fake(['beem.test/*' => Http::response('boom', 500)]);

        $r = (new BeemClient)->send('Hello', $this->recipients);

        $this->assertFalse($r->ok);
        $this->assertSame([], $r->acceptedIds);
        $this->assertSame(['a', 'b'], $r->failedIds);
        $this->assertNotNull($r->error);
    }

    public function test_unsuccessful_body_fails_all(): void
    {
        Http::fake(['beem.test/*' => Http::response(['successful' => false, 'message' => 'Bad'], 200)]);

        $r = (new BeemClient)->send('Hello', $this->recipients);

        $this->assertFalse($r->ok);
        $this->assertSame(['a', 'b'], $r->failedIds);
    }

    public function test_connection_exception_fails_all(): void
    {
        Http::fake(fn () => throw new ConnectionException('timeout'));

        $r = (new BeemClient)->send('Hello', $this->recipients);

        $this->assertFalse($r->ok);
        $this->assertSame(['a', 'b'], $r->failedIds);
    }

    public function test_is_configured(): void
    {
        $this->assertTrue((new BeemClient)->isConfigured());
        config(['services.beem.secret' => null]);
        $this->assertFalse((new BeemClient)->isConfigured());
    }
}
