<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Exceptions\QrScanException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ScanDocumentContentRequest;
use App\Http\Requests\Api\ScanDocumentsRequest;
use App\Http\Requests\Api\ScanRequest;
use App\Models\DemandeDocument;
use App\Models\User;
use App\Services\QrScanService;
use App\Services\ScopedDocumentScanService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ScanController extends Controller
{
    private const CONTENT_MIME_TYPES = ['application/pdf', 'image/png', 'image/jpeg'];

    public function __construct(private readonly QrScanService $scan) {}

    public function scan(ScanRequest $request): JsonResponse
    {
        try {
            return response()->json($this->scan->dossier(
                (string) $request->validated('token'),
                $request->poste()
            ));
        } catch (QrScanException $exception) {
            return $this->error($exception);
        }
    }

    /**
     * Scan avec documents filtrés selon le rôle du scanneur et son poste.
     */
    public function documents(ScanDocumentsRequest $request, ScopedDocumentScanService $scoped): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            abort(403, 'Accès non autorisé.');
        }

        try {
            return response()->json($scoped->dossier(
                (string) $request->validated('token'),
                $user,
                $request->scope()
            ));
        } catch (QrScanException $exception) {
            return $this->error($exception);
        }
    }

    /**
     * Diffuse un document autorisé pour le scanneur, sans exposer les autres pièces du dossier.
     */
    public function content(
        ScanDocumentContentRequest $request,
        ScopedDocumentScanService $scoped
    ): StreamedResponse|JsonResponse {
        $user = $request->user();

        if (! $user instanceof User) {
            abort(403, 'Accès non autorisé.');
        }

        try {
            $dossier = $scoped->dossier(
                (string) $request->validated('token'),
                $user,
                $request->scope()
            );
        } catch (QrScanException $exception) {
            return $this->error($exception);
        }

        $scoped->assertDocumentAllowed($dossier, $request->documentId());

        $document = DemandeDocument::findOrFail($request->documentId());
        $path = $document->path;

        if (! is_string($path) || $path === '' || ! Storage::disk('local')->exists($path)) {
            abort(404, 'Document introuvable.');
        }

        $mime = strtolower((string) (Storage::disk('local')->mimeType($path) ?: $document->mime));

        if (! in_array($mime, self::CONTENT_MIME_TYPES, true)) {
            abort(415, 'Format de document non pris en charge.');
        }

        $absolutePath = Storage::disk('local')->path($path);

        return response()->stream(static function () use ($absolutePath): void {
            $handle = fopen($absolutePath, 'rb');

            if ($handle === false) {
                return;
            }

            fpassthru($handle);
            fclose($handle);
        }, 200, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline; filename="'.addslashes(basename((string) $document->original_name)).'"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function error(QrScanException $exception): JsonResponse
    {
        $body = ['message' => $exception->getMessage()];

        if ($exception->reason !== null) {
            $body['reason'] = $exception->reason;
        }

        return response()->json($body, $exception->status);
    }
}
