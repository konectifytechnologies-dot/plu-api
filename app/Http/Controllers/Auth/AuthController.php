<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Api\ApiController;
use Exception;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;
use App\Http\Resources\LandlordResource;
use App\Http\Resources\PropertyResource;
use App\Http\Resources\TenantResource;
use App\Http\Resources\UserResource;
use App\Models\Tenancy;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use sirajcse\UniqueIdGenerator\UniqueIdGenerator;

class AuthController extends ApiController
{
    public function testidgenerator()
    {
        $id = UniqueIdGenerator::generate(['table' => 'users', 'length' => 6]);
        return response(['id'=>$id]);
    }
    public function normalizeNullable(string $value) {
        return in_array($value, ['null', '', 'undefined'], true) ? null : $value;
    }

    public function landlords(Request $request)
    {
        try{
        $term = $request->term ? $this->normalizeNullable($request->term ?? 'null') : null;
        $page = $request->input('page') ?? 1;
        $is_active = $request->input('is_active') ?? false;
        $perPage = 10;
        $user = $request->user();
        if($user->role !== 'agent'){
            return $this->unauthorized('You do not have permision to do so');
        }

        $items = User::with([
            'agent:id,email,name,number',
            'landlordProperties:id,name'
        ])->where(['agent_id'=>$user->id, 'is_deleted'=>false])
        ->where(function ($query) use($term){
            if(!is_null($term)){
                $query->where('name', 'LIKE', "%{$term}%");
            }
        })->paginate($perPage, ['*'], 'page', $page);
        return LandlordResource::collection($items)->response();
        }catch(Exception $e){
            $error = $e->getMessage();
            return $this->error($error);
        }
    }

    public function recentLandlords(Request $request)
    {
        try {
            $user = $request->user();
            if ($user->role !== 'agent') {
                return $this->unauthorized('You do not have permision to do so');
            }

            $items = User::with([
                'agent:id,email,name,number',
                'landlordProperties:id,name',
            ])
                ->where('agent_id', $user->id)
                ->where('is_deleted', false)
                ->orderByDesc('created_at')
                ->limit(6)
                ->get();

            return LandlordResource::collection($items)->response();
        } catch (Exception $e) {
            return $this->error($e->getMessage());
        }
    }

    public function tenants(Request $request)
    {
        try {
            $user = $request->user();
            $page = $request->input('page') ?? 1;
            $propertyId = $request->input('property_id');
            $term = $request->term
                ? $this->normalizeNullable($request->term)
                : null;
            $perPage = 10;

            $properties = $user->role === 'agent'
                ? $user->agentProperties
                : $user->landlordProperties;
            $propertyIds = $properties->pluck('id');

            $items = Tenancy::with([
                'user' => function ($query) {
                    $query->where('is_deleted', false);
                },
                'property:id,name',
                'unit:id,name,rent',
            ])
                ->whereIn('property_id', $propertyIds)
                ->when($propertyId, function ($query) use ($propertyId) {
                    $query->where('property_id', $propertyId);
                })
                ->where('status', 'active')
                ->whereHas('user', function ($query) use ($term) {
                    $query->where('is_deleted', false)
                        ->when($term, function ($userQuery) use ($term) {
                            $userQuery->where('name', 'LIKE', "%{$term}%");
                        });
                })
                ->paginate($perPage, ['*'], 'page', $page);

            return TenantResource::collection($items)->response();
        } catch (Exception $e) {
            return $this->error($e->getMessage());
        }
    }

     public function show(Request $request)
    {
        $user = $request->user();
        $agent = User::where('id', $user->id)
            ->whereIn('role', ['landlord', 'agent'])
            ->with([
                'agentProperties.units.tenancy.user', // tenants
                'agentProperties',
                'landlordProperties',
                'landlords'
            ])
            ->firstOrFail();

        $properties = $agent->role == 'agent' ? $agent->agentProperties : $agent->landlordProperties;
        $landlords = $agent->role == 'agent' ? $agent->landlords : null;

        // ---- Counts ----
        $totalProperties = $properties->count();

        $totalUnits = $properties->sum(fn ($property) =>
            $property->units->count()
        );

        $totalTenants = $properties->sum(fn ($property) =>
            $property->units->filter(fn ($unit) =>
                $unit->tenancy !== null
            )->count()
        );

        // Unique landlords across all properties
        $totalLandlords = !is_null('landlords') ? $landlords->count() : null;

        return response([
            'agent' => new UserResource($agent),
            'stats' => [
                'total_properties' => $totalProperties,
                'total_landlords'  => $totalLandlords,
                'total_units'      => $totalUnits,
                'total_tenants'    => $totalTenants,
            ],
            //'properties'=>PropertyResource::collection($properties)
        ]);
    }
    


