<?php

namespace App\\Http\\Controllers\\Admin;

use App\\Http\\Controllers\\Controller;
use App\\Models\\AppSettings;
use App\\Models\\CertificateRequest;
use Illuminate\\Http\\Request;
use Illuminate\\Support\\Facades\\Storage;
use Illuminate\\Support\\Str;
use Symfony\\Component\\HttpFoundation\\StreamedResponse;

class DownloadCertificateRequestController extends Controller
{
    public function __invoke(Request $request, CertificateRequest $certificateRequest): StreamedResponse
    {
        $this->authorize('update', AppSettings::class);

        abort_unless(
            $certificateRequest->profile?->identifier === 'tech-bench-web',
            404
        );

        $disk = Storage::disk('security');
        abort_unless($disk->exists($certificateRequest->csr_path), 404);

        $contents = $disk->get($certificateRequest->csr_path);
        $filename = Str::slug($certificateRequest->common_name) ?: 'certificate-request';

        return response()->streamDownload(
            static function () use ($contents): void {
                echo $contents;
            },
            $filename.'.csr',
            ['Content-Type' => 'application/pkcs10']
        );
    }
}
