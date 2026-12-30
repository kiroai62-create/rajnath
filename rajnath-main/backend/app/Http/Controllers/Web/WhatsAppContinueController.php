<?php

namespace App\Http\Controllers\Web;

use App\Domain\WhatsApp\WhatsAppLink;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

/** Opens a page from a WhatsApp booking link with the customer signed in (see WhatsAppLink). */
class WhatsAppContinueController extends Controller
{
    public function __invoke(Request $request, AuditLogger $audit): RedirectResponse|Response
    {
        $to = (string) $request->query('to', '');
        $nonce = (string) $request->query('n', '');
        if (! WhatsAppLink::allowed($to) || ! preg_match('/^[A-Za-z0-9]{32}$/', $nonce)) {
            abort(404);
        }
        // WhatsApp and Facebook fetch links to draw a preview: they get a plain page and use nothing up.
        if (preg_match('/whatsapp|facebookexternalhit|facebot|telegrambot|preview/i', (string) $request->userAgent())) {
            return response('<!doctype html><title>Continue your booking</title>', 200, ['Content-Type' => 'text/html; charset=UTF-8', 'X-Robots-Tag' => 'noindex']);
        }
        $key = 'wa:link:'.$nonce;
        $data = Cache::get($key);
        $u = is_array($data) && isset($data['p']) ? User::find($data['u'] ?? 0) : null;
        // One atomic use per open; the lifetime is never extended (the signature caps it at 24 hours anyway).
        $left = $u ? Cache::decrement($key.':left') : false;
        if (! $u || $left === false || $left < 0 || $u->isStaff() || ! $u->isActive() || ! WhatsAppLink::stillValid($u, (string) $data['p'])) {
            return redirect()->route('account.sign-in', ['next' => $to])->withErrors(['phone' => 'This WhatsApp link has expired. Sign in with your mobile number to continue.']);
        }
        if (Auth::guard('web')->id() !== $u->id) {
            Auth::guard('web')->login($u, remember: true);
            $request->session()->regenerate();
            $audit->record('customer.login', $u, ['channel' => 'whatsapp_link'], $u);
        }

        return redirect($to);
    }
}