    public function register(Request $request)
    {
         $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users'],
            'number'=>['required', 'string', 'max:12', 'unique:users'],
            'role'=>['required', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'min:8', 'confirmed'],
         ]);
         $password = $request->password ?? Str::password(8);
         $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'number'=>$request->number,
            'role'=>$request->role,
            'password' => Hash::make($password),
        ]);

         $token = $user->createToken('auth-token')->plainTextToken;
         $response = [
            'message'=>'Account Created Sucessfully',
            'user'=>new UserResource($user),
            'token'=>$token
         ];
        return response($response);
        

        /*return response($request->all());*/
    }

    /**
     * Store a newly created resource in storage.
     */

  

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'login' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8' ],
        ]);
        $column = filter_var($credentials['login'], FILTER_VALIDATE_EMAIL) !== false ? 'email' : 'number';
        $user = User::where($column, $credentials['login'])->first();

        
        if (! $user || ! Hash::check($credentials['password'], $user->password)) {
            return response(['error'=>"Incorrect password or email", 'code'=>3], 422 );
        }

        $token = $user->createToken('auth-token')->plainTextToken;

        return response([
            'message'=>'Login successful',
            'code'=>0,
            'user' => new UserResource($user),
            'token' => $token,
        ]);
    }

    public function logout(Request $request)
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response([
            'message' => 'Successfully logged out'
        ], 204); // Use 204 No Content for a successful logout response
    }

    /**
     * Display the specified resource.
     */
    public function me(Request $request)
    {
        try{
            $user = $request->user();

            if(!$user || $user == 'undefined'){
                return response(['error'=>'User Unauthenticated', 'code'=>3]);
            }
            $data = new UserResource($user);
            return response($data, 200);

        }catch(Exception $e){
            $error = $e->getMessage();
            return $this->error($error);
        }
        //return $this->success(new UserResource($request->user()));
    }
    /**
     * Update the specified resource in storage.
     */
    public function addLandlord(Request $request, User $user)
    {
        try{
         $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'string', 'email', 'max:255', 'unique:users'],
            'number'=>['required', 'string', 'max:12', 'unique:users'],
            'additional_data'=>['nullable', 'array'],
         ]);
        $user = $request->user();
            if($user->role !== 'agent'){
                return $this->unauthorized('Cannot add landlord: You do not have permision to do so');
        }
         $password = Str::password(8);

         $add = [
            'name' => $request->name,
            'email' => $request->email ?? null,
            'number'=>$request->number,
            'role'=>'landlord',
            'agent_id'=>$user->id,
            'password' => Hash::make($password),
            'additional_data'=>$request->additional_data ?? null
        ];
        $addedUser = User::create($add);
        return $this->success($addedUser, 'Landlord created successfully');
        }catch(Exception $e){
            $error = $e->getMessage();
            return $this->error($error);
        }
    }

    public function editUser(Request $request, string $id)
    {
        try{
        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'string', 'email', 'max:255'],
            'number'=>['required', 'string', 'max:12']
         ]);
        $user = User::find($id);
        if(!$user){
            return $this->notFound('user not found');
        }
        $user->update([
            'name'=>$request->name,
            'email'=>$request->email ?? null,
            'number'=>$request->number
        ]);
        return $this->success($user->fresh(), 'User updated successfully');
        }catch(Exception $e){
            $error = $e->getMessage();
            return $this->error($error);
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request, string $id)
    {
        try {
            $actor = $request->user();
            $target = User::find($id);
            if (!$target) {
                return $this->notFound('User not found');
            }

            if ($target->role === 'tenant') {
                $authorized = $actor->role === 'agent'
                    || ($actor->role === 'landlord' && Tenancy::where('user_id', $target->id)
                        ->where('status', 'active')
                        ->whereIn('property_id', $actor->landlordProperties()->select('properties.id'))
                        ->exists());

                if (!$authorized) {
                    return $this->unauthorized('You do not have permission to delete this tenant');
                }
            } elseif ($target->role === 'landlord') {
                if ($actor->role !== 'agent' || $target->agent_id !== $actor->id) {
                    return $this->unauthorized('Only the assigned agent can delete this landlord');
                }
            } else {
                return $this->unauthorized('You do not have permission to delete this user');
            }

            $target->delete();

            return $this->success(null, ucfirst($target->role) . ' deleted successfully');
        } catch (Exception $e) {
            return $this->error($e->getMessage());
        }
    }
}
