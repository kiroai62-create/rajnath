<?php

namespace App\Models;

use App\Domain\WhatsApp\LeadIntake;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class Enquiry extends Model
{
    public const STATUSES = ['new' => 'New', 'contacted' => 'Contacted', 'interested' => 'Interested', 'booked' => 'Booked', 'lost' => 'Lost', 'closed' => 'Closed', 'spam' => 'Spam'];

    /** Stages in which a lead is still being worked on (automatic follow-ups run only here). */
    public const OPEN = ['new', 'contacted', 'interested'];

    protected $fillable = ['user_id', 'offering_id', 'name', 'phone_e164', 'email', 'mode', 'language', 'preferred_date', 'birth_date', 'birth_time', 'birth_place', 'message', 'ip'];

    protected static function booted(): void
    {
        static::creating(fn (Enquiry $e) => $e->ref ??= (string) Str::ulid());
    }

    public function sourceLabel(): string
    {
        return LeadIntake::SOURCES[$this->source ?? 'website'] ?? ucfirst((string) $this->source);
    }

    protected function casts(): array
    {
        return ['preferred_date' => 'date', 'birth_date' => 'date', 'next_follow_up_at' => 'datetime', 'last_contacted_at' => 'datetime', 'replied_at' => 'datetime',
            'automation_paused' => 'boolean', 'needs_call' => 'boolean'];
    }

    public function getRouteKeyName(): string
    {
        return 'ref';
    }

    public function offering(): BelongsTo
    {
        return $this->belongsTo(Offering::class);
    }
}
