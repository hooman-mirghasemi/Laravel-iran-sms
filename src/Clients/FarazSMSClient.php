<?php

namespace HoomanMirghasemi\Sms\Clients;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Thin wrapper over the FarazSMS web service (https://api.iranpayamak.com).
 *
 * Official docs: https://docs.farazsms.com and https://panel.iranpayamak.com/web-service-llms.txt
 */
class FarazSMSClient
{
    public const DEFAULT_BASE_URL = 'https://api.iranpayamak.com';

    protected PendingRequest $http;

    public function __construct(string $baseApiUrl, protected string $apiKey)
    {
        $this->http = Http::baseUrl(rtrim($baseApiUrl, '/'))
            ->withHeaders([
                'Api-Key'      => $apiKey,
                'Content-Type' => 'application/json',
            ])
            ->acceptJson()
            ->asJson()
            ->timeout(20);
    }

    /**
     * Send one text to one or many numbers via POST /ws/v1/sms/simple.
     *
     * @param string[] $recipients
     */
    public function sendSimple(string $lineNumber, array $recipients, string $text, string $numberFormat = 'english', ?string $idempotencyKey = null): Response
    {
        return $this->request($idempotencyKey)->post('/ws/v1/sms/simple', [
            'text'          => $text,
            'line_number'   => $lineNumber,
            'recipients'    => array_values($recipients),
            'number_format' => $numberFormat,
        ]);
    }

    /**
     * Send a pattern (template) message via POST /ws/v1/sms/pattern.
     *
     * @param array<string, string> $attributes
     */
    public function sendPattern(string $code, string $recipient, array $attributes, string $lineNumber, string $numberFormat = 'english', ?string $idempotencyKey = null): Response
    {
        return $this->request($idempotencyKey)->post('/ws/v1/sms/pattern', [
            'code'          => $code,
            'attributes'    => (object) $attributes,
            'recipient'     => $recipient,
            'line_number'   => $lineNumber,
            'number_format' => $numberFormat,
        ]);
    }

    /**
     * Account credit via GET /ws/v1/account/balance.
     */
    public function getBalance(): Response
    {
        return $this->http->get('/ws/v1/account/balance');
    }

    /**
     * Remove the api key from text that may contain it.
     */
    public function redact(string $text): string
    {
        return '' === $this->apiKey ? $text : str_replace($this->apiKey, '***', $text);
    }

    private function request(?string $idempotencyKey): PendingRequest
    {
        if (null === $idempotencyKey || '' === $idempotencyKey) {
            return $this->http;
        }

        return $this->http->withHeaders(['Idempotency-Key' => $idempotencyKey]);
    }
}
