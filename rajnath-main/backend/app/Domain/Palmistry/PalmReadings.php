<?php

namespace App\Domain\Palmistry;

use App\Domain\Notify\Notifier;
use App\Domain\Notify\StaffAlerts;
use App\Domain\Reviews\Reviews;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Settings\SettingsRepository;
use App\Support\Uploads\SafeImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Paid, expert-prepared palmistry report from photos of both palms.
 *
 * States: awaiting_photos → submitted → in_review → completed
 *                              ↑______ needs_new_photos ______|
 *         any state except completed → cancelled (staff, or when the order is fully refunded)
 * Photos are stored on the PRIVATE disk (never a public URL), re-encoded without EXIF/GPS, and
 * deleted automatically N days after the report is completed (setting palm.photo_retention_days).
 * Photos sent at checkout live under palm/pending/<ulid>/, later uploads under palm/<ref>/; deletePhotos() removes both.
 * Every transition is a conditional UPDATE on the expected status, so a double click or two staff
 * members acting together change the reading (and notify the customer) only once.
 */
class PalmReadings
{
    public const OFFERING_SLUG = 'palmistry-photo-report';

    /** The palmistry service; its "report" option is the online photo reading. */
    public const SERVICE_SLUG = 'palmistry';

    /** Whether a paid order is an online palm reading from photos. */
    public static function isPalmOrder(array $snap): bool
    {
        $slug = $snap['offering']['slug'] ?? null;

        return $slug === self::OFFERING_SLUG || ($slug === self::SERVICE_SLUG && ($snap['variant']['mode'] ?? null) === 'report');
    }

    public const DISK = 'local';

    public const SECTIONS = [
        'overview' => 'Overview of your hands',
        'life_line' => 'Life line (Jeevan rekha)',
        'head_line' => 'Head line (Mastishk rekha)',
        'heart_line' => 'Heart line (Hriday rekha)',
        'fate_line' => 'Fate line (Bhagya rekha)',
        'sun_line' => 'Sun line (Surya rekha)',
        'mounts' => 'Mounts (Parvat)',
        'marriage' => 'Relationship lines',
        'signs' => 'Special signs',
        'guidance' => 'Guidance and simple remedies',
    ];

    public function __construct(private AuditLogger $audit) {}

    /** Called by Checkout when a palmistry order is paid. Idempotent. */
    public function onOrderPaid(object $order): void
    {
        $p = json_decode((string) $order->snapshot, true)['details']['palm'] ?? null;
        $ready = $p && ! empty($p['left_photo']) && ! empty($p['right_photo']);
        $ref = (string) Str::ulid();
        DB::table('palm_readings')->insertOrIgnore([
            'ref' => $ref, 'user_id' => $order->user_id, 'order_id' => $order->id, 'status' => $ready ? 'submitted' : 'awaiting_photos',
            'created_at' => now(), 'updated_at' => now(),
        ] + ($ready ? ['left_photo' => $p['left_photo'], 'right_photo' => $p['right_photo'], 'dominant_hand' => $p['dominant_hand'], 'age' => $p['age'],
            'gender' => $p['gender'], 'question' => $p['question'], 'report_language' => $p['report_language'], 'submitted_at' => now()] : []));
        if ($ready) {
            app(StaffAlerts::class)->send('reports.fulfil', 'Palm photos to read', 'A paid palm reading with photos arrived ('.$ref.').', route('admin.palm.show', $ref));
            if (app(PalmDrafter::class)->available() && ($id = DB::table('palm_readings')->where('ref', $ref)->value('id'))) {
                PalmDrafter::queue((int) $id);
            }
        }
    }

    public function submitPhotos(object $r, User $u, ?UploadedFile $left, ?UploadedFile $right, array $d): void
    {
        if ($r->user_id !== $u->id) {
            abort(404);
        }
        if (! in_array($r->status, ['awaiting_photos', 'needs_new_photos'], true)) {
            throw ValidationException::withMessages(['left' => 'Photos can no longer be changed for this reading.']);
        }
        if (! $left || ! $right) {
            throw ValidationException::withMessages(['left' => 'Please upload clear photos of both palms.']);
        }
        $dir = 'palm/'.$r->ref;
        $l = SafeImage::store($left, self::DISK, $dir, 'left');
        $rt = SafeImage::store($right, self::DISK, $dir, 'right');
        $old = array_filter([$r->left_photo, $r->right_photo]);
        DB::table('palm_readings')->where('id', $r->id)->update([
            'left_photo' => $l, 'right_photo' => $rt, 'dominant_hand' => $d['dominant_hand'], 'age' => $d['age'] ?? null, 'gender' => $d['gender'] ?? null,
            'question' => $d['question'] ?? null, 'report_language' => $d['language'] ?? 'en', 'status' => 'submitted', 'submitted_at' => now(), 'updated_at' => now(),
        ]);
        Storage::disk(self::DISK)->delete($old);
        $this->audit->record('palm.photos_submitted', null, ['reading' => $r->ref], $u);
        app(Notifier::class)->send($u, 'palm', 'Palm photos received', 'Thank you. Acharya Ji\'s team will study your palms and we will notify you when your report is ready (usually 5–7 working days).', $r->ref, route('account.palm.show', $r->ref));
        app(StaffAlerts::class)->send('reports.fulfil', 'Palm photos to read', $u->name.' uploaded palm photos for reading '.$r->ref.'.', route('admin.palm.show', $r->ref));
        DB::table('palm_readings')->where('id', $r->id)->update(['ai_drafted_at' => null, 'ai_error' => null]);
        if (app(PalmDrafter::class)->available()) {
            PalmDrafter::queue((int) $r->id);
        }
    }

