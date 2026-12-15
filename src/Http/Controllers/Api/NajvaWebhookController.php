<?php

namespace HoomanMirghasemi\Sms\Http\Controllers\Api;

use HoomanMirghasemi\Sms\Events\SmsDeliveryStatusUpdated;
use HoomanMirghasemi\Sms\Models\SmsReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * Najva calls this once per status change with {messageid, status} and no signature, so the
 * URL carries a secret (NAJVA_WEBHOOK_SECRET); without one configured the route does not exist.
 */
class NajvaWebhookController extends Controller
{
    public function __invoke(Request $request, string $secret): JsonResponse
    {
        $expected = (string) config('sms.drivers.najva.webhook_secret');
        if ('' === $expected || !hash_equals($expected, $secret)) {
            abort(404);
        }

        $messageId = $request->input('messageid');
        $status = $request->input('status');
        if (!is_numeric($messageId) || !is_numeric($status)) {
            return response()->json(['error' => 'invalid_payload'], 422);
        }

        if (!SmsReport::hasDeliveryColumns()) {
            return response()->json(['saved' => false]);
        }

        $reports = SmsReport::query()->where('provider_message_id', (string) (int) $messageId)->where('from', 'najva')->get();
        foreach ($reports as $report) {
            $report->update(['delivery_status' => (int) $status, 'delivery_status_at' => now()]);
            event(new SmsDeliveryStatusUpdated($report, (int) $status));
        }

        return response()->json(['saved' => $reports->isNotEmpty()]);
    }
}
