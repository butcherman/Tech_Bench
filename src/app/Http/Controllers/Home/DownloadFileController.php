<?php

namespace App\Http\Controllers\Home;

use App\Actions\Misc\ValidateFileForDownload;
use App\Http\Controllers\Controller;
use App\Models\FileUpload;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DownloadFileController extends Controller
{
    /**
     * Attempt to download the selected file
     */
    public function __invoke(
        Request $request,
        ValidateFileForDownload $svc,
        FileUpload $file,
        string $fileName
    ): StreamedResponse {
        Log::info('Download request received', [
            'request_id' => $request->header('X-Request-ID'),
            'file_id' => $file->file_id,
            'file_name' => $fileName,
            'disk' => $file->disk,
            'user_id' => $request->user()?->getKey(),
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        // Make sure user is allowed to download file
        $svc($file, $fileName, $request->user());

        $path = $file->folder.DIRECTORY_SEPARATOR.$file->hash_name;

        Log::info('Download validation successful', [
            'file_id' => $file->file_id,
            'disk' => $file->disk,
            'file_exists' => $file->fileExists(),
        ]);

        return Storage::disk($file->disk)->download($path, $fileName);
    }
}
