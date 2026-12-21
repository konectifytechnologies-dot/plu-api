<?php

namespace App\Http\Controllers\Management;

use Exception;
use Carbon\Carbon;
use App\Models\Repair;
use App\Models\Property;
use App\Models\RepairItem;
use Illuminate\Support\Str;
use App\Models\WaterReading;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use App\Http\Resources\ReadingResource;
use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\RepairResource;

class UtilityController extends ApiController 
{
  
     public function repairs(Request $request)
     {
        try{
            $user = $request->user();
            $isAgent =  $user->role == 'agent';
            $page = $request->input('page') ?? 1;
            $perPage = 15;
            $status = $request->input('status') ?? null;
            $properties = $isAgent ? $user->agentProperties : $user->landlordProperties;
            $ids = $properties->pluck('id');

            $repairs = Repair::with([
                            'repairitems',
                            'property:id,name',
                            'unit:id,name'
                        ])->where(function ($query)  use ($status){
                            if(!is_null($status)){
                                $query->where('status', $status);
                            }
                        })->whereIn('property_id', $ids)->paginate($perPage, ['*'], 'page', $page);
                        
            return RepairResource::collection($repairs)->response();
        }catch (Exception $e) {
            $response = ['error' => $e->getMessage(), 'code' => 3];
                Log::info($e->getMessage());
                return response($response, 500);
        }
     }

