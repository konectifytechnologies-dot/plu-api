<?php

namespace App\Http\Controllers\Management;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\InvoiceResource;
use App\Models\Invoice;
use App\Models\MpesaResponse;
use App\Models\Payment;
use App\Models\Tenancy;
use App\Services\MpesaService;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class InvoiceController extends ApiController
{
    public function index(Request $request)
    {
        $data = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'query' => ['sometimes', 'nullable', 'string'],
            'status' => ['sometimes', 'nullable', 'in:all,paid,pending'],
        ]);

        try {
            $user = $request->user();
            $page = (int) ($data['page'] ?? 1);
            $search = trim((string) ($data['query'] ?? ''));
            $role = strtolower((string) $user->role);

            $invoiceQuery = Invoice::with(['items', 'user', 'property.agent']);
            if ($role === 'tenant') {
                $invoiceQuery->where('user_id', $user->id);
            } elseif ($role === 'landlord') {
                $propertyIds = $user->landlordProperties()->pluck('properties.id');
                $invoiceQuery->whereIn('property_id', $propertyIds);
            } elseif ($role === 'agent') {
                $propertyIds = $user->agentProperties()->pluck('properties.id');
                $invoiceQuery->whereIn('property_id', $propertyIds);
            } else {
                $invoiceQuery->whereRaw('1 = 0');
            }

            $invoices = $invoiceQuery
                ->when(
                    !empty($data['status']) && $data['status'] !== 'all',
                    fn ($query) => $query->where('status', $data['status'])
                )
                ->when($search !== '', function ($query) use ($search) {
                    $query->where(function ($searchQuery) use ($search) {
                        $searchQuery->where('invoice_number', 'like', '%' . $search . '%')
                            ->orWhereHas('property', fn ($propertyQuery) =>
                                $propertyQuery->where('name', 'like', '%' . $search . '%'))
                            ->orWhereHas('user', fn ($userQuery) =>
                                $userQuery->where('name', 'like', '%' . $search . '%'));
                    });
                })
                ->latest('created_at')
                ->paginate(15, ['*'], 'page', $page);

            return InvoiceResource::collection($invoices)->response();
        } catch (Exception $e) {
            return $this->error($e->getMessage());
        }
    }

    public function show(string $id)
    {
        try {
            $invoice = Invoice::with(['items', 'user', 'property.agent'])->where('invoice_number', $id)->firstOrFail();

            if (!$invoice) {
                return $this->notFound('Invoice not found');
            }

            return response(new InvoiceResource($invoice), 200);
        } catch (Exception $e) {
            return $this->error($e->getMessage());
        }
    }

    public function invoicepayment(Request $request, string $id, MpesaService $mpesa)
    {
        $data = $request->validate([
            'phone_number' => ['required', 'string'],
        ]);

        try {
            $phoneNumber = $this->formatPhoneNumber($data['phone_number']);
            $invoice = Invoice::where('id', $id)->firstOrFail();
            // Query the hasMany relation explicitly. This avoids relying on a potentially
            // shadowed/stale `items` attribute on the invoice model.
            $invoiceItems = $invoice->items()->get();
            $amount = (int) ceil($invoiceItems->sum(function ($item) {
                return ($item->total ?? 0) * ($item->quantity ?? 1);
            }));

            if ($amount < 1) {
                return $this->error('Invoice amount must be greater than zero');
            }

            return response($mpesa->initiateSTK(
                $phoneNumber,
                $amount,
                $invoice->invoice_number,
                'Invoice payment'
            ));
        } catch (Exception $e) {
            return $this->error($e->getMessage());
        }
    }

    public function checkPayment(Request $request, string $id, MpesaService $mpesa)
    {
        $data = $request->validate([
            'checkout_request_id' => ['required', 'string'],
        ]);

        try {
            $invoice = Invoice::whereKey($id)->firstOrFail();
            $invoiceItems = $invoice->items()->get()->toArray();
            $payment = MpesaResponse::where('CheckoutRequestID', $data['checkout_request_id'])->firstOrFail();

            // A saved successful callback is definitive and avoids a redundant Safaricom request.
            if ($payment->status === 'paid') {
                $registeredPayment = $this->registerSuccessfulInvoicePayment($invoice, $payment, $invoiceItems);
                $invoice->update(['status'=>'paid']);
                return response()->json([
                    'successful' => true,
                    'status' => 'paid',
                    'checkout_request_id' => $payment->CheckoutRequestID,
                    'receipt_number' => $payment->MpesaReceiptNumber,
                    'payment_id' => $registeredPayment->id,
                ]);
            }

            // The callback may already have reported a terminal failure.
            if ((string) $payment->ResponseCode !== '0') {
                return response()->json([
                    'successful' => false,
                    'status' => 'failed',
                    'checkout_request_id' => $payment->CheckoutRequestID,
                    'result_code' => $payment->ResponseCode,
                    'message' => $payment->ResponseDescription,
                ]);
            }

            $result = $mpesa->querySTK($payment->CheckoutRequestID);
            $hasResult = array_key_exists('ResultCode', $result) && $result['ResultCode'] !== null;
            $successful = $hasResult && (string) $result['ResultCode'] === '0';
            $failed = $hasResult && !$successful;

            if ($successful) {
                $payment->update([
                    'status' => 'paid',
                    'ResponseCode' => (string) ($result['ResponseCode'] ?? $payment->ResponseCode),
                    'ResponseDescription' => $result['ResultDesc'] ?? $payment->ResponseDescription,
                ]);
                $registeredPayment = $this->registerSuccessfulInvoicePayment($invoice, $payment->fresh(), $invoiceItems);
                $invoice->update(['status'=>'paid']);
            } else {
                $registeredPayment = null;
            }

            return response()->json([
                'successful' => $successful,
                'status' => $successful ? 'paid' : ($failed ? 'failed' : 'pending'),
                'checkout_request_id' => $payment->CheckoutRequestID,
                'result_code' => $result['ResultCode'] ?? null,
                'payment_id' => $registeredPayment?->id,
                'message' => $result['ResultDesc'] ?? $result['ResponseDescription']
                    ?? ($failed ? 'Safaricom reported that the payment was not completed.' : 'Payment is still being processed.'),
            ]);
        } catch (Exception $e) {
            return $this->error($e->getMessage());
        }
    }

    private function registerSuccessfulInvoicePayment(Invoice $invoice, MpesaResponse $mpesaResponse, array $invoiceItems): Payment
    {
        return DB::transaction(function () use ($invoice, $mpesaResponse, $invoiceItems) {
            $referenceCode = $mpesaResponse->MpesaReceiptNumber ?: $mpesaResponse->CheckoutRequestID;
            $existingPayment = Payment::where('reference_code', $referenceCode)->first();
            if ($existingPayment) {
                return $existingPayment;
            }

            $tenancy = Tenancy::where('user_id', $invoice->user_id)
                ->where('property_id', $invoice->property_id)
                ->where('unit_id', $invoice->unit_id)
                ->where('status', 'active')
                ->firstOrFail();

            $amountDue = (int) ceil(collect($invoiceItems)->sum(
                fn ($item) => ($item['total'] ?? 0) * ($item['quantity'] ?? 1)
            ));
            $amountPaid = (int) ($mpesaResponse->amount ?? $amountDue);
            $date = Carbon::now('Africa/Nairobi')->toDateString();
            if ($mpesaResponse->TransactionDate) {
                $parsedDate = Carbon::createFromFormat('YmdHis', (string) $mpesaResponse->TransactionDate);
                if ($parsedDate !== false) {
                    $date = $parsedDate->toDateString();
                }
            }

            return Payment::create([
                'property_id' => $invoice->property_id,
                'user_id' => $invoice->user_id,
                'tenancy_id' => $tenancy->id,
                'cost_id' => null,
                'payment_method' => 'M-Pesa',
                'reference_code' => $referenceCode,
                'description' => 'Invoice payment ' . $invoice->invoice_number,
                'date' => $date,
                'payment_type' => 'rent',
                'amount_due' => $amountDue,
                'amount_paid' => $amountPaid,
                'items' => $invoiceItems,
                'year' => Carbon::parse($date)->year,
            ]);
        });
    }

    private function formatPhoneNumber(string $phoneNumber): string
    {
        $phoneNumber = preg_replace('/[\s().-]+/', '', trim($phoneNumber));
        if (str_starts_with($phoneNumber, '+')) {
            $phoneNumber = substr($phoneNumber, 1);
        }

        if (preg_match('/^0([17][0-9]{8})$/', $phoneNumber, $matches)) {
            $phoneNumber = '254' . $matches[1];
        } elseif (preg_match('/^([17][0-9]{8})$/', $phoneNumber, $matches)) {
            $phoneNumber = '254' . $matches[1];
        }

        if (!preg_match('/^254[17][0-9]{8}$/', $phoneNumber)) {
            throw new \InvalidArgumentException('Enter a valid Kenyan mobile number.');
        }

        return $phoneNumber;
    }
}
