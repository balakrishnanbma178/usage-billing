<?php

namespace App\Http\Controllers;

use App\Services\UsageRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class UsageController extends Controller
{
    public function store(Request $request, UsageRecorder $recorder): JsonResponse
    {
        $data = Validator::make(
            $request->all() + ['idempotency_key' => $request->header('Idempotency-Key')],
            [
                'idempotency_key' => ['required', 'string', 'regex:/^[A-Za-z0-9_.:-]{1,64}\z/'],
                'customer_id' => ['required', 'integer', 'min:1'],
                'units' => ['required', 'integer', 'min:1', 'max:1000000000'],
                'occurred_at' => ['sometimes', 'string', 'date_format:Y-m-d\TH:i:sP,Y-m-d\TH:i:sp,Y-m-d\TH:i:s.vP,Y-m-d\TH:i:s.vp'],
            ],
            [
                'idempotency_key.required' => 'Send an Idempotency-Key header.',
                'occurred_at.date_format' => 'occurred_at must be ISO 8601 with a timezone, e.g. 2026-12-22T10:00:00+05:30.',
            ],
        )->validate();

        ['event' => $event, 'created' => $created] = $recorder->record(
            $this->merchant($request),
            (int) $data['customer_id'],
            $data['idempotency_key'],
            (int) $data['units'],
            isset($data['occurred_at']) ? CarbonImmutable::parse($data['occurred_at']) : null,
        );

        return response()->json([
            'id' => (int) $event->id,
            'customer_id' => (int) $event->customer_id,
            'units' => (int) $event->units,
            'usage_date' => $event->usage_date,
            'occurred_at' => CarbonImmutable::parse($event->occurred_at, 'UTC')->toIso8601ZuluString(),
        ], $created ? 201 : 200, ['Idempotent-Replayed' => $created ? 'false' : 'true']);
    }
}
