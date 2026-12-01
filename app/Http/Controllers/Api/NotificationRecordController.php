<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class NotificationRecordController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        abort_unless(tenancy()->initialized, 404);
        $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);
        $records = $this->records($request)->paginate(20);

        return response()->json([
            'data' => $records->getCollection()->map($this->present(...)),
            'meta' => ['current_page' => $records->currentPage(), 'last_page' => $records->lastPage(), 'total' => $records->total()],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function preview(Request $request): array
    {
        return $this->records($request)->limit(3)->get()->map($this->present(...))->all();
    }

    private function records(Request $request): Builder
    {
        return DB::table('user_notification_records')->where('user_id', $request->user()->getKey())
            ->orderByDesc('created_at')->orderByDesc('url_token');
    }

    private function present(object $row): array
    {
        return [
            'token' => $row->url_token, 'variant' => $row->variant, 'event' => $row->event,
            'subject' => $row->subject, 'message' => $row->message,
            'created_at' => Carbon::parse($row->created_at)->toISOString(),
        ];
    }
}
