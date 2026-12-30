<?php

namespace App\Domain\Identity;

use App\Models\User;
use App\Support\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StaffInvitations
{
    public function __construct(private AuditLogger $audit) {}

    /** @return array{0: object, 1: string} invitation row and the plain token (shown once) */
    public function create(string $email, string $name, array $roles, ?User $by, int $minutes = 2880): array
    {
        $allowed = array_keys(config('rbac.roles'));
        $roles = array_values(array_intersect($roles, $allowed));
        if ($roles === []) {
            throw ValidationException::withMessages(['roles' => 'Select at least one valid role.']);
        }
        if (in_array('owner', $roles, true) && $by && ! $by->hasRole('owner')) {
            throw ValidationException::withMessages(['roles' => 'Only an owner can invite an owner.']);
        }
        $existing = User::where('email', strtolower($email))->first();
        if ($existing && $existing->hasRole('owner') && $by && ! $by->hasRole('owner')) {
            throw ValidationException::withMessages(['email' => 'This email already has an account; use Manage.']);
        }
        $token = Str::random(48);
        $ref = (string) Str::ulid();
        DB::table('staff_invitations')->insert([
            'ref' => $ref, 'email' => strtolower($email), 'name' => $name, 'roles' => json_encode($roles),
            'token_hash' => hash('sha256', $token), 'invited_by' => $by?->id,
            'expires_at' => now()->addMinutes($minutes), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $row = DB::table('staff_invitations')->where('ref', $ref)->first();
        $this->audit->record('staff.invited', null, ['invitation' => $ref, 'email' => $email, 'roles' => $roles], $by, $by ? null : 'cli');

        return [$row, $token];
    }

    public function findValid(string $token): ?object
    {
        return DB::table('staff_invitations')
            ->where('token_hash', hash('sha256', $token))
            ->whereNull('accepted_at')->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->first();
    }

    /**
     * Accepts the invitation atomically; the token cannot be reused. It creates a new account. An
     * existing account is only used when it is a plain customer sign-up without a password or roles,
     * still active, and an owner (or the server command line) created the invitation; it then gets
     * exactly the invited roles. Any other existing account is refused, so an invitation can never
     * take one over.
     */
    public function accept(string $token, string $password, string $mfaSecret): User
    {
        return DB::transaction(function () use ($token, $password, $mfaSecret) {
            $inv = DB::table('staff_invitations')->where('token_hash', hash('sha256', $token))->lockForUpdate()->first();
            if (! $inv || $inv->accepted_at || $inv->revoked_at || now()->greaterThan($inv->expires_at)) {
                throw ValidationException::withMessages(['token' => 'This invitation is no longer valid.']);
            }
            $user = User::where('email', $inv->email)->lockForUpdate()->first();
            if ($user && ! $this->mayAdopt($user, $inv)) {
                throw ValidationException::withMessages(['token' => 'This email already has an account, so the invitation cannot be used. Ask the person who invited you.']);
            }
            $user ??= new User(['email' => $inv->email]);
            $user->name = $user->exists ? $user->name : $inv->name;
            $user->kind = User::KIND_STAFF;
            $user->status = User::STATUS_ACTIVE;
            $user->password = $password;
            $user->password_changed_at = now();
            $user->email_verified_at ??= now();
            $user->mfa_secret = $mfaSecret;
            $user->mfa_confirmed_at = now();
            $user->save();
            $user->syncRoles(json_decode($inv->roles, true));
            DB::table('staff_invitations')->where('id', $inv->id)->update(['accepted_at' => now(), 'updated_at' => now()]);
            $this->audit->record('staff.invitation_accepted', $user, ['invitation' => $inv->ref, 'roles' => json_decode($inv->roles, true)], $user);

            return $user;
        });
    }

    private function mayAdopt(User $user, object $inv): bool
    {
        $inviter = $inv->invited_by ? User::find($inv->invited_by) : null;

        return $user->kind === User::KIND_CUSTOMER && ! $user->password && $user->roles()->doesntExist()
            && $user->isActive() && ($inv->invited_by === null || $inviter?->hasRole('owner'));
    }

    public function revoke(string $ref, User $by): void
    {
        DB::table('staff_invitations')->where('ref', $ref)->whereNull('accepted_at')->update(['revoked_at' => now(), 'updated_at' => now()]);
        $this->audit->record('staff.invitation_revoked', null, ['invitation' => $ref], $by);
    }
}
