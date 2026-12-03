<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Home page wording: "30+ years of consulting experience" (only where the old default text is still saved). */
return new class extends Migration
{
    private const OLD = 'Ph.D. in Astrology and Director of Jyotirveda Vigyan Sansthan, Patna, with more than 30 years of practice in Jyotish, Vastu, numerology and palmistry.';

    private const NEW = 'Ph.D. in Astrology and Director of Jyotirveda Vigyan Sansthan, Patna, with 30+ years of consulting experience in Jyotish, Vastu, numerology and palmistry.';

    public function up(): void
    {
        DB::table('settings')->where('key', 'home.subtitle')->where('is_secret', false)->where('value', json_encode(self::OLD))
            ->update(['value' => json_encode(self::NEW), 'updated_at' => now()]);
        Cache::forget('arj.settings.v1');
    }

    public function down(): void {}
};
