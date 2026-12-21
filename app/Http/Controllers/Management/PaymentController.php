<?php

namespace App\Http\Controllers\Management;
use App\Http\Controllers\Api\ApiController;
use App\Http\Controllers\Controller;
use App\Http\Resources\InvoiceResource;
use App\Http\Resources\PaymentResource;
use App\Models\AdditionalCost;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Property;
use App\Models\Tenancy;
use App\Queries\AppQuery;
//use App\Services\MpesaService;
use App\Services\SMSService;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class PaymentController extends ApiController
{
    

    public function __construct()
    {
        
    }

   

    public function payments(Request $request)
    {
        try{
            $user = $request->user();
            $page = $request->input('page') ?? 1;
            $searchTerm = $request->input('query') ?? null;
            $year = $request->filled('year')
                ? (int) $request->input('year')
                : (int) Carbon::now()->year;
            $month = $request->input('month') ?? null;
            $perPage = 15;
            $isTenant = $user->role == 'tenant';
            $isAgent =  $user->role == 'agent';
            if($isTenant){
                $payments = AppQuery::paymentqueries()->where(['user_id'=>$user->id, 'year'=>$year])
                                                        ->where(function ($query) use ($month){
                                                            if(!is_null($month)){
                                                                $query->where('month', $month);
                                                            }
                                                        })->when($searchTerm, function ($query) use ($searchTerm) {
                                                            if(!is_null($searchTerm)){
                                                                $query->whereHas('user', function ($q) use ($searchTerm) {
                                                                    $q->where('number', $searchTerm);
                                                                });
                                                            }
                                                        })->paginate($perPage, ['*'], 'page', $page);              
                return PaymentResource::collection($payments)->response();
            }
            $properties = $isAgent ? $user->agentProperties : $user->landlordProperties;
            $ids = $properties->pluck('id');
            $payments = AppQuery::paymentqueries()->where(['year'=>$year])
                                ->whereIn('property_id', $ids)
                                ->where(function ($query) use ($month){
                                    if(!is_null($month)){
                                        $query->where('month', $month);
                                    }
                                })->when($searchTerm, function ($query) use ($searchTerm) {
                                    if(!is_null($searchTerm)){
                                        $query->whereHas('user', function ($q) use ($searchTerm) {
                                            $q->where('number', $searchTerm);
                                        });
                                    }
                                })->paginate($perPage, ['*'], 'page', $page);
            
            return PaymentResource::collection($payments)->response();


        }catch(Exception $e){
            $error = $e->getMessage();
            return $this->error($error);
        }
    }

    public function showPayment(string $id)
    {
        try {
            $payment = Payment::with(['property', 'user', 'tenancy'])->find($id);
            if (!$payment) {
                return $this->notFound('Payment not found');
            }

            return (new PaymentResource($payment))->response();
        } catch (Exception $e) {
            return $this->error($e->getMessage());
        }
    }

    public function payment(Request $request)
    {
        try{
            $data = $request->validate([
                'property_id'=>['required', 'string', 'exists:properties,id'],
                'user_id'=> ['required', 'string', 'exists:users,id'],
                'tenancy_id'=>['required', 'string', 'exists:tenancies,id'],
                'cost_id'=>['nullable', 'string', 'exists:additional_costs,id'],
                'payment_for'=>['nullable', 'string'],
                'payment_method'=>['nullable', 'string'],
                'reference_code'=>['nullable', 'string'],
                'description'=>['nullable', 'string'],
                'date'=>['nullable', 'date'],
                'amount'=>['required', 'integer', 'min:0'],
            ]);

            $property = Property::find($data['property_id']);
            $tenancy = Tenancy::with('unit')->find($data['tenancy_id']);

            if (!$tenancy || $tenancy->property_id !== $property->id) {
                return $this->error('The tenancy does not belong to this property');
            }
            if ($tenancy->user_id !== $data['user_id']) {
                return $this->error('The user does not belong to this tenancy');
            }

            $paymentFor = $data['payment_for'] ?? null;
            if (strtolower((string) $paymentFor) === 'rent') {
                // Rent is stored on the tenancy's unit, not on the property.
                $amountDue = $tenancy->unit?->rent;
                if ($amountDue === null) {
                    return $this->error('Rent could not be found for this tenancy unit');
                }
                $costId = null;
            } else {
                if (empty($data['cost_id'])) {
                    return $this->error('cost_id is required for non-rent payments');
                }

                $cost = AdditionalCost::find($data['cost_id']);
                if (!$cost || $cost->property_id !== $property->id) {
                    return $this->error('The cost does not belong to this property');
                }
                $amountDue = $cost->cost;
                $costId = $cost->id;
            }

            $amountPaid = (int) ($data['amount']);
            $payment = Payment::create([
                'property_id' => $property->id,
                'user_id' => $data['user_id'],
                'tenancy_id' => $tenancy->id,
                'cost_id' => $costId,
                'payment_method' => $data['payment_method'] ?? null,
                'reference_code' => $data['reference_code'] ?? null,
                'description' => $data['description'] ?? null,
                'date' => $data['date'] ?? Carbon::now()->toDateString(),
                'payment_type' => $paymentFor ?? 'cost',
                'amount_due' => $amountDue,
                'amount_paid' => $amountPaid,
                'balance' => max(0, (float) $amountDue - $amountPaid),
                'year' => Carbon::now()->year,
            ]);

            return $this->success($payment, 'Payment added successfully');


        }catch(Exception $e){
            $error = $e->getMessage();
            return $this->error($error);
        }
    }

    public function editPayment(Request $request, string $id)
    {
        try{
            $request->validate([
                'user_id'=> ['required', 'string'],
                'tenancy_id'=>['required', 'string'],
                'property_id'=>['required', 'string'],
                'amount_paid'=>['required', 'integer'],
                'payment_method'=>['nullable', 'string'],
                'reference_code'=>['nullable', 'string'],
                'description'=>['nullable', 'string'],
                'date'=> ['nullable', 'string']
            ]);
            $payment  = Payment::find($id);
            if(!$payment){
                return $this->notFound('Payment not found');
            }
            $payment->update([
                'user_id'=>$request->user_id,
                'tenancy_id'=>$request->tenancy_id,
                'property_id'=>$request->property_id,
                'amount_paid'=>$request->amount_paid,
                'payment_method'=>$request->payment_method,
                'reference_code'=>$request->reference_code,
                'description'=>$request->description,
                'date'=>$request->date
            ]);
            return $this->success($payment->refresh(), 'payment updated');
        }catch(Exception $e){
            $error = $e->getMessage();
            return $this->error($error);
        }
    }

    public function addCost(Request $request, string $id)
    {
        try{
            $request->validate([
                'title'=>['required', 'string'],
                'cost'=>['required', 'integer']
            ]);
            $property = Property::exists($id);
            if(!$property){
                return $this->notFound('Property not found');
            }
            $add = AdditionalCost::create([
                'title'=>$request->title,
                'cost'=>$request->cost,
                'property_id'=>$id
            ]);
            return $this->success($add, 'Added cost successfully');


        }catch(Exception $e){
            $error = $e->getMessage();
            return $this->error($error);
        }
    }

    public function deletePayment(string $id)
    {
        try{
            $payment = Payment::find($id);
            if(!$payment){
                return $this->notFound('Payment not found');
            }
            $delete = $payment->delete();
            return $this->success(['deleted'=>$delete], 'Payment Deleted');

        }catch(Exception $e){
            $error = $e->getMessage();
            return $this->error($error);
        }
    }

    public function editCost(Request $request, string $id)
    {
        try{
            $request->validate([
                'title'=>['required', 'string'],
                'cost'=>['required', 'integer'],
            ]);
            $cost = AdditionalCost::find($id);
            if(!$cost){
                return $this->notFound('Cost not found');
            }
            $cost->update([
                'title'=>$request->title,
                'cost'=>$request->cost
            ]);
            return $this->success($cost->fresh(), 'Cost updated');

        }catch(Exception $e){
            $error = $e->getMessage();
            return $this->error($error);
        }
    }

    public function propertyCosts(string $id)
    {
        try{
            $costs = AdditionalCost::where('property_id', $id)->get();
            return response($costs, 200);

        }catch(Exception $e){
            $error = $e->getMessage();
            return $this->error($error);
        }
    }

    public function invoice(string $id)
    {
        try{
            $invoice = Invoice::with([
                'items',
                'property.agent'
            ])->where('id', $id)->firstOrFail();
            $item = new InvoiceResource($invoice);
            return response($item, 200);

        }catch(Exception $e){
            $error = $e->getMessage();
            return $this->error($error);
        }
    }

   
}
