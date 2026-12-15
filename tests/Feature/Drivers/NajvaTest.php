<?php

namespace HoomanMirghasemi\Sms\Tests\Feature\Drivers;

use HoomanMirghasemi\Sms\Drivers\Najva;
use HoomanMirghasemi\Sms\Events\SmsDeliveryStatusUpdated;
use HoomanMirghasemi\Sms\Events\SmsSentEvent;
use HoomanMirghasemi\Sms\Message;
use HoomanMirghasemi\Sms\Models\SmsReport;
use HoomanMirghasemi\Sms\Tests\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

class NajvaTest extends TestCase
{
    private string $apiKey = 'secret-key-123';
    private array $config;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config = [
            'base_api_url' => 'https://sms.najva.com/v1',
            'apiKey'       => $this->apiKey,
            'from'         => '10001234',
        ];
        SmsReport::flushColumnCache();
    }

    private function accepted(array $receptors, int $firstId = 1): array
    {
        return [
            'return'  => ['status' => 200, 'message' => 'تایید شد'],
            'entries' => array_map(fn ($receptor, $i) => [
                'messageid' => $firstId + $i,
                'message'   => 'hello',
                'status'    => 1,
                'statustext' => 'queued',
                'sender'    => '10001234',
                'receptor'  => $receptor,
                'date'      => 1706619709,
                'cost'      => 100,
            ], $receptors, array_keys($receptors)),
        ];
    }

    public function testSendsPlainTextAndKeepsProviderIdAndLocalId()
    {
        Event::fake([SmsSentEvent::class]);
        Http::fake(['sms.najva.com/*' => Http::response($this->accepted(['09123456789'], 77))]);

        $najva = new Najva($this->config);
        $result = $najva->to('09123456789')->message('hello')->localId('claim-5')->send();

        $this->assertTrue($result);
        $this->assertSame('77', $najva->getProviderMessageId());
        $this->assertSame('10001234', $najva->getSenderNumber());
        Http::assertSent(function (Request $request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return str_starts_with($request->url(), 'https://sms.najva.com/v1/'.$this->apiKey.'/sms/send.json')
                && '09123456789' === $query['receptor'] && 'hello' === $query['message']
                && '10001234' === $query['sender'] && 'claim-5' === $query['localid'];
        });
        Event::assertDispatched(SmsSentEvent::class);
    }

    public function testTheLoggedReportCarriesTheProviderIdAndLocalId()
    {
        Http::fake(['sms.najva.com/*' => Http::response($this->accepted(['09123456789'], 77))]);

        (new Najva($this->config))->to('09123456789')->message('hello')->localId('claim-5')->send();

        $report = SmsReport::query()->latest('id')->first();
        $this->assertSame('najva', $report->from);
        $this->assertSame('77', $report->provider_message_id);
        $this->assertSame('claim-5', $report->local_id);
    }

    public function testTemplateMessagesUseLookupWithTokens()
    {
        Http::fake(['sms.najva.com/*' => Http::response($this->accepted(['09123456789']))]);

        $message = (new Message('x'))->useTemplateIfSupports('HooraClaim', ['token1' => 'علی رضا', 'token2' => 'abc']);
        $result = (new Najva($this->config))->to('09123456789')->message($message)->send();

        $this->assertTrue($result);
        Http::assertSent(function (Request $request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return str_contains($request->url(), '/verify/lookup.json')
                && 'HooraClaim' === $query['template'] && 'علی-رضا' === $query['token'] && 'abc' === $query['token2']
                && '10001234' === $query['sender'] && !isset($query['token3']);
        });
    }

    public function testAProviderErrorFailsTheSendAndNeverLeaksTheApiKey()
    {
        Http::fake(['sms.najva.com/*' => Http::response(['return' => ['status' => 418, 'message' => 'اعتبار کافی نیست']])]);
        $najva = new Najva($this->config);

        $this->assertFalse($najva->to('09123456789')->message('hello')->send());
        $this->assertStringContainsString('418', $najva->getWebServiceResponce());

        Http::fake(['sms.najva.com/*' => fn () => throw new \Illuminate\Http\Client\ConnectionException('cURL error for https://sms.najva.com/v1/'.$this->apiKey.'/sms/send.json')]);
        $najva = new Najva($this->config);
        $this->assertFalse($najva->to('09123456789')->message('hello')->send());
        $this->assertStringNotContainsString($this->apiKey, $najva->getWebServiceResponce());
        $this->assertFalse(SmsReport::query()->latest('id')->first()->success);
    }

    public function testBulkSendSplitsIntoRequestsOf200AndLogsEveryMessage()
    {
        Http::fake(function (Request $request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return Http::response($this->accepted(explode(',', $query['receptor']), 1000));
        });
        $numbers = array_map(fn ($i) => '0912'.str_pad((string) $i, 7, '0', STR_PAD_LEFT), range(1, 450));
        $localIds = array_map(fn ($i) => "c-$i", range(1, 450));

        $accepted = (new Najva($this->config))->sendBulk($numbers, 'hello', $localIds);

        $this->assertCount(450, $accepted);
        Http::assertSentCount(3);
        $this->assertSame('c-201', $accepted[200]['localid']);
        $this->assertSame(450, SmsReport::query()->where('from', 'najva')->count());
        $this->assertSame('c-450', SmsReport::query()->where('mobile', $numbers[449])->value('local_id'));
    }

    public function testBulkSendRejectsMismatchedLocalIds()
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Najva($this->config))->sendBulk(['09123456789'], 'hello', ['a', 'b']);
    }

    public function testStatusReturnsCodesByMessageId()
    {
        Http::fake(['sms.najva.com/*' => Http::response([
            'return'  => ['status' => 200, 'message' => 'ok'],
            'entries' => [['messageid' => 1234, 'status' => 10], ['messageid' => 4321, 'status' => 4]],
        ])]);

        $this->assertSame(['1234' => Najva::STATUS_DELIVERED, '4321' => Najva::STATUS_SENT_TO_TELECOM], (new Najva($this->config))->status(['1234', '4321']));
    }

    public function testTheWebhookUpdatesDeliveryAndNeedsTheSecret()
    {
        Event::fake([SmsDeliveryStatusUpdated::class]);
        config(['sms.drivers.najva.webhook_secret' => 's3cret']);
        Http::fake(['sms.najva.com/*' => Http::response($this->accepted(['09123456789'], 77))]);
        (new Najva($this->config))->to('09123456789')->message('hello')->send();

        $this->postJson('/laravel/sms/najva/webhook/wrong', ['messageid' => 77, 'status' => 10])->assertNotFound();
        $this->postJson('/laravel/sms/najva/webhook/s3cret', ['messageid' => 'x', 'status' => 10])->assertStatus(422);
        $this->postJson('/laravel/sms/najva/webhook/s3cret', ['messageid' => 77, 'status' => 10])->assertOk()->assertJson(['saved' => true]);
        $this->postJson('/laravel/sms/najva/webhook/s3cret', ['messageid' => 999, 'status' => 10])->assertOk()->assertJson(['saved' => false]);

        $report = SmsReport::query()->where('provider_message_id', '77')->first();
        $this->assertSame(10, $report->delivery_status);
        $this->assertNotNull($report->delivery_status_at);
        Event::assertDispatchedTimes(SmsDeliveryStatusUpdated::class, 1);
    }

    public function testTheWebhookDoesNotExistWithoutAConfiguredSecret()
    {
        config(['sms.drivers.najva.webhook_secret' => null]);

        $this->postJson('/laravel/sms/najva/webhook/anything', ['messageid' => 1, 'status' => 10])->assertNotFound();
    }

    public function testAnInstallThatHasNotMigratedTheNewColumnsStillSendsAndLogs()
    {
        // The table as it was before the delivery columns existed (no dropColumn: old Laravel needs doctrine/dbal for it).
        Schema::drop(SmsReport::TABLE);
        Schema::create(SmsReport::TABLE, function ($table) {
            $table->integerIncrements('id');
            $table->string('mobile')->nullable();
            $table->string('message', 510)->nullable();
            $table->string('from')->nullable();
            $table->string('number')->nullable();
            $table->text('web_service_response')->nullable();
            $table->boolean('success')->default(true);
            $table->timestamps();
        });
        SmsReport::flushColumnCache();
        Http::fake(['sms.najva.com/*' => Http::response($this->accepted(['09123456789'], 77))]);

        $this->assertTrue((new Najva($this->config))->to('09123456789')->message('hello')->localId('x')->send());
        (new Najva($this->config))->sendBulk(['09123456781'], 'hello');

        $this->assertSame(2, SmsReport::query()->where('from', 'najva')->count());
    }

    public function testTheManagerResolvesTheNajvaDriver()
    {
        config(['sms.driver' => 'najva', 'sms.drivers.najva' => $this->config]);
        app()->forgetInstance('sms');

        $this->assertInstanceOf(Najva::class, app('sms')->driver('najva'));
    }
}