    public function showRepair(Request $request, string $id)
    {
        try {
            $user = $request->user();
            $properties = $user->role === 'agent'
                ? $user->agentProperties
                : $user->landlordProperties;

            $repair = Repair::with([
                'repairitems',
                'property:id,name',
                'unit:id,name',
            ])
                ->whereIn('property_id', $properties->pluck('id'))
                ->find($id);

            if (!$repair) {
                return $this->notFound('Repair not found');
            }

            return (new RepairResource($repair))->response();
        } catch (Exception $e) {
            $response = ['error' => $e->getMessage(), 'code' => 3];
            Log::info($e->getMessage());
            return response($response, 500);
        }
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(Request $request) 
    {
        try{
            $request->validate([
                'property_id'=>['required', 'string', 'exists:properties,id'],
                'unit_id'=>['required', 'string', 'exists:units,id'],
                'current_reading'=>['required', 'integer'],
                'previous_reading'=>['nullable', 'integer'],
            ]);
            $property = Property::find($request->property_id);
            if(!$property){
                return $this->error('Property not found');
            }
            $year = Carbon::now()->year;
            $month = Carbon::now()->month;
            $lastReading = WaterReading::where('unit_id', $request->unit_id)
                            ->orderByDesc('year')
                            ->orderByDesc('month')
                            ->first();
            $previous_reading = $request->previous_reading ?? 0;
            $previousReading = $lastReading?->current_reading ??  $previous_reading;  
            $unitsConsumed = $request->current_reading - $previousReading;
             if ($unitsConsumed < 0) {
                return $this->error('Current reading cannot be less than previous reading');
            }             
           
            $totalCost = $unitsConsumed * $property->water_unit_cost;

            $add = WaterReading::create([
                'property_id' => $request->property_id,
                'unit_id' => $request->unit_id,
                'year' => $year,
                'month' => $month,
                'previous_reading' => $previousReading,
                'current_reading' => $request->current_reading,
                'units_consumed' => $unitsConsumed,
                'amount' => $totalCost,
            ]);
            return $this->success($add, 'Water reading added');
            

        }catch (Exception $e) {
            $response = ['error' => $e->getMessage(), 'code' => 3];
                Log::info($e->getMessage());
                return response($response, 500);
        }

    }

    /**
     * Store a newly created resource in storage.
     */
    public function index(Request $request, string $id)
    {
        $validated = $request->validate([
            'month' => ['sometimes', 'integer', 'between:1,12'],
        ]);

        try{
            $month = (int) ($validated['month'] ?? Carbon::now()->month);
            $year = $request->input('year') ?? $year = Carbon::now()->year;
            $page = $request->input('page') ?? 1;
           
            $perPage =  15;
            $search = $request->input('query') ?? null;
            $readings = WaterReading::with(['property', 'unit.tenancy.user'])
                                      ->where(['property_id'=>$id, 'year'=>$year])
                                      ->where(function ($query) use ($month){
                                         if(!is_null($month)){
                                            $query->where('month', $month);
                                         }
                                       
                                      })->when($search, function ($query) use ($search) {
                                         if(!is_null($search)){
                                            $query->whereHas('unit.tenancy.user', function ($q) use ($search) {
                                                $q->where('number', $search);
                                            });
                                         }
                                      })
                                      ->paginate($perPage, ['*'], 'page', $page);
            
            return ReadingResource::collection($readings)->response();
         }catch (Exception $e) {
            $response = ['error' => $e->getMessage(), 'code' => 3];
            return response($response, 500);
        }
    }

    /**
     * Display the specified resource.
     */
    public function addRepair(Request $request)
    {
        try{
            $request->validate([
                'description'=>['required', 'string'],
                'property_id'=>['required', 'string'],
                'unit_id'=>['nullable', 'string'],
                'cost'=>['nullable', 'integer'],
            ]);
            $add = Repair::create([
                'description'=>$request->description,
                'property_id'=>$request->property_id,
                'unit_id'=>$request->unit_id,
                'repair_cost'=>(int) $request->cost ?? 0
            ]);

                
               
            return $this->success($add, 'success');
            

        }catch (Exception $e) {
            $response = ['error' => $e->getMessage(), 'code' => 3];
            return response($response, 500);
        }
    }

    public function addRepairItem(Request $request, string $id)
    {
        try{
            $validated = $request->validate([
                'name' => ['required', 'string', 'max:255'],
                'description' => ['nullable', 'string'],
                'cost' => ['required', 'numeric', 'min:0'],
                'quantity' => ['sometimes', 'integer', 'min:1'],
            ]);

            $repair = Repair::find($id);
            if (!$repair) {
                return $this->notFound('Repair not found');
            }

            $repairItem = $repair->repairitems()->create($validated + [
                'quantity' => 1,
            ]);

            return $this->success($repairItem, 'Repair item added successfully');
        }catch (Exception $e) {
            $response = ['error' => $e->getMessage(), 'code' => 3];
            return response($response, 500);
        }
    }

    public function editRepair(Request $request, string $id)
    {
        try {
            $validated = $request->validate([
                'description' => ['sometimes', 'required', 'string'],
                'property_id' => ['sometimes', 'required', 'string', 'exists:properties,id'],
                'unit_id' => ['sometimes', 'nullable', 'string', 'exists:units,id'],
                'cost' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            ]);

            if (empty($validated)) {
                return $this->error('Provide at least one field to update');
            }

            $repair = Repair::find($id);
            if (!$repair) {
                return $this->notFound('Repair not found');
            }

            if (array_key_exists('cost', $validated)) {
                $validated['repair_cost'] = $validated['cost'] ?? 0;
                unset($validated['cost']);
            }

            $repair->update($validated);

            return $this->success($repair->fresh(), 'Repair updated successfully');
        } catch (Exception $e) {
            $response = ['error' => $e->getMessage(), 'code' => 3];
            Log::info($e->getMessage());
            return response($response, 500);
        }
    }

    public function editRepairItem(Request $request, string $id)
    {
        try {
            $validated = $request->validate([
                'name' => ['sometimes', 'required', 'string', 'max:255'],
                'description' => ['sometimes', 'nullable', 'string'],
                'cost' => ['sometimes', 'required', 'numeric', 'min:0'],
                'quantity' => ['sometimes', 'required', 'integer', 'min:1'],
            ]);

            if (empty($validated)) {
                return $this->error('Provide at least one field to update');
            }

            $repairItem = RepairItem::find($id);
            if (!$repairItem) {
                return $this->notFound('Repair item not found');
            }

            $repairItem->update($validated);

            return $this->success($repairItem->fresh(), 'Repair item updated successfully');
        } catch (Exception $e) {
            $response = ['error' => $e->getMessage(), 'code' => 3];
            Log::info($e->getMessage());
            return response($response, 500);
        }
    }

    
    public function updateStatus(Request $request, string $id)
    {
        try{
            $request->validate(['status'=> ['required', 'string']]);
            $repair = Repair::find($id);
            if(!$repair){
                return $this->notFound('Repair not found');
            }
            $repair->update([
                'status'=>$request->status
            ]);
            return $this->success($repair->fresh(), 'Repair updated successfully');

        }catch (Exception $e) {
            $response = ['error' => $e->getMessage(), 'code' => 3];
            return response($response, 500);
        }
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        $validated = $request->validate([
            'unit_id' => ['required', 'string', 'exists:units,id'],
            'current_reading' => ['required', 'numeric', 'min:0'],
            'previous_reading' => ['required', 'numeric', 'min:0'],
        ]);

        try {
            $waterReading = WaterReading::with('property')->find($id);
            if (!$waterReading) {
                return $this->notFound('Water reading not found');
            }

            if ($waterReading->unit_id !== $validated['unit_id']) {
                return $this->error('The unit does not match this water reading');
            }

            $unitsConsumed = $validated['current_reading'] - $validated['previous_reading'];
            if ($unitsConsumed < 0) {
                return $this->error('Current reading cannot be less than previous reading');
            }

            $waterReading->update([
                'previous_reading' => $validated['previous_reading'],
                'current_reading' => $validated['current_reading'],
                'units_consumed' => $unitsConsumed,
                'amount' => $unitsConsumed * ($waterReading->property->water_unit_cost ?? 0),
            ]);

            return $this->success($waterReading->fresh(), 'Water reading updated');
        } catch (Exception $e) {
            $response = ['error' => $e->getMessage(), 'code' => 3];
            Log::info($e->getMessage());
            return response($response, 500);
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(WaterReading $waterReading)
    {
        //
    }
}
