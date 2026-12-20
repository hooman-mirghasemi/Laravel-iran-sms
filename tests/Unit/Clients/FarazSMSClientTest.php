<?php

namespace HoomanMirghasemi\Sms\Tests\Unit\Clients;

use HoomanMirghasemi\Sms\Clients\FarazSMSClient;
use HoomanMirghasemi\Sms\Tests\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class FarazSMSClientTest extends TestCase
{
    private string $baseApiUrl = 'https://api.iranpayamak.com';
    private string $apiKey = 'test-api-key-123';

    public function testSendSimpleSuccess()
    {
        Http::fake([
            '*/ws/v1/sms/simple' => Http::response([
                'status'  => 'success',
                'message' => '',
                'data'    => ['id' => 10],
            ], 200),
        ]);

        $client = new FarazSMSClient($this->baseApiUrl, $this->apiKey);
        $response = $client->sendSimple('90008361', ['09121234567'], 'Test message');

        $this->assertTrue($response->successful());
        $this->assertSame('success', $response->json('status'));

        Http::assertSent(function (Request $request) {
            $body = $request->data();

            return $request->hasHeader('Api-Key', $this->apiKey)
                && $request->hasHeader('Content-Type', 'application/json')
                && $request->url() === $this->baseApiUrl.'/ws/v1/sms/simple'
                && '90008361' === $body['line_number']
                && ['09121234567'] === $body['recipients']
                && 'Test message' === $body['text']
                && 'english' === $body['number_format'];
        });
    }

    public function testSendPatternSuccess()
    {
        Http::fake([
            '*/ws/v1/sms/pattern' => Http::response([
                'status'  => 'success',
                'message' => '',
                'data'    => ['id' => 11],
            ], 200),
        ]);

        $client = new FarazSMSClient($this->baseApiUrl, $this->apiKey);
        $response = $client->sendPattern('SJ3FgPrE0C', '09121234567', ['code' => '12345'], '90008361');

        $this->assertTrue($response->successful());

        Http::assertSent(function (Request $request) {
            $body = $request->data();

            return $request->url() === $this->baseApiUrl.'/ws/v1/sms/pattern'
                && 'SJ3FgPrE0C' === $body['code']
                && '09121234567' === $body['recipient']
                && '12345' === ((array) $body['attributes'])['code']
                && '90008361' === $body['line_number'];
        });
    }

    public function testGetBalanceSuccess()
    {
        Http::fake([
            '*/ws/v1/account/balance' => Http::response([
                'status'  => 'success',
                'message' => null,
                'data'    => [
                    'balanceAmount' => 5000,
                    'balanceCount'  => 25,
                ],
            ], 200),
        ]);

        $client = new FarazSMSClient($this->baseApiUrl, $this->apiKey);
        $response = $client->getBalance();

        $this->assertTrue($response->successful());
        $this->assertEquals(5000, $response->json('data.balanceAmount'));
    }

    public function testSendSimpleFailure()
    {
        Http::fake([
            '*/ws/v1/sms/simple' => Http::response([
                'status'  => 'error',
                'data'    => null,
                'message' => 'Unauthorized',
            ], 401),
        ]);

        $client = new FarazSMSClient($this->baseApiUrl, $this->apiKey);
        $response = $client->sendSimple('90008361', ['09121234567'], 'Test');

        $this->assertTrue($response->failed());
        $this->assertEquals(401, $response->status());
    }

    public function testIdempotencyKeyHeaderIsSent()
    {
        Http::fake([
            '*/ws/v1/sms/simple' => Http::response(['status' => 'success', 'data' => 1, 'message' => ''], 200),
        ]);

        $client = new FarazSMSClient($this->baseApiUrl, $this->apiKey);
        $client->sendSimple('90008361', ['09121234567'], 'Test', 'english', 'retry-1');

        Http::assertSent(function (Request $request) {
            return $request->hasHeader('Idempotency-Key', 'retry-1');
        });
    }

    public function testRedactRemovesApiKey()
    {
        $client = new FarazSMSClient($this->baseApiUrl, $this->apiKey);

        $this->assertSame('key *** leaked', $client->redact('key '.$this->apiKey.' leaked'));
    }
}