    public function claim(object $r, User $staff): void
    {
        DB::table('palm_readings')->where('id', $r->id)->whereIn('status', ['submitted', 'in_review'])->update(['status' => 'in_review', 'assigned_to' => $staff->id, 'updated_at' => now()]);
        $this->audit->record('palm.claimed', null, ['reading' => $r->ref], $staff);
    }

    public function requestNewPhotos(object $r, string $note, User $staff): void
    {
        $this->refuseIfRefunded($r, 'note');
        if (! in_array($r->status, ['submitted', 'in_review'], true)
            || ! DB::table('palm_readings')->where('id', $r->id)->whereIn('status', ['submitted', 'in_review'])->update(['status' => 'needs_new_photos', 'staff_note' => $note, 'updated_at' => now()])) {
            throw ValidationException::withMessages(['note' => 'Not possible in the current state.']);
        }
        $this->audit->record('palm.new_photos_requested', null, ['reading' => $r->ref], $staff);
        $this->notify($r, 'We need clearer photos of your palms', 'Please upload new photos for your palmistry report. Note from our team: '.$note);
    }

    public function saveReport(object $r, array $sections, bool $complete, User $staff): void
    {
        if (! in_array($r->status, ['submitted', 'in_review'], true)) {
            throw ValidationException::withMessages(['overview' => 'This reading is not open for writing.']);
        }
        if ($complete) {
            $this->refuseIfRefunded($r, 'overview');
        }
        $clean = [];
        foreach (self::SECTIONS as $k => $_) {
            $clean[$k] = trim((string) ($sections[$k] ?? ''));
        }
        if ($complete && (mb_strlen($clean['overview']) < 50 || mb_strlen($clean['guidance']) < 30)) {
            throw ValidationException::withMessages(['overview' => 'Write at least the overview and guidance sections before completing.']);
        }
        $n = DB::table('palm_readings')->where('id', $r->id)->whereIn('status', ['submitted', 'in_review'])->update([
            'report' => json_encode($clean, JSON_UNESCAPED_UNICODE), 'status' => $complete ? 'completed' : 'in_review',
            'assigned_to' => $r->assigned_to ?? $staff->id, 'completed_at' => $complete ? now() : null, 'updated_at' => now(),
            'content_version' => DB::raw('content_version + 1'), 'ai_suggestion' => null,
        ]);
        // MySQL counts only changed rows: an identical draft saved twice in one second is not a conflict.
        if (! $n && ($complete || DB::table('palm_readings')->where('id', $r->id)->value('status') !== 'in_review')) {
            throw ValidationException::withMessages(['overview' => 'This reading was already approved or changed meanwhile. Reload the page.']);
        }
        $this->audit->record($complete ? 'palm.completed' : 'palm.draft_saved', null, ['reading' => $r->ref], $staff);
        if ($complete) {
            app(Reviews::class)->invite($r->order_id ? (int) $r->order_id : null);
            $this->notify($r, 'Your palmistry report is ready', 'Your palmistry reading from '.config('brand')['brand.name'].' has been checked and approved by Acharya Ji. Read it now and download the PDF from your account.');
        }
    }

    /** Scheduled daily: deletes palm photos of completed readings older than the retention period. */
    public function purgeOldPhotos(): int
    {
        $days = (int) (app(SettingsRepository::class)->get('palm.photo_retention_days') ?? 180);
        $n = 0;
        foreach (DB::table('palm_readings')->where('status', 'completed')->whereNull('photos_purged_at')->where('completed_at', '<', now()->subDays($days))->get() as $r) {
            self::deletePhotos($r);
            DB::table('palm_readings')->where('id', $r->id)->update(['left_photo' => null, 'right_photo' => null, 'photos_purged_at' => now(), 'updated_at' => now()]);
            $n++;
        }
        if ($n) {
            $this->audit->record('palm.photos_purged', null, ['count' => $n, 'retention_days' => $days], null, 'system');
        }

        return $n;
    }

