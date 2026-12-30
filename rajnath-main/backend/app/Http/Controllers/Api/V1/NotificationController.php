<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

/** App: FCM device registration and the in-app notification inbox. */
class NotificationController extends Controller
{
    public static function item(object $n): array
    {
        return ['id' => $n->id, 'kind' => $n->kind, 'ref' => $n->ref, 'title' => $n->title, 'body' => $n->body, 'link' => $n->link, 'read' => $n->read_at !== null,
            'created_at' => CommerceController::iso($n->created_at)];
    }

    public function register(Request $r): Response
    {
        $d = $r->validate(['token' => ['required', 'string', 'min:20', 'max:512'], 'platform' => ['nullable', 'in:android']]);
        $hash = hash('sha256', $d['token']);
        $access = $r->user()->currentAccessToken();
        // A token belongs to one device; if another account signed in on it, the token moves. It is tied to the
        // sign-in (access token) that registered it, so signing that device out also stops its notices.
        DB::table('push_tokens')->upsert([['user_id' => $r->user()->id, 'access_token_id' => $access instanceof PersonalAccessToken ? $access->id : null, 'token' => $d['token'], 'token_hash' => $hash,
            'platform' => 'android', 'last_seen_at' => now(), 'failed_at' => null, 'created_at' => now(), 'updated_at' => now()]],
            ['token_hash'], ['user_id', 'access_token_id', 'last_seen_at', 'failed_at', 'updated_at']);
        if (DB::table('push_tokens')->where('user_id', $r->user()->id)->count() > 10) {
            DB::table('push_tokens')->where('user_id', $r->user()->id)->orderBy('last_seen_at')->limit(1)->delete();
        }

        return response()->noContent();
    }

    /**
     * Deletes the push tokens registered by these sign-ins (access token ids). With $includeUnlinked, tokens
     * registered before push tokens were tied to a sign-in are deleted too (the app registers again on start).
     *
     * @param  array<int>  $accessTokenIds
     */
    public static function forgetPushTokens(int $userId, array $accessTokenIds, bool $includeUnlinked = false): int
    {
        return DB::table('push_tokens')->where('user_id', $userId)
            ->where(fn ($q) => $q->whereIn('access_token_id', $accessTokenIds ?: [0])->when($includeUnlinked, fn ($w) => $w->orWhereNull('access_token_id')))
            ->delete();
    }

    /** Deletes the user's push tokens except those of the sign-in $keepAccessTokenId. */
    public static function forgetOtherPushTokens(int $userId, ?int $keepAccessTokenId): int
    {
        return DB::table('push_tokens')->where('user_id', $userId)
            ->where(fn ($q) => $q->whereNull('access_token_id')->when($keepAccessTokenId, fn ($w) => $w->orWhere('access_token_id', '!=', $keepAccessTokenId)))
            ->delete();
    }

    public function unregister(Request $r): Response
    {
        $d = $r->validate(['token' => ['required', 'string', 'max:512']]);
        DB::table('push_tokens')->where('token_hash', hash('sha256', $d['token']))->where('user_id', $r->user()->id)->delete();

        return response()->noContent();
    }

    public function index(Request $r): JsonResponse
    {
        $q = DB::table('user_notifications')->where('user_id', $r->user()->id);

        return response()->json(['data' => (clone $q)->orderByDesc('id')->limit(100)->get()->map(fn ($n) => self::item($n)), 'unread' => (clone $q)->whereNull('read_at')->count()]);
    }

    public function read(Request $r, int $id): Response
    {
        $q = DB::table('user_notifications')->where('id', $id)->where('user_id', $r->user()->id);
        abort_unless((clone $q)->exists(), 404);
        $q->whereNull('read_at')->update(['read_at' => now()]);

        return response()->noContent();
    }

    public function readAll(Request $r): Response
    {
        DB::table('user_notifications')->where('user_id', $r->user()->id)->whereNull('read_at')->update(['read_at' => now()]);

        return response()->noContent();
    }
}
