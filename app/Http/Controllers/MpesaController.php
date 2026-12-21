<?php

namespace App\Http\Controllers;

use App\Models\MpesaCallBack;
use App\Models\MpesaError;
use App\Models\Mpesamsgs;
use App\Models\MpesaResponse;
use App\Models\User;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class MpesaController extends Controller
{
    public function addCallBacks(Request $request)
    {
        $payload = $request->json()->all();
        $callback = data_get($payload, 'Body.stkCallback');

        if (!is_array($callback)
            || empty($callback['MerchantRequestID'])
            || empty($callback['CheckoutRequestID'])
            || !array_key_exists('ResultCode', $callback)) {
            return response()->json(['ResultCode' => 1, 'ResultDesc' => 'Invalid callback payload'], 400);
        }

        $merchantRequestId = (string) $callback['MerchantRequestID'];
        $checkoutRequestId = (string) $callback['CheckoutRequestID'];
        $resultCode = (string) $callback['ResultCode'];
        $resultDescription = (string) ($callback['ResultDesc'] ?? '');
        $metadata = collect(data_get($callback, 'CallbackMetadata.Item', []))
            ->filter(fn ($item) => isset($item['Name']))
            ->mapWithKeys(fn ($item) => [$item['Name'] => $item['Value'] ?? null]);
        $phone = isset($metadata['PhoneNumber']) ? (string) $metadata['PhoneNumber'] : null;
        $user = $phone ? User::where('number', $this->removeKenyanCountryCode($phone))->first() : null;

        try {
            DB::transaction(function () use ($payload, $checkoutRequestId, $user, $merchantRequestId, $resultCode, $resultDescription, $metadata, $phone) {
                MpesaCallBack::updateOrCreate(
                    ['CheckoutRequestID' => $checkoutRequestId],
                    ['user_id' => $user?->id, 'callback_json' => $payload]
                );

                $response = MpesaResponse::where('CheckoutRequestID', $checkoutRequestId)
                    ->where('MerchantRequestID', $merchantRequestId)->first();

                if (!$response) {
                    Log::warning('Received M-Pesa callback with no matching STK request', [
                        'MerchantRequestID' => $merchantRequestId,
                        'CheckoutRequestID' => $checkoutRequestId,
                    ]);
                    return;
                }

                $response->update([
                    'ResponseCode' => $resultCode,
                    'ResponseDescription' => $resultDescription,
                    'amount' => $metadata['Amount'] ?? $response->amount,
                    'MpesaReceiptNumber' => $metadata['MpesaReceiptNumber'] ?? null,
                    'TransactionDate' => $metadata['TransactionDate'] ?? null,
                    'PhoneNumber' => $phone,
                    'status' => $resultCode === '0' ? 'paid' : 'pending',
                ]);
            });
        } catch (Exception $e) {
            Log::error('Failed to persist M-Pesa callback', ['error' => $e->getMessage()]);
            return response()->json(['ResultCode' => 1, 'ResultDesc' => 'Callback processing failed'], 500);
        }

        // Safaricom expects this acknowledgement after the callback is accepted.
        return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    }

    public function removeKenyanCountryCode(?string $phone): ?string
    {
        if (!$phone) {
            return null;
        }

        // Remove spaces, dashes, etc.
        $phone = preg_replace('/[^0-9]/', '', $phone);

        // If starts with 254 and is valid length (12 digits)
        if (preg_match('/^254\d{9}$/', $phone)) {
            return '0' . substr($phone, 3);
        }

        return $phone;
    }

    public function insertMpesaErrors(string $MerchantRequestID, string $CheckoutRequestID, string $ResultCode, string $ResultDesc)
    {
        try{
            $add = MpesaError::create([
                'MerchantRequestID'=>$MerchantRequestID,
                'CheckoutRequestID'=>$CheckoutRequestID,
                'ResponseCode'=>$ResultCode,
                'ResponseDescription'=>$ResultDesc
            ]);
            return $add;

        }catch(Exception $e){
            $response = ['error'=>$e->getMessage(), 'code'=>3];
            return response ($response, 500);
        }
    }

}
