<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use ZuvoSign\Exception\SignatureVerificationException;
use ZuvoSign\Model\EnvelopeCompletedEvent;
use ZuvoSign\Model\EnvelopeDeclinedEvent;
use ZuvoSign\Webhooks;

/**
 * POST /zuvosign/webhooks: checks the signature on the raw body before anything else.
 */
class ZuvoSignWebhookController extends Controller
{
    public function __invoke(Request $request): Response
    {
        try {
            $event = Webhooks::verify(
                $request->getContent(), // the raw body, never $request->all()
                $request->header('ZuvoSign-Signature'),
                (string) config('zuvosign.webhook_secret'),
            );
        } catch (SignatureVerificationException) {
            abort(400);
        }

        // The same event can arrive more than once: handle each id once.
        if (!Cache::add('zuvosign-event:' . $event->getId(), true, now()->addDays(4))) {
            return response()->noContent();
        }

        if ($event instanceof EnvelopeCompletedEvent) {
            Log::info('Envelope signed by everyone', ['envelope' => $event->data->envelope->id]);
            // For example: dispatch a job that downloads the signed file with app(ZuvoSign::class).
        } elseif ($event instanceof EnvelopeDeclinedEvent) {
            Log::info('Envelope declined', ['envelope' => $event->data->envelope->id]);
        }

        return response()->noContent();
    }
}
