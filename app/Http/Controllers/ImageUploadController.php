<?php

namespace App\Http\Controllers;

use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;

class ImageUploadController extends Controller
{
    public function upload(Request $request)
    {
        try{
            $request->validate([
                'file' => [
                    'required',
                    'max:10240',
                    'mimetypes:' . implode(',', config('uploads.allowed_mimetypes')),
                ],
                'folder'=>'required|string',
            ]);

            if ($request->hasFile('file')) {
                $file = $request->file('file');
                $originalName = $file->getClientOriginalName();
                $fileSizeInMB = round($file->getSize() / 1024 / 1024, 2);
                $fileSize = $file->getSize();
                $filename = Str::random(8) . '.' . $file->extension();
                $path =  Storage::disk('s3')->putFileAs($request->folder, $file, $filename);
                $baseUrl = 'https://assets.pludevelopers.co.ke/';
                return response(['message'=>'upload successful', 'code'=>0, 'data'=>$path, 'url'=>$baseUrl.$path]);

            }
            return response(['error'=>'invalid file', 'code'=>3], 400);
        }catch(Exception $e){
            $response = ['error'=>$e->getMessage(), 'code'=>3];
            return response ($response, 500);
        }
    }
}
