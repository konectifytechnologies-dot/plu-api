<?php

namespace App\Services;

use App\Models\MpesaResponse;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class MpesaService
{
    private const SANDBOX_URL = 'https://sandbox.safaricom.co.ke';

    protected string $consumerKey;
    protected string $consumerSecret;
    protected string $shortcode;
    protected string $passkey;
    protected string $callbackUrl;

    public function __construct()
    {
        $this->consumerKey =(string) config('mpesa.consumer_key');
        $this->consumerSecret = (string) config('mpesa.consumer_secret');
        $this->shortcode = (string) config('mpesa.shortcode');
        $this->passkey = (string) config('mpesa.passkey');
        $this->callbackUrl = (string) config('mpesa.callback_url');
    }

    public function getAccessToken(): string
    {
        $response = Http::withBasicAuth($this->consumerKey, $this->consumerSecret)
            ->acceptJson()
            ->get(self::SANDBOX_URL . '/oauth/v1/generate?grant_type=client_credentials');

        $response->throw();
        $token = $response->json('access_token');
        if (!is_string($token) || $token === '') {
            throw new RuntimeException('M-Pesa access token was not returned.');
        }

        return $token;
    }

    public function initiateSTK(string $number, int $amount = 1, string $accountReference = 'Rent', string $description = 'PLU'): array
    {
        $timestamp = Carbon::now('Africa/Nairobi')->format('YmdHis');
        $password = base64_encode($this->shortcode . $this->passkey . $timestamp);

        try {
            $response = Http::withToken($this->getAccessToken())
                ->acceptJson()
                ->post(self::SANDBOX_URL . '/mpesa/stkpush/v1/processrequest', [
                    'BusinessShortCode' => $this->shortcode,
                    'Password' => $password,
                    'Timestamp' => $timestamp,
                    'TransactionType' => 'CustomerPayBillOnline',
                    'Amount' => 1,//$amount,
                    'PartyA' => $number,
                    'PartyB' => $this->shortcode,
                    'PhoneNumber' => $number,
                    'CallBackURL' => $this->callbackUrl,
                    'AccountReference' => $accountReference,
                    'TransactionDesc' => $description,
                ]);

            Log::info('M-Pesa STK push response', [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            $response->throw();
            $body = $response->json();

            if (($body['ResponseCode'] ?? null) === '0') {
                MpesaResponse::create([
                    'MerchantRequestID' => $body['MerchantRequestID'] ?? null,
                    'CheckoutRequestID' => $body['CheckoutRequestID'] ?? null,
                    'ResponseCode' => $body['ResponseCode'],
                    'ResponseDescription' => $body['ResponseDescription'] ?? null,
                    'CustomerMessage' => $body['CustomerMessage'] ?? null,
                    'amount'=>$amount
                ]);
            }

            return $body;
        } catch (\Throwable $e) {
            Log::error('M-Pesa STK push failed', [
                'error' => $e->getMessage(),
                'response_body' => isset($response) ? $response->body() : null,
            ]);
            return ['error' => $e->getMessage(), 'code' => 3];
        }
    }

    public function querySTK(string $checkoutRequestId): array
    {
        $timestamp = Carbon::now('Africa/Nairobi')->format('YmdHis');
        $password = base64_encode($this->shortcode . $this->passkey . $timestamp);

        $response = Http::withToken($this->getAccessToken())
            ->acceptJson()
            ->post(self::SANDBOX_URL . '/mpesa/stkpushquery/v1/query', [
                'BusinessShortCode' => $this->shortcode,
                'Password' => $password,
                'Timestamp' => $timestamp,
                'CheckoutRequestID' => $checkoutRequestId,
            ]);

        $response->throw();
        return $response->json() ?? [];
    }
}
