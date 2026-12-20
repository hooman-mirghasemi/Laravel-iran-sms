<?php

namespace HoomanMirghasemi\Sms\Tests\Feature\Drivers;

use HoomanMirghasemi\Sms\Drivers\FarazSMS;
use HoomanMirghasemi\Sms\Events\ProviderConnectionFailedEvent;
use HoomanMirghasemi\Sms\Events\SmsSentEvent;
use HoomanMirghasemi\Sms\Message;
use HoomanMirghasemi\Sms\Models\SmsReport;
use HoomanMirghasemi\Sms\Tests\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

class FarazSMSTest extends TestCase
{
    private string $mobile = '09121234567';
    private string $lineNumber = '90008361';
    private string $apiKey = 'test-farazsms-key';
    private array $config;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config = [
            'base_api_url'  => 'https://api.iranpayamak.com',
            'apiKey'        => $this->apiKey,
            'from'          => $this->lineNumber,
            'number_format' => 'english',
        ];
    }

    private function successBody(int $id = 42): array
    {
        return [
            'status'  => 'success',
            'message' => '',
            'data'    => [
                'id'     => $id,
                'type'   => 'simple',
                'status' => 'in-queue',
            ],
        ];
    }

    public function testSuccessSendSimpleSms()
    {
        Event::fake();

        Http::fake([
            '*/ws/v1/sms/simple' => Http::response($this->successBody(77), 200),
        ]);

        $farazsms = new FarazSMS($this->config);
        $result = $farazsms->to($this->mobile)
            ->message('Test farazsms sms')
            ->send();

        $this->assertTrue($result);
        $this->assertEquals($this->lineNumber, $farazsms->getSenderNumber());
        $this->assertEquals($this->mobile, $farazsms->getRecipient());
        $this->assertTrue($farazsms->getResult());
        $this->assertSame('77', $farazsms->getProviderMessageId());
        $this->assertStringContainsString('success', $farazsms->getWebServiceResponce());

        Http::assertSent(function (Request $request) {
            $body = $request->data();

            return $request->hasHeader('Api-Key', $this->apiKey)
                && $request->hasHeader('Content-Type', 'application/json')
                && 'https://api.iranpayamak.com/ws/v1/sms/simple' === $request->url()
                && 'Test farazsms sms' === $body['text']
                && $this->lineNumber === $body['line_number']
                && [$this->mobile] === $body['recipients']
                && 'english' === $body['number_format'];
        });

        Event::assertDispatched(SmsSentEvent::class);
    }

    public function testSuccessSendWithPatternTemplate()
    {
        Event::fake();

        Http::fake([
            '*/ws/v1/sms/pattern' => Http::response($this->successBody(88), 200),
        ]);

        $code = '233269';
        $message = new Message('کد تایید ارسال شده '.PHP_EOL.$code);
        $message->useTemplateIfSupports('SJ3FgPrE0C', [
            'code' => $code,
        ]);

        $farazsms = new FarazSMS($this->config);
        $result = $farazsms->to($this->mobile)
            ->message($message)
            ->send();

        $this->assertTrue($result);
        $this->assertTrue($farazsms->getResult());
        $this->assertSame('88', $farazsms->getProviderMessageId());

        Http::assertSent(function (Request $request) use ($code) {
            $body = $request->data();

            return $request->hasHeader('Api-Key', $this->apiKey)
                && 'https://api.iranpayamak.com/ws/v1/sms/pattern' === $request->url()
                && 'SJ3FgPrE0C' === $body['code']
                && $this->mobile === $body['recipient']
                && $this->lineNumber === $body['line_number']
                && 'english' === $body['number_format']
                && $code === ((array) $body['attributes'])['code'];
        });

        Event::assertDispatched(SmsSentEvent::class);
    }

    public function testPatternListParamsAreMappedToVarNames()
    {
        Http::fake([
            '*/ws/v1/sms/pattern' => Http::response($this->successBody(), 200),
        ]);

        $message = (new Message('otp'))->useTemplateIfSupports('pattern-code', ['111', '222']);
        $this->assertTrue((new FarazSMS($this->config))->to($this->mobile)->message($message)->send());

        Http::assertSent(function (Request $request) {
            $body = $request->data();

            $attributes = (array) $body['attributes'];

            return '111' === $attributes['var1']
                && '222' === $attributes['var2'];
        });
    }

    public function testNormalizesInternationalMobileNumbers()
    {
        Http::fake([
            '*/ws/v1/sms/simple' => Http::response($this->successBody(), 200),
        ]);

        $this->assertTrue((new FarazSMS($this->config))->to('+989121234567')->message('hello')->send());

        Http::assertSent(function (Request $request) {
            return ['09121234567'] === $request->data()['recipients'];
        });
    }

    public function testLocalIdIsSentAsIdempotencyKey()
    {
        Http::fake([
            '*/ws/v1/sms/simple' => Http::response($this->successBody(), 200),
        ]);

        $this->assertTrue((new FarazSMS($this->config))->to($this->mobile)->message('hello')->localId('claim-5')->send());

        Http::assertSent(function (Request $request) {
            return $request->hasHeader('Idempotency-Key', 'claim-5');
        });
    }

    public function testSendFailureInvalidApiKey()
    {
        Event::fake();

        Http::fake([
            '*/ws/v1/sms/simple' => Http::response([
                'status'  => 'error',
                'data'    => null,
                'message' => 'Unauthorized',
            ], 401),
        ]);

        $farazsms = new FarazSMS($this->config);
        $result = $farazsms->to($this->mobile)
            ->message('Test message')
            ->send();

        $this->assertFalse($result);
        $this->assertFalse($farazsms->getResult());
        $this->assertStringContainsString('HTTP request failed with status: 401', $farazsms->getWebServiceResponce());
        $this->assertStringContainsString('Unauthorized', $farazsms->getWebServiceResponce());

        Event::assertDispatched(SmsSentEvent::class);
    }

    public function testSendFailureWithSuccessfulHttpButErrorStatus()
    {
        Event::fake();

        Http::fake([
            '*/ws/v1/sms/simple' => Http::response([
                'status'  => 'error',
                'data'    => null,
                'message' => 'Insufficient credit',
            ], 200),
        ]);

        $farazsms = new FarazSMS($this->config);
        $result = $farazsms->to($this->mobile)
            ->message('Test message')
            ->send();

        $this->assertFalse($result);
        $this->assertFalse($farazsms->getResult());
        $this->assertStringContainsString('Insufficient credit', $farazsms->getWebServiceResponce());

        Event::assertDispatched(SmsSentEvent::class);
    }

    public function testSendFailureNetworkError()
    {
        Event::fake();

        Http::fake([
            '*/ws/v1/sms/simple' => function () {
                throw new \Illuminate\Http\Client\ConnectionException('Network error');
            },
        ]);

        $farazsms = new FarazSMS($this->config);
        $result = $farazsms->to($this->mobile)
            ->message('Test message')
            ->send();

        $this->assertFalse($result);
        $this->assertFalse($farazsms->getResult());
        $this->assertStringContainsString('Network error', $farazsms->getWebServiceResponce());

        Event::assertDispatched(SmsSentEvent::class);
    }

    public function testPatternSendFailure()
    {
        Event::fake();

        Http::fake([
            '*/ws/v1/sms/pattern' => Http::response([
                'status'  => 'error',
                'data'    => null,
                'message' => 'Invalid pattern',
            ], 400),
        ]);

        $message = (new Message('Code: 123456'))->useTemplateIfSupports('InvalidPattern', [
            'code' => '123456',
        ]);

        $farazsms = new FarazSMS($this->config);
        $result = $farazsms->to($this->mobile)
            ->message($message)
            ->send();

        $this->assertFalse($result);
        $this->assertStringContainsString('HTTP request failed with status: 400', $farazsms->getWebServiceResponce());
    }

    public function testGetBalanceSuccess()
    {
        Http::fake([
            '*/ws/v1/account/balance' => Http::response([
                'status'  => 'success',
                'message' => null,
                'data'    => [
                    'balanceAmount' => 50000,
                    'balanceCount'  => 250,
                    'details'       => [],
                ],
            ], 200),
        ]);

        $farazsms = new FarazSMS($this->config);
        $balance = $farazsms->getBalance();

        $this->assertEquals('50000', $balance);

        Http::assertSent(function (Request $request) {
            return $request->hasHeader('Api-Key', $this->apiKey)
                && 'https://api.iranpayamak.com/ws/v1/account/balance' === $request->url();
        });
    }

    public function testGetBalanceFailure()
    {
        Http::fake([
            '*/ws/v1/account/balance' => Http::response([
                'status'  => 'error',
                'data'    => null,
                'message' => 'Unauthorized',
            ], 401),
        ]);

        $farazsms = new FarazSMS($this->config);
        $balance = $farazsms->getBalance();

        $this->assertStringContainsString('HTTP request failed with status: 401', $balance);
        $this->assertStringContainsString('message:', $balance);
    }

    public function testGetBalanceNetworkError()
    {
        Http::fake([
            '*/ws/v1/account/balance' => function () {
                throw new \Illuminate\Http\Client\ConnectionException('Connection failed');
            },
        ]);

        $farazsms = new FarazSMS($this->config);
        $balance = $farazsms->getBalance();

        $this->assertStringContainsString('Connection failed', $balance);
        $this->assertStringContainsString('message:', $balance);
    }

    public function testGetBalanceWhenServiceInactive()
    {
        Event::fake();

        $farazsms = new FarazSMS($this->config);

        $reflection = new \ReflectionClass($farazsms);
        $property = $reflection->getProperty('serviceActive');
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $property->setValue($farazsms, false);

        $balance = $farazsms->getBalance();

        $this->assertEquals('', $balance);
        Event::assertDispatched(ProviderConnectionFailedEvent::class);
    }

    public function testSendWhenServiceInactive()
    {
        Event::fake();

        $farazsms = new FarazSMS($this->config);

        $reflection = new \ReflectionClass($farazsms);
        $property = $reflection->getProperty('serviceActive');
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $property->setValue($farazsms, false);

        $result = $farazsms->to($this->mobile)
            ->message('Test')
            ->send();

        $this->assertFalse($result);
        Event::assertDispatched(ProviderConnectionFailedEvent::class);
    }

    public function testCustomBaseApiUrl()
    {
        $customConfig = [
            'base_api_url'  => 'https://custom-api.example.com',
            'apiKey'        => 'custom-key',
            'from'          => $this->lineNumber,
            'number_format' => 'persian',
        ];

        Http::fake([
            'https://custom-api.example.com/ws/v1/sms/simple' => Http::response($this->successBody(9), 200),
        ]);

        $farazsms = new FarazSMS($customConfig);
        $result = $farazsms->to($this->mobile)
            ->message('Test')
            ->send();

        $this->assertTrue($result);

        Http::assertSent(function (Request $request) {
            return str_contains($request->url(), 'custom-api.example.com')
                && 'persian' === $request->data()['number_format'];
        });
    }

    public function testSendBulkPostsAllRecipients()
    {
        Http::fake([
            '*/ws/v1/sms/simple' => Http::response($this->successBody(15), 200),
        ]);

        $result = (new FarazSMS($this->config))->sendBulk(['+989121234567', '09129876543'], 'hello');

        $this->assertSame('15', $result['id']);
        $this->assertSame('success', $result['status']);

        Http::assertSent(function (Request $request) {
            return ['09121234567', '09129876543'] === $request->data()['recipients']
                && 'hello' === $request->data()['text'];
        });
    }

    public function testTheLoggedReportCarriesTheProviderId()
    {
        Http::fake([
            '*/ws/v1/sms/simple' => Http::response($this->successBody(77), 200),
        ]);

        (new FarazSMS($this->config))->to($this->mobile)->message('hello')->localId('claim-5')->send();

        $report = SmsReport::query()->latest('id')->first();
        $this->assertSame('farazsms', $report->from);
        $this->assertSame('77', $report->provider_message_id);
        $this->assertSame('claim-5', $report->local_id);
        $this->assertTrue($report->success);
    }

    public function testTheManagerResolvesTheFarazsmsDriver()
    {
        config(['sms.driver' => 'farazsms', 'sms.drivers.farazsms' => $this->config]);
        app()->forgetInstance('sms');

        $this->assertInstanceOf(FarazSMS::class, app('sms')->driver('farazsms'));
    }

    public function testNumericDataIdIsAccepted()
    {
        Http::fake([
            '*/ws/v1/sms/simple' => Http::response([
                'status'  => 'success',
                'message' => '',
                'data'    => 12345,
            ], 200),
        ]);

        $farazsms = new FarazSMS($this->config);
        $this->assertTrue($farazsms->to($this->mobile)->message('hello')->send());
        $this->assertSame('12345', $farazsms->getProviderMessageId());
    }
}
