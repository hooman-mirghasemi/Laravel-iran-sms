<?php

namespace HoomanMirghasemi\Sms\Drivers;

use HoomanMirghasemi\Sms\Abstracts\Driver;
use HoomanMirghasemi\Sms\Clients\FarazSMSClient;

/**
 * FarazSMS (https://docs.farazsms.com) SMS driver.
 *
 * Plain text is sent with POST /ws/v1/sms/simple. Pattern (verify/OTP) messages use
 * POST /ws/v1/sms/pattern and need a pattern code created in the FarazSMS panel.
 * Official API reference: https://panel.iranpayamak.com/web-service-llms.txt
 */
class FarazSMS extends Driver
{
    protected string $from = '';

    private FarazSMSClient $client;

    private string $numberFormat;

    public function __construct(protected array $settings, ?FarazSMSClient $client = null)
    {
        $this->from = (string) ($settings['from'] ?? '');
        $this->numberFormat = (string) ($settings['number_format'] ?? 'english');
        $this->client = $client ?? new FarazSMSClient(
            $settings['base_api_url'] ?? FarazSMSClient::DEFAULT_BASE_URL,
            (string) ($settings['apiKey'] ?? ''),
        );
    }

    public function getBalance(): string
    {
        if (!$this->serviceActive) {
            parent::failedConnectToProvider();

            return '';
        }

        try {
            $response = $this->client->getBalance();

            if ($response->failed()) {
                throw new \Exception('HTTP request failed with status: '.$response->status(), $response->status());
            }

            $result = $response->json();

            if ('success' !== ($result['status'] ?? null)) {
                throw new \Exception('FarazSMS responded with an error: '.$this->errorMessage($result), $response->status());
            }

            $balance = $result['data']['balanceAmount'] ?? '';

            return is_scalar($balance) ? (string) $balance : '';
        } catch (\Exception $e) {
            return 'message:'.$this->client->redact($e->getMessage()).' code: '.$e->getCode();
        }
    }

    public function send(): bool
    {
        if (!$this->serviceActive) {
            parent::failedConnectToProvider();

            return false;
        }

        try {
            $recipient = $this->normalizeMobile($this->recipient);

            if ($this->message->usesTemplate()) {
                $template = $this->message->getTemplate();
                $response = $this->client->sendPattern(
                    (string) $template['identifier'],
                    $recipient,
                    $this->patternAttributes($template['params'] ?? []),
                    $this->from,
                    $this->numberFormat,
                    $this->localId,
                );
            } else {
                $response = $this->client->sendSimple(
                    $this->from,
                    [$recipient],
                    $this->message->toString(),
                    $this->numberFormat,
                    $this->localId,
                );
            }

            $result = $this->parseResult($response);

            $this->success = true;
            $this->providerMessageId = $this->extractMessageId($result);
            $this->webserviceResponse = json_encode($result);
        } catch (\Throwable $exception) {
            $this->webserviceResponse = $this->client->redact($exception->getMessage());
            $this->success = false;
        }

        return parent::send();
    }

    /**
     * Send one text to many numbers in a single simple-SMS request.
     *
     * @param string[] $recipients
     *
     * @return array{id: ?string, status: string, data: mixed} parsed FarazSMS result
     *
     * @throws \RuntimeException when FarazSMS rejects the request
     */
    public function sendBulk(array $recipients, string $text): array
    {
        $normalized = array_map(fn (string $recipient) => $this->normalizeMobile($recipient), array_values($recipients));

        try {
            $response = $this->client->sendSimple(
                $this->from,
                $normalized,
                $text,
                $this->numberFormat,
                $this->localId,
            );
            $result = $this->parseResult($response);
        } catch (\Throwable $exception) {
            throw new \RuntimeException($this->client->redact($exception->getMessage()), (int) $exception->getCode(), $exception);
        }

        return [
            'id'     => $this->extractMessageId($result),
            'status' => (string) ($result['status'] ?? ''),
            'data'   => $result['data'] ?? null,
        ];
    }

    /**
     * @throws \RuntimeException
     */
    private function parseResult($response): array
    {
        if ($response->failed()) {
            $body = $response->json();
            $detail = is_array($body) ? $this->errorMessage($body) : '';
            $suffix = '' !== $detail && 'unknown' !== $detail ? ': '.$detail : '';

            throw new \RuntimeException('HTTP request failed with status: '.$response->status().$suffix, $response->status());
        }

        $result = $response->json();
        if (!is_array($result)) {
            throw new \RuntimeException('FarazSMS responded with an invalid body.');
        }

        if ('success' !== ($result['status'] ?? null)) {
            throw new \RuntimeException('FarazSMS responded with an error: '.$this->errorMessage($result));
        }

        return $result;
    }

    private function extractMessageId(array $result): ?string
    {
        $data = $result['data'] ?? null;

        if (is_array($data) && isset($data['id'])) {
            return (string) $data['id'];
        }

        if (is_numeric($data)) {
            return (string) $data;
        }

        return null;
    }

    /**
     * @param array<int|string, mixed> $params
     *
     * @return array<string, string>
     */
    private function patternAttributes(array $params): array
    {
        $attributes = [];
        $index = 1;

        foreach ($params as $key => $value) {
            if (null === $value) {
                continue;
            }

            $name = is_int($key) ? 'var'.$index : (string) $key;
            $attributes[$name] = (string) $value;
            $index++;
        }

        return $attributes;
    }

    private function errorMessage(?array $result): string
    {
        if (null === $result) {
            return 'unknown';
        }

        $message = $result['message'] ?? $result['messages'] ?? 'unknown';

        if (is_array($message)) {
            return json_encode($message) ?: 'unknown';
        }

        if (is_scalar($message) && '' !== (string) $message) {
            return (string) $message;
        }

        return 'unknown';
    }

    /**
     * FarazSMS expects mobiles as 09xxxxxxxxx.
     */
    private function normalizeMobile(string $mobile): string
    {
        $digits = preg_replace('/\D+/', '', $mobile) ?? '';

        if (str_starts_with($digits, '98') && 12 === strlen($digits)) {
            return '0'.substr($digits, 2);
        }

        if (str_starts_with($digits, '9') && 10 === strlen($digits)) {
            return '0'.$digits;
        }

        return $digits ?: $mobile;
    }
}
