<?php

namespace App\Domain\Assistant;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Usage of every AI provider: calls and tokens per India-time day (for the daily token limit
 * set in Admin › AI assistant) and a 30-day log of each call. Recording never breaks an AI call.
 */
class AiUsage
{
    public const LOG_DAYS = 30;

    public static function today(): string
    {
        return CarbonImmutable::now('Asia/Kolkata')->toDateString();
    }

    public static function record(string $provider, ?string $model, string $purpose, string $status, ?int $in = null, ?int $out = null, ?int $ms = null, ?string $error = null): void
    {
        try {
            DB::table('ai_call_log')->insert([
                'provider' => mb_substr($provider, 0, 40), 'model' => $model ? mb_substr($model, 0, 120) : null, 'purpose' => mb_substr($purpose, 0, 20),
                'status' => $status, 'tokens_in' => $in, 'tokens_out' => $out, 'latency_ms' => $ms, 'error' => $error ? mb_substr($error, 0, 255) : null, 'created_at' => now(),
            ]);
            $day = self::today();
            DB::table('ai_usage_daily')->insertOrIgnore(['day' => $day, 'provider' => mb_substr($provider, 0, 40), 'created_at' => now(), 'updated_at' => now()]);
            DB::table('ai_usage_daily')->where('day', $day)->where('provider', $provider)->update([
                'calls' => DB::raw('calls + 1'), 'failures' => DB::raw('failures + '.($status === 'ok' ? 0 : 1)),
                'tokens_in' => DB::raw('tokens_in + '.max(0, (int) $in)), 'tokens_out' => DB::raw('tokens_out + '.max(0, (int) $out)), 'updated_at' => now(),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Tokens (in + out) a provider used today. */
    public static function tokensToday(string $provider): int
    {
        try {
            $r = DB::table('ai_usage_daily')->where('day', self::today())->where('provider', $provider)->first(['tokens_in', 'tokens_out']);

            return $r ? (int) $r->tokens_in + (int) $r->tokens_out : 0;
        } catch (Throwable) {
            return 0;
        }
    }

    /** @return array<string, object{calls: int, failures: int, tokens_in: int, tokens_out: int}> per provider for the last $days days */
    public static function summary(int $days = 1): array
    {
        return DB::table('ai_usage_daily')->where('day', '>=', CarbonImmutable::now('Asia/Kolkata')->subDays($days - 1)->toDateString())
            ->selectRaw('provider, sum(calls) as calls, sum(failures) as failures, sum(tokens_in) as tokens_in, sum(tokens_out) as tokens_out')
            ->groupBy('provider')->get()->keyBy('provider')->all();
    }

    public static function purge(): int
    {
        return DB::table('ai_call_log')->where('created_at', '<', now()->subDays(self::LOG_DAYS))->delete()
            + DB::table('ai_usage_daily')->where('day', '<', now()->subDays(400)->toDateString())->delete();
    }
}
