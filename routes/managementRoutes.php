<?php

use \App\Http\Controllers\Management\PropertyController;
use App\Http\Controllers\Management\UnitController;
use App\Http\Controllers\Management\UtilityController;
use App\Http\Controllers\Management\PaymentController;
use App\Http\Controllers\Management\InvoiceController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::post('/sms', [PaymentController::class, 'smsid']);
Route::get('/all-tenants', [UnitController::class, 'alltenants']);
Route::get('/invoice/{id}', [InvoiceController::class, 'show']);
Route::post('/invoice/{id}/payment', [InvoiceController::class, 'invoicepayment']);
Route::post('/invoice/{id}/payment/status', [InvoiceController::class, 'checkPayment']);
Route::post('/invoice/{id}/payment/confirm', [InvoiceController::class, 'checkPayment']);
Route::get('/payment/{id}', [PaymentController::class, 'showPayment']);
//Route::post('/mpesa/payment', [PaymentController::class, 'stkPush']);
Route::get('/property/revenue/{id}', [PropertyController::class, 'revenue']);

Route::middleware(['auth:sanctum', 'throttle:authenticated'])->group(function () {
    Route::get('/invoices', [InvoiceController::class, 'index']);
    Route::get('/properties', [PropertyController::class, 'index']);
    Route::get('/recent/properties', [PropertyController::class, 'recent']);
    Route::get('/property/{id}', [PropertyController::class, 'show']);
    Route::post('/property', [PropertyController::class, 'create']);
    Route::patch('/property/{id}', [PropertyController::class, 'editProperty']);
    Route::delete('/delete/property/{id}', [PropertyController::class, 'destroy']); 
    

    Route::get('/property/units/{id}', [UnitController::class, 'propertyUnits']);
    Route::get('/property/vacant-units/{id}', [UnitController::class, 'vacantPropertyUnits']);

    Route::get('/tenants', [UnitController::class, 'tenants']);
    Route::post('/unit', [UnitController::class, 'create']);
    Route::patch('/unit/{id}', [UnitController::class, 'edit']);
    Route::post('/tenant', [UnitController::class, 'addTenant']);
    Route::patch('/tenant/{id}', [UnitController::class, 'updateTenant']);
    Route::delete('/vacate/tenant/{id}', [UnitController::class, 'vacateTenant']);
    Route::get('/property/tenants/{id}', [UnitController::class, 'propertyTenants']);
    

    Route::post('/utility', [UtilityController::class, 'create']);
    Route::patch('/utility/{id}', [UtilityController::class, 'update']);
    Route::get('/property/readings/{id}', [UtilityController::class, 'index']);
    

    Route::post('/property/cost/{id}', [PaymentController::class, 'addCost']);
    Route::patch('/property/cost/{id}', [PaymentController::class, 'editCost']);
    Route::get('/property/costs/{id}', [PaymentController::class, 'propertyCosts']);

    Route::post('/repair', [UtilityController::class, 'addRepair']);
    Route::get('/repairs', [UtilityController::class, 'repairs']);
    Route::get('/repair/{id}', [UtilityController::class, 'showRepair']);
    Route::post('/repair/item/{id}', [UtilityController::class, 'addRepairItem']);
    Route::patch('/repair/{id}', [UtilityController::class, 'editRepair']);
    Route::patch('/repair/item/{id}', [UtilityController::class, 'editRepairItem']);
    Route::patch('/repair/status/{id}', [UtilityController::class, 'updateStatus']);

    Route::get('/payments', [PaymentController::class, 'payments']);
    
    Route::post('/payment', [PaymentController::class, 'payment']);
    Route::patch('/payment/{id}', [PaymentController::class, 'editPayment']);
    Route::delete('/payment/{id}', [PaymentController::class, 'deletePayment']);
    
    
    
    //Route::get('me', [AuthController::class, 'me']);
});




