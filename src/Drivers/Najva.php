<?php

namespace HoomanMirghasemi\Sms\Drivers;

use HoomanMirghasemi\Sms\Abstracts\Driver;
use HoomanMirghasemi\Sms\Clients\NajvaClient;
use HoomanMirghasemi\Sms\Models\SmsReport;

/**
 * Najva (https://najva.com) SMS driver.
 *
 * Plain text needs a line of your own ("from"); template messages need a template approved in
 * the Najva panel. Besides the usual send() it offers sendBulk() (200 numbers per request, with
 * local ids so retries never duplicate) and status() for delivery reports.
 */
class Najva extends Driver
{
    public const STATUS_QUEUED = 1;
    public const STATUS_SCHEDULED = 2;
    public const STATUS_SENT_TO_TELECOM = 4;
    public const STATUS_LINE_ERROR = 6;
    public const STATUS_DELIVERED = 10;
    public const STATUS_UNDELIVERED = 11;
    public const STATUS_CANCELLED = 13;
    public const STATUS_BLOCKED = 14;
    public const STATUS_INVALID_ID = 100;

    protected string $from = '';

    private NajvaClient $client;

    public function __construct(protected array $settings, ?NajvaClient $client = null)
    {
        $this->from = (string) ($settings['from'] ?? '');
        $this->client = $client ?? new NajvaClient(
            $settings['base_api_url'] ?? 'https://sms.najva.com/v1',
            (string) ($settings['apiKey'] ?? ''),
        );
    }

    public function getBalance(): string
    {
        return '';
    }

    public function send(): bool
    {
        if (!$this->serviceActive) {
            parent::failedConnectToProvider();

            return false;
        }

        try {
            if ($this->message->usesTemplate()) {
                $template = $this->message->getTemplate();
                $params = $template['params'];
                $response = $this->client->lookup($this->recipient, $template['identifier'], $this->from, array_filter([
                    'token'   => str_replace(' ', '-', (string) ($params['token1'] ?? '')),
                    'token2'  => str_replace(' ', '-', (string) ($params['token2'] ?? '')),
                    'token3'  => str_replace(' ', '-', (string) ($params['token3'] ?? '')),
                    'token10' => $this->limitSpaces((string) ($params['token10'] ?? ''), 4),
                    'token20' => $this->limitSpaces((string) ($params['token20'] ?? ''), 8),
                ], fn ($value) => '' !== $value));
            } else {
                $response = $this->client->send(
                    [$this->recipient],
                    $this->message->toString(),
                    $this->from ?: null,
                    $this->localId ? [$this->localId] : null,
                );
            }

            $entry = $this->firstEntry($response);

            $this->success = true;
            $this->providerMessageId = (string) $entry['messageid'];
            $this->from = (string) ($entry['sender'] ?? $this->from);
            $this->message = (string) ($entry['message'] ?? $this->getMessage());
            $this->webserviceResponse = json_encode($response->json());
        } catch (\Throwable $exception) {
            $this->webserviceResponse = $this->client->redact($exception->getMessage());
            $this->success = false;
        }

        return parent::send();
    }

    /**
     * Send one text to many numbers, 200 per request, one local id per number.
     * Every accepted message is stored as an SmsReport row (with its provider id and local id).
     *
     * @param string[]      $recipients
     * @param string[]|null $localIds   same length and order as $recipients
     *
     * @return array<int, array{receptor: string, messageid: string, status: int, localid: ?string}> accepted entries
     *
     * @throws \RuntimeException when Najva rejects a request; earlier chunks stay sent and logged
     */
    public function sendBulk(array $recipients, string $text, ?array $localIds = null): array
    {
        if (null !== $localIds && count($localIds) !== count($recipients)) {
            throw new \InvalidArgumentException('localIds must match recipients one to one.');
        }

        $accepted = [];
        $recipients = array_values($recipients);
        $localIds = null === $localIds ? null : array_values($localIds);

        foreach (array_chunk($recipients, NajvaClient::MAX_RECEPTORS, true) as $chunk) {
            $chunkLocalIds = null === $localIds ? null : array_values(array_intersect_key($localIds, $chunk));
            try {
                $response = $this->client->send(array_values($chunk), $text, $this->from ?: null, $chunkLocalIds);
                $entries = $this->entries($response);
            } catch (\Throwable $exception) {
                throw new \RuntimeException($this->client->redact($exception->getMessage()), (int) $exception->getCode(), $exception);
            }

            foreach (array_values($entries) as $index => $entry) {
                $localId = $chunkLocalIds[$index] ?? null;
                $accepted[] = [
                    'receptor'  => (string) ($entry['receptor'] ?? ''),
                    'messageid' => (string) $entry['messageid'],
                    'status'    => (int) ($entry['status'] ?? self::STATUS_QUEUED),
                    'localid'   => $localId,
                ];
                $this->logEntry($entry, $text, $localId);
            }
        }

        return $accepted;
    }

    /**
     * Delivery status of up to 500 messages by Najva message id: [messageid => status code].
     *
     * @param string[] $messageIds
     *
     * @return array<string, int>
     */
    public function status(array $messageIds): array
    {
        $statuses = [];
        foreach ($this->entries($this->client->status($messageIds)) as $entry) {
            $statuses[(string) $entry['messageid']] = (int) $entry['status'];
        }

        return $statuses;
    }

    /**
     * @throws \RuntimeException
     */
    private function entries($response): array
    {
        if ($response->failed()) {
            throw new \RuntimeException('HTTP request failed with status: '.$response->status(), $response->status());
        }

        $result = $response->json();
        $status = $result['return']['status'] ?? null;
        if (200 !== $status) {
            throw new \RuntimeException('Najva responded with an error: '.($result['return']['message'] ?? 'unknown').' (status '.json_encode($status).')', (int) $status);
        }

        return $result['entries'] ?? [];
    }

    private function firstEntry($response): array
    {
        $entries = $this->entries($response);
        if (!isset($entries[0]['messageid'])) {
            throw new \RuntimeException('Najva responded without a message entry.');
        }

        return $entries[0];
    }

    private function logEntry(array $entry, string $text, ?string $localId): void
    {
        $report = new SmsReport();
        $report->mobile = (string) ($entry['receptor'] ?? '');
        $report->message = $text;
        $report->from = 'najva';
        $report->number = (string) ($entry['sender'] ?? $this->from);
        $report->web_service_response = json_encode($entry);
        $report->success = true;
        foreach (SmsReport::deliveryAttributes((string) $entry['messageid'], $localId, (int) ($entry['status'] ?? self::STATUS_QUEUED)) as $key => $value) {
            $report->{$key} = $value;
        }
        $report->save();
    }

    private function limitSpaces(string $text, int $maxSpaces): string
    {
        $count = substr_count($text, ' ');
        if ($count > $maxSpaces) {
            $text = strrev(preg_replace('/ /', '-', strrev($text), $count - $maxSpaces));
        }

        return $text;
    }
}
