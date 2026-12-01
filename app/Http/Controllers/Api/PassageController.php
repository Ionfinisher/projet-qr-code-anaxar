<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StorePassageEventRequest;
use App\Services\PassageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

class PassageController extends Controller
{
    public function __construct(private readonly PassageService $passages) {}

    public function store(StorePassageEventRequest $request, string $id): JsonResponse
    {
        try {
            $passage = $this->passages->recordEvent($id, $request->validated(), $request->user());
        } catch (ValidationException $exception) {
            $status = array_key_exists('passage', $exception->errors()) ? 404 : 422;

            return response()->json([
                'message' => $exception->getMessage(),
                'errors' => $exception->errors(),
            ], $status);
        }

        $isReplay = (bool) ($passage['replayed'] ?? false);
        unset($passage['replayed']);

        return response()->json(['data' => $passage], $isReplay ? 200 : 201);
    }
}
