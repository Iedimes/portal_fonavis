<?php

namespace App\Http\Controllers\Admin;

use Brackets\Media\Http\Controllers\FileUploadController as BaseFileUploadController;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MediaFileUploadController extends BaseFileUploadController
{
    /**
     * Guarda el archivo subido conservando su nombre original en el disco 'uploads'.
     *
     * @param Request $request
     * @throws AuthorizationException
     * @return JsonResponse
     */
    public function upload(Request $request): JsonResponse
    {
        $this->authorize('admin.upload');

        if ($request->hasFile('file')) {
            $file = $request->file('file');
            $originalName = $file->getClientOriginalName();
            $file->storeAs('', $originalName, ['disk' => 'uploads']);

            return response()->json(['path' => $originalName], 200);
        }

        return response()->json(trans('brackets/media::media.file.not_provided'), 422);
    }
}
