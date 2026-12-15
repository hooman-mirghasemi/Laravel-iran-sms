<?php

namespace HoomanMirghasemi\Sms\Clients;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Thin wrapper over the Najva SMS web service (https://sms.najva.com/v1/{API-KEY}/...).
 * The api key is part of the URL, so callers must never log a request URL.
 */
class NajvaClient
{
    /** Najva accepts at most this many receptors in one send request. */
    public const MAX_RECEPTORS = 200;

    protected PendingRequest $http;

    public function __construct(string $baseApiUrl, protected string $apiKey)
    {
        $this->http = Http::baseUrl(rtrim($baseApiUrl, '/').'/'.$apiKey)
            ->acceptJson()
            ->timeout(20);
    }

    /**
     * @param string[]      $receptors up to MAX_RECEPTORS numbers
     * @param string[]|null $localIds  one per receptor; Najva never sends the same local id twice
     */
    public function send(array $receptors, string $message, ?string $sender = null, ?array $localIds = null): Response
    {
        return $this->http->get('sms/send.json', array_filter([
            'receptor' => implode(',', $receptors),
            'message'  => $message,
            'sender'   => $sender,
            'localid'  => $localIds ? implode(',', $localIds) : null,
        ], fn ($value) => null !== $value && '' !== $value));
    }

    /**
     * Send with a template approved in the Najva panel.
     */
    public function lookup(string $receptor, string $template, string $sender, array $tokens): Response
    {
        return $this->http->get('verify/lookup.json', array_merge([
            'receptor' => $receptor,
            'template' => $template,
            'sender'   => $sender,
        ], $tokens));
    }

    /**
     * Delivery status of up to 500 messages by Najva message id.
     *
     * @param string[] $messageIds
     */
    public function status(array $messageIds): Response
    {
        return $this->http->get('sms/status.json', ['messageid' => implode(',', $messageIds)]);
    }

    /**
     * Delivery status of up to 500 messages by the local id given when sending.
     *
     * @param string[] $localIds
     */
    public function statusByLocalId(array $localIds): Response
    {
        return $this->http->get('sms/statuslocalmessageid.json', ['localid' => implode(',', $localIds)]);
    }

    /**
     * Remove the api key from text that may contain the request URL.
     */
    public function redact(string $text): string
    {
        return '' === $this->apiKey ? $text : str_replace($this->apiKey, '***', $text);
    }
}
