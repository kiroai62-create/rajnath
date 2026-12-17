<?php

namespace App\Http\Controllers;

use App\Domain\WhatsApp\LeadIntake;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Justdial lead API: Justdial calls https://<site>/webhooks/justdial/<secret> (GET or POST) with the lead fields
 * (leadid, name, mobile, email, category, city, area…). The secret in the address is checked in constant time.
 * Justdial expects the word RECEIVED back.
 */
class LeadWebhookController extends Controller
{
    public function justdial(Request $request, string $token, LeadIntake $leads): Response
    {
        if (! hash_equals($leads->justdialToken(), $token)) {
            return response('Forbidden', 403);
        }
        $in = fn (string ...$keys) => collect($keys)->map(fn ($k) => $request->input($k))->first(fn ($v) => is_scalar($v) && trim((string) $v) !== '');
        $leads->add('justdial', [
            'lead_id' => (string) $in('leadid', 'lead_id', 'leadId'), 'name' => trim(implode(' ', array_filter([(string) $in('prefix'), (string) $in('name')]))),
            'phone' => (string) $in('mobile', 'phone', 'dncmobile'), 'email' => (string) $in('email'), 'category' => (string) $in('category'),
            'city' => (string) $in('city'), 'area' => (string) $in('area', 'brancharea'), 'message' => (string) $in('message', 'requirement'),
        ]);

        return response('RECEIVED', 200, ['Content-Type' => 'text/plain']);
    }
}
