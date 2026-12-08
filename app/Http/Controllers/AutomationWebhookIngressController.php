<?php

namespace App\Http\Controllers;

use App\Models\AutomationWebhookSource;
use App\Services\AutomationWebhookService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class AutomationWebhookIngressController extends Controller
{
    public function __invoke(Request $request, string $sourceKey, AutomationWebhookService $service)
    {
        abort_unless(Schema::hasTable('automation_webhook_sources'), 503, 'Webhook module is not installed.');
        $source = AutomationWebhookSource::query()->where('source_key', $sourceKey)->firstOrFail();
        abort_if(strlen($request->getContent()) > AutomationWebhookService::MAX_BODY_BYTES, 413);
        $service->accept(
            $source,
            $request->getContent(),
            (string) $request->header('X-Automation-Timestamp', ''),
            (string) $request->header('X-Automation-Event-Id', ''),
            (string) $request->header('X-Automation-Signature', ''),
        );

        return response()->json(['accepted' => true], 202);
    }
}