    /**
     * Staff cancel a reading that will not be prepared (customer never uploaded, order refunded…).
     * Allowed in every state except completed; the photos are deleted and the customer is told.
     */
    public function cancel(object $r, string $reason, User $staff): void
    {
        if (! DB::table('palm_readings')->where('id', $r->id)->whereNotIn('status', ['completed', 'cancelled'])->update(['status' => 'cancelled', 'staff_note' => $reason, 'updated_at' => now()])) {
            throw ValidationException::withMessages(['reason' => 'This reading is already completed or cancelled.']);
        }
        $this->dropPhotos($r);
        $this->audit->record('palm.cancelled', null, ['reading' => $r->ref, 'reason' => $reason], $staff);
        $this->notify($r, 'Palm reading cancelled', 'Your palmistry reading was cancelled: '.$reason.' Any refund due is processed to your original payment method or wallet.');
    }

    /** Called when an order is fully refunded: an open reading for it is cancelled (no customer message; the refund notice covers it). */
    public function cancelForOrder(int $orderId, ?User $by = null): bool
    {
        $r = DB::table('palm_readings')->where('order_id', $orderId)->first();
        if (! $r || ! DB::table('palm_readings')->where('id', $r->id)->whereNotIn('status', ['completed', 'cancelled'])->update(['status' => 'cancelled', 'updated_at' => now()])) {
            return false;
        }
        $this->dropPhotos($r);
        $this->audit->record('palm.cancelled', null, ['reading' => $r->ref, 'reason' => 'order refunded'], $by, $by ? null : 'system');

        return true;
    }

    /** Deletes the photo files of a reading: the stored paths (palm/pending/… from checkout), its own folder and the emptied pending folder. */
    public static function deletePhotos(object $r): void
    {
        $disk = Storage::disk(self::DISK);
        $paths = array_values(array_filter([$r->left_photo ?? null, $r->right_photo ?? null]));
        $disk->delete($paths);
        $disk->deleteDirectory('palm/'.$r->ref);
        foreach (array_unique(array_map('dirname', $paths)) as $dir) {
            if (str_starts_with($dir, 'palm/pending/') && ! $disk->allFiles($dir)) {
                $disk->deleteDirectory($dir);
            }
        }
    }

    /**
     * One-off clean-up (arj:palm-purge-orphans): deletes files under palm/pending/ older than two days that no reading
     * points to and that no unpaid or reading-less paid order still needs. Returns the number of files deleted.
     */
    public function purgeOrphanedPendingPhotos(): int
    {
        $disk = Storage::disk(self::DISK);
        $keep = DB::table('palm_readings')->whereNotNull('left_photo')->pluck('left_photo')
            ->merge(DB::table('palm_readings')->whereNotNull('right_photo')->pluck('right_photo'));
        DB::table('orders as o')->leftJoin('palm_readings as p', 'p.order_id', '=', 'o.id')->whereNull('p.id')
            ->whereIn('o.status', ['pending_payment', 'paid', 'partially_refunded'])->where('o.snapshot', 'like', '%"left_photo"%')
            ->orderBy('o.id')->select('o.id', 'o.snapshot')->chunk(500, function ($orders) use (&$keep) {
                foreach ($orders as $o) {
                    $p = json_decode((string) $o->snapshot, true)['details']['palm'] ?? [];
                    $keep = $keep->merge(array_filter([$p['left_photo'] ?? null, $p['right_photo'] ?? null]));
                }
            });
        $keep = $keep->flip();
        $before = now()->subDays(2)->getTimestamp();
        $n = 0;
        foreach ($disk->allFiles('palm/pending') as $f) {
            if (! isset($keep[$f]) && $disk->lastModified($f) < $before) {
                $disk->delete($f);
                $n++;
            }
        }
        foreach ($disk->directories('palm/pending') as $dir) {
            if (! $disk->allFiles($dir)) {
                $disk->deleteDirectory($dir);
            }
        }
        if ($n) {
            $this->audit->record('palm.orphans_purged', null, ['count' => $n], null, 'system');
        }

        return $n;
    }

    private function dropPhotos(object $r): void
    {
        self::deletePhotos($r);
        DB::table('palm_readings')->where('id', $r->id)->update(['left_photo' => null, 'right_photo' => null, 'photos_purged_at' => now()]);
    }

    /** Refuses to deliver work for an order that was fully refunded; staff cancel the reading instead. */
    private function refuseIfRefunded(object $r, string $field): void
    {
        if ($r->order_id && DB::table('orders')->where('id', $r->order_id)->value('status') === 'refunded') {
            throw ValidationException::withMessages([$field => 'This order was refunded; cancel the reading instead.']);
        }
    }

    private function notify(object $r, string $subject, string $body): void
    {
        app(Notifier::class)->send($r->user_id, 'palm', $subject, $body, $r->ref, route('account.palm.show', $r->ref));
    }
}
