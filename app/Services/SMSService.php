<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class SMSService
{
    private const ENDPOINT = 'https://api.talks.africa/v1/sms/send';

    /**
     * Send one SMS and return the decoded Talks Africa response.
     */
    public function sendSms(string $to, string $message): array
    {
        Log::info('Sending SMS', [
            'to' => $to,
            'message' => $message,
        ]);

        $apiKey = config('services.talks.api_key');
        if (empty($apiKey)) {
            throw new RuntimeException('TALKS_API_KEY is not configured.');
        }

        $response = Http::withToken($apiKey)
            ->acceptJson()
            ->timeout(30)
            ->post(self::ENDPOINT, [
                'to' => $to,
                'message' => $message,
            ]);

        Log::info('SMS provider response', [
            'status' => $response->status(),
            'body' => $response->body(),
        ]);

        $response->throw();

        return $response->json() ?? ['response' => $response->body()];
    }

    /**
     * Send the same SMS to multiple recipients, returning each response keyed by number.
     *
     * @param array<int, string> $recipients
     * @return array<string, array<string, mixed>>
     */
    public function sendSmsToMany(array $recipients, string $message): array
    {
        $responses = [];

        foreach ($recipients as $recipient) {
            $responses[$recipient] = $this->sendSms($recipient, $message);
        }

        return $responses;
    }
}
