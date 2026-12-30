<x-layouts.admin title="WhatsApp automation">
    <p class="max-w-3xl text-sm text-ink-600">Connect a WhatsApp number once. Then the AI answers every WhatsApp message with information from your website, asks customers for missing details (birth date, time, place, preferred date) after an enquiry or booking, turns new requests into enquiries, and sends booking, payment and report updates to customers who agreed to WhatsApp updates. Every chat is in <a href="{{ route('admin.whatsapp.inbox') }}">WhatsApp inbox</a>.</p>
    <p class="mt-2 text-sm">Status:
        @if ($available)<span class="badge-success">Connected · {{ $modes[$mode] }}</span>
        @elseif ($mode === 'off')<span class="badge-ink">Off</span>
        @else<span class="badge-danger">Not connected · {{ $modes[$mode] }}</span>@endif
    </p>
    @if ($inboundWarning = app(\App\Domain\WhatsApp\WhatsAppConfig::class)->inboundWarning())<p role="alert" class="card mt-3 border-gold-200 bg-gold-50 px-4 py-3 text-sm">{{ $inboundWarning }}</p>@endif

    <form method="POST" action="{{ route('admin.whatsapp.save') }}" class="card mt-6 space-y-5 p-5 sm:p-6">
        @csrf @method('PUT')
        <h2 class="text-lg">Connection</h2>
        <fieldset class="space-y-2">
            <legend class="field-label">How to connect</legend>
            @foreach ($modes as $k => $label)
                <label class="flex items-center gap-2 text-sm"><input type="radio" name="mode" value="{{ $k }}" class="size-4 accent-ink-900" @checked(old('mode', $mode) === $k)> {{ $label }}</label>
            @endforeach
        </fieldset>

        <div class="grid gap-5 lg:grid-cols-2">
            <fieldset class="rounded-2xl border border-ink-200 p-4">
                <legend class="px-1 text-sm font-semibold">1 · Meta WhatsApp Cloud API (official)</legend>
                <ol class="mb-3 list-decimal space-y-1 pl-5 text-xs text-ink-600">
                    <li>developers.facebook.com › My apps › Create app (Business) › add <strong>WhatsApp</strong>.</li>
                    <li>WhatsApp › API setup: copy the <strong>Phone number ID</strong>; create a permanent <strong>System user access token</strong> (Business settings › System users) with whatsapp_business_messaging.</li>
                    <li>App settings › Basic: copy the <strong>App secret</strong>.</li>
                    <li>WhatsApp › Configuration › Webhook: callback URL and verify token below; subscribe to <strong>messages</strong>.</li>
                    <li>For updates sent more than 24 h after the customer's last message, create a utility template with one body variable <code>@{{1}}</code> and enter its name.</li>
                </ol>
                <div class="grid gap-4 sm:grid-cols-2">
                    <x-field name="phone_number_id" label="Phone number ID" :value="$cloud['phone_number_id']" inputmode="numeric" />
                    <x-field name="token" label="Access token" type="password" :hint="($cloud['token'] ? 'Saved: '.$cloud['token'].'. ' : '').'Leave blank to keep.'" autocomplete="off" />
                    <x-field name="app_secret" label="App secret" type="password" :hint="($cloud['app_secret'] ? 'Saved: '.$cloud['app_secret'].'. ' : '').'Used to check that messages really come from Meta.'" autocomplete="off" />
                    <x-field name="template" label="Template for updates (optional)" :value="$cloud['template']" placeholder="arj_update" />
                    <x-field name="template_language" label="Template language" :value="$cloud['template_language']" placeholder="en" />
                </div>
                <dl class="mt-3 space-y-1 text-xs">
                    <div><dt class="inline text-ink-600">Callback URL:</dt> <dd class="inline font-mono break-all">{{ $cloud['webhook'] }}</dd></div>
                    <div><dt class="inline text-ink-600">Verify token:</dt> <dd class="inline font-mono break-all">{{ $cloud['verify_token'] }}</dd></div>
                </dl>
            </fieldset>

            <fieldset class="rounded-2xl border border-ink-200 p-4">
                <legend class="px-1 text-sm font-semibold">2 · WhatsApp Web (scan a QR code)</legend>
                <p class="text-xs text-ink-600">Uses any WhatsApp or WhatsApp Business number, like WhatsApp Web on a computer. Choose this option, save, then scan the QR code from the phone: WhatsApp › Linked devices › Link a device. Keep the phone connected to the internet now and then. This is not Meta's official API: use it for normal customer chats, never for bulk promotions, or WhatsApp may block the number.</p>
                @unless ($sidecarReady)
                    <p class="mt-3 rounded-xl bg-gold-50 p-3 text-xs ring-1 ring-gold-200">The WhatsApp service is not set up on the server yet: run <code>deploy/deploy.sh</code> (it adds <code>WA_SIDECAR_SECRET</code> and starts the service).</p>
                @endunless
                @if ($mode === 'web')
                    <div class="mt-4 rounded-2xl bg-ivory-100 p-4 text-center" x-data="waQr" data-url="{{ route('admin.whatsapp.web.status') }}" aria-live="polite">
                        <p class="text-sm font-semibold" x-text="label">Checking…</p>
                        <p class="text-xs text-ink-600" x-show="isOpen">Linked number: <span x-text="me"></span></p>
                        <p class="text-xs text-danger-700" x-show="hasError" x-text="error"></p>
                        <p class="mt-1 text-xs" :class="linkClass" x-show="isOpen" x-text="link"></p>
                        <div class="mx-auto mt-3 w-64 max-w-full overflow-hidden rounded-xl bg-white p-2 ring-1 ring-ink-200" x-show="hasQr">
                            <img :src="qr" alt="QR code to link WhatsApp" class="block h-auto w-full">
                        </div>
                    </div>
                @else
                    <p class="mt-3 text-xs text-ink-600">Choose “WhatsApp Web” above and save to see the QR code here.</p>
                @endif
            </fieldset>
        </div>

        <fieldset class="space-y-2">
            <legend class="field-label">Automation</legend>
            @foreach ([['bot', 'Answer WhatsApp messages with AI (site information, services, prices, Rashifal, how to book)'], ['followups', 'Ask for missing details on WhatsApp after an enquiry or booking, and remind unpaid bookings'], ['notify', 'Send booking, payment and report updates on WhatsApp (only to customers who agreed)']] as [$k, $label])
                <input type="hidden" name="{{ $k }}" value="0">
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="{{ $k }}" value="1" class="size-4 accent-ink-900" @checked($flags[$k])> {{ $label }}</label>
            @endforeach
        </fieldset>
        <div class="grid max-w-md gap-4 sm:grid-cols-2">
            <x-field name="delay_min" label="AI reply wait, from (seconds)" type="number" min="0" max="30" :value="$delay['min']" />
            <x-field name="delay_max" label="to (seconds)" type="number" min="0" max="30" :value="$delay['max']" hint="“typing…” is shown meanwhile, so replies feel human" />
        </div>
        <button class="btn-primary">Save WhatsApp settings</button>
    </form>

    <section class="card mt-6 p-5 sm:p-6" aria-labelledby="jd-h">
        <h2 id="jd-h" class="text-lg">Justdial and other leads</h2>
        <p class="mt-1 max-w-3xl text-sm text-ink-600">Every Justdial enquiry can come straight into Admin › Enquiries: in your Justdial business panel (Lead settings / “API integration”, or ask your Justdial account manager) give this address as the lead URL. Each lead is saved once, the team is alerted, and the AI greets the person on WhatsApp, answers their questions and books the service there. Leads can also be typed in on the Enquiries page.</p>
        <p class="mt-3 break-all rounded-xl bg-ivory-100 p-3 font-mono text-xs">{{ $justdialUrl }}</p>
        <p class="mt-1 text-xs text-ink-600">Keep this address private: anyone with it can add enquiries. Make a new one if it was shared.</p>
        <form method="POST" action="{{ route('admin.whatsapp.leads') }}" class="mt-3 flex flex-wrap items-center gap-4">
            @csrf
            <input type="hidden" name="auto" value="0">
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="auto" value="1" class="size-4 accent-ink-900" @checked($leadsAuto)> Greet new leads on WhatsApp automatically</label>
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="renew" value="1" class="size-4 accent-ink-900"> Make a new secret address</label>
            <button class="btn-outline">Save</button>
        </form>
    </section>

    <div class="mt-6 grid gap-6 lg:grid-cols-2">
        <section class="card p-5">
            <h2 class="text-base">Send a test message</h2>
            <form method="POST" action="{{ route('admin.whatsapp.test') }}" class="mt-3 flex flex-wrap items-end gap-3">
                @csrf
                <x-field name="to" label="Mobile number with country code" placeholder="+91 98xxxxxxxx" />
                <button class="btn-outline" @disabled(! $available)>Send test</button>
            </form>
            @if ($mode === 'web')
                <div class="mt-4 flex flex-wrap gap-2">
                    @error('web')<p class="field-error w-full">{{ $message }}</p>@enderror
                    <form method="POST" action="{{ route('admin.whatsapp.web.action') }}">@csrf<input type="hidden" name="action" value="restart"><button class="btn-outline">Restart WhatsApp service</button></form>
                    <form method="POST" action="{{ route('admin.whatsapp.web.action') }}" data-confirm="Unlink this WhatsApp number?">@csrf<input type="hidden" name="action" value="logout"><button class="btn-outline">Unlink number</button></form>
                </div>
            @endif
        </section>
        <section class="card min-w-0 p-5">
            <h2 class="text-base">Recent WhatsApp deliveries</h2>
            <ul class="mt-3 divide-y divide-ink-200/60 text-sm">
                @forelse ($recent as $r)
                    <li class="flex flex-wrap items-center justify-between gap-2 py-2"><span>{{ $r->to_masked }} · {{ $r->purpose }}</span>
                        <span>@if ($r->status === 'accepted')<span class="badge-success">sent</span>@else<span class="badge-danger" title="{{ $r->error }}">failed</span>@endif <span class="text-ink-600">{{ \Illuminate\Support\Carbon::parse($r->created_at)->diffForHumans() }}</span></span></li>
                @empty
                    <li class="py-2 text-ink-600">Nothing sent yet.</li>
                @endforelse
            </ul>
        </section>
    </div>
</x-layouts.admin>
