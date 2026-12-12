<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Platform;

use App\Models\PlatformDemoRequest;
use App\Support\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class DemoRequestsController
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
            'estado' => ['sometimes', 'required', 'string', 'in:pendientes,revisadas,todas'],
            'buscar' => ['nullable', 'string', 'max:254'],
        ]);
        $query = PlatformDemoRequest::query();
        $estado = $data['estado'] ?? 'todas';
        if ($estado === 'pendientes') {
            $query->whereNull('reviewed_at');
        } elseif ($estado === 'revisadas') {
            $query->whereNotNull('reviewed_at');
        }
        $term = trim($data['buscar'] ?? '');
        if ($term !== '') {
            $pattern = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($matches) => $matches
                ->whereRaw("LOWER(colegio) LIKE LOWER(?) ESCAPE '!'", [$pattern])
                ->orWhereRaw("LOWER(correo) LIKE LOWER(?) ESCAPE '!'", [$pattern]));
        }
        $page = $query->latest()->orderByDesc('url_token')
            ->paginate(25, ['*'], 'page', $data['page'] ?? 1);

        return response()->json([
            'data' => $page->getCollection()->map(fn (PlatformDemoRequest $demo) => $demo->only([
                'url_token', 'created_at', 'colegio', 'nombre', 'cargo', 'correo', 'celular', 'estudiantes', 'reviewed_at',
            ])),
            'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function review(Request $request, string $token): JsonResponse
    {
        $demo = PlatformDemoRequest::findOrFail($token);
        $changed = PlatformDemoRequest::whereKey($token)->whereNull('reviewed_at')->update(['reviewed_at' => now()]);
        if ($changed) {
            AuditLogger::platform($request->user(), 'UPDATE', 'platform.demo.review', $demo->url_token);
        }

        return response()->json(['reviewed_at' => $demo->refresh()->reviewed_at]);
    }
}
