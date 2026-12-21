<?php

namespace App\Http\Controllers\Management;
use App\Facades\Errors;
use App\Http\Controllers\Api\ApiController;
use App\Http\Controllers\Controller;
use App\Http\Resources\PropertyResource;
use App\Models\Property;
use App\Queries\AppQuery;
use App\Services\PropertyService;
use App\Traits\ApiResponse;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class PropertyController extends ApiController
{

   protected PropertyService $property;


    public function __construct(PropertyService $property)
    {
        $this->property = $property;
    }

    public function normalizeNullable(string $value) {
        return in_array($value, ['null', '', 'undefined'], true) ? null : $value;
    }

    public function index(Request $request)
    {
        try{
            $user = $request->user();
            $perPage = 15;
            $perPage = min($perPage, 100); // safety cap
            $page = $request->input('page') ?? 1;
            $searchTerm = $request->term ? $this->normalizeNullable($request->term ?? 'null') : null;
             $properties = $user->properties()
                            ->with([
                                'landlord:id,email,number,name',
                                'agent:id,email,number,name',
                                'units:id,property_id,name', // load units
                                'units.tenancy' => function ($q) {
                                    $q->where('status', 'active'); // only active tenancies
                                },
                            ])
                             ->where(function ($query) use($searchTerm){
                                    if(!is_null($searchTerm)){
                                        $query->where('name', 'LIKE', "%{$searchTerm}%");
                                    }
                            })->paginate($perPage, ['*'], 'page', $page);

           
         return PropertyResource::collection($properties)->response();

        }catch(Exception $e){
            $error = $e->getMessage();
            return $this->error($error);
        }
    }

    public function recent(Request $request)
    {
        try {
            $user = $request->user();
            $properties = $user->properties()
                ->with([
                    'landlord:id,email,number,name',
                    'agent:id,email,number,name',
                    'units:id,property_id,name',
                    'units.tenancy' => function ($q) {
                        $q->where('status', 'active');
                    },
                ])
                ->where('is_deleted', false)
                ->orderByDesc('properties.created_at')
                ->limit(6)
                ->get();

            return PropertyResource::collection($properties)->response();
        } catch (Exception $e) {
            return $this->error($e->getMessage());
        }
    }

    public function show(string $id):Response
    {
        try{

        $property = AppQuery::propertyQueries()->where('id', $id)->firstOrFail();

        return response(new PropertyResource($property));

        }catch(Exception $e){
            $error = $e->getMessage();
            return $this->error($error);
        }
    }

    /**
     * Return the total amount paid to a property across its payment records.
     */
    public function revenue(string $id)
    {
        try {
            $property = Property::find($id);
            if (!$property) {
                return $this->notFound('Property not found');
            }

            $totalRevenue = $property->payments()->sum('amount_paid');

            return $this->success([
                'property_id' => $property->id,
                'total_revenue' => $totalRevenue,
            ], 'Property revenue retrieved successfully');
        } catch (Exception $e) {
            Log::error($e->getMessage());
            return $this->error($e->getMessage());
        }
    }

    /**
     * Show the form for creating a new resource.
     */
     public function create(Request $request)
    {
        try{
            $request->validate([
            'name'        => ['required', 'string', 'max:255'],
            'picture'     => ['nullable', 'string'],
            'units'        => ['required', 'integer'],
            'location'=>['nullable', 'string'],
            'water_cost'=>['nullable', 'integer'],
            'property_type'=>['nullable', 'string'],
            'deposit_required'=>['nullable', 'boolean'],
            'rent_due_date'=>['nullable', 'integer'],
            'landlord_id' => ['nullable', 'exists:users,id'],
        ]);

       
        $user = $request->user();
        $response = [];

        DB::transaction(function () use ($user, $request, &$response) {
            $isAgent = $user->role == 'agent';

            $property = Property::create([
                'name'    => $request->name,
                'picture'=>$request->picture ?? null,
                'number_of_units'=>intVal($request->units) ?? 0,
                'location'=>$request->location ?? null,
                'water_unit_cost'=>intval($request->water_cost) ?? null,
                'property_type'=>$request->property_type ?? 'residential',
                'deposit_required'=>$request->deposit_required ? filter_var($request->deposit_required, FILTER_VALIDATE_BOOL) : true,
                'rent_due_date'=>intVal($request->rent_due_date ) ?? 5
            ]);
           
            if(!$isAgent && !empty($request->landlord_id)){
                $this->property->attachUserToProperty(
                    $property->id,
                    $request->landlord_id,
                    'landlord'
                );
            }

            if($isAgent){
                $this->property->attachUserToProperty(
                    $property->id,
                    $user->id,
                    'agent'
                );
                if(!empty($request->landlord_id)){
                    $this->property->attachUserToProperty(
                        $property->id,
                        $request->landlord_id,
                        'landlord'
                    );
                }
            }
            $response = [
                'property' => $property,
            ];
        });
        return $this->success($response, 'Property Created Successfully');
        }catch(Exception $e){
            $error = $e->getMessage();
            return $this->error($error);
        }
    }

    /**
     * Store a newly created resource in storage.
     */
    public function single(Request $request, string $id)
    {
        try{
            $property = AppQuery::propertyQueries()->where('id', $id)->firstOrFail();
            $item = new PropertyResource($property);
            return response($item, 200);

        }catch(Exception $e){
            $error = $e->getMessage();
            return $this->error($error);
        }
    }

    

    /**
     * Show the form for editing the specified resource.
     */
    public function editProperty(Request $request, string $id)
    {
        try{
            $request->validate([
                'name'        => ['required', 'string', 'max:255'],
                'picture'     => ['nullable', 'string'],
                'units'        => ['required', 'integer'],
                'location'=>['nullable', 'string'],
                'water_cost'=>['nullable', 'integer'],
                'property_type'=>['nullable', 'string'],
                'deposit_required'=>['nullable', 'string'],
                'rent_due_date'=>['nullable', 'integer']
            ]);
            $property = Property::find($id);
            if(!$property){
                return $this->notFound('Property not found');
            }
            $property->update([
                'name'    => $request->name,
                'picture'=>$request->picture ?? $property->picture,
                'number_of_units'=>intVal($request->units) ?? 0,
                'location'=>$request->location ?? null,
                'water_unit_cost'=>intval($request->water_cost) ?? $property->water_unit_cost,
                'property_type'=>$request->property_type ?? 'residential',
                'deposit_required'=>filter_var($request->deposit_required, FILTER_VALIDATE_BOOL) ?? true,
                'rent_due_date'=>intVal($request->rent_due_date ) ?? $property->rent_due_date
            ]);
            return $this->success($property->fresh(), 'Property Updated succeffully');
        }catch(Exception $e){
            $error = $e->getMessage();
            return $this->error($error);
        }

        
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Property $property)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy( string $id)
    {
        try{
            
            $item = Property::find($id);
            if(!$item){
                return $this->notFound('Property not found');
            }
            $item->delete();
            return $this->success($id, 'Properties deleted');

        }catch(Exception $e){
            $error = $e->getMessage();
            return $this->error($error);
        }
    }
}
