<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Identity\StaffInvitations;
use App\Domain\Notify\Notifier;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Staff\StaffAuthController;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class TeamController extends Controller
{
    public function __construct(private AuditLogger $audit) {}

    public function index(Request $request): View
    {
        $this->authorize('team.view');
        $staff = User::query()->whereHas('roles')->with('roles')->orderBy('name')->paginate(25);
        $invitations = DB::table('staff_invitations')->whereNull('accepted_at')->whereNull('revoked_at')
            ->where('expires_at', '>', now())->orderByDesc('id')->get();

        $actor = $request->user();

        return view('admin.team.index', [
            'staff' => $staff, 'invitations' => $invitations,
            'roles' => array_values(array_filter($this->assignableRoles(), fn (string $r) => $this->canGrant($actor, $r))),
        ]);
    }

    /**
     * Invites a new team member by email. Only an email without any account can be invited (customer accounts are
     * never turned into staff accounts; StaffInvitations::accept refuses them too).
     */
    public function invite(Request $request, StaffInvitations $inv): RedirectResponse
    {
        $this->authorize('team.manage');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:190', Rule::unique('users', 'email')],
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => [Rule::in($this->assignableRoles())],
        ], ['email.unique' => 'This email already has an account; use Manage.']);
        $this->guardGrants($request->user(), $data['roles']);
        [, $token] = $inv->create($data['email'], $data['name'], $data['roles'], $request->user());

        // Link is displayed once to the inviter; email delivery is added with the SMTP provider (phase 3).
        return back()->with('invite_link', url('/staff/invitation/'.$token));
    }

    /** Adds a staff member straight away with a password chosen by the admin (no invitation link). */
    public function store(Request $request): RedirectResponse
    {
        $this->authorize('team.manage');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:190'],
            'password' => ['required', StaffAuthController::passwordRule()],
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => [Rule::in($this->assignableRoles())],
        ]);
        $email = strtolower($data['email']);
        if (User::where('email', $email)->exists()) {
            throw ValidationException::withMessages(['email' => 'This email already has an account. Staff use their own email; use "Manage" for existing staff.']);
        }
        $this->guardOwnerChanges($request->user(), new User, $data['roles']);
        $this->guardGrants($request->user(), $data['roles']);
        $user = new User(['email' => $email]);
        $user->name = $data['name'];
        $user->kind = User::KIND_STAFF;
        $user->status = User::STATUS_ACTIVE;
        $user->password = $data['password'];
        $user->password_changed_at = now();
        $user->password_must_change = true;
        $user->email_verified_at ??= now();
        $user->save();
        $user->syncRoles($data['roles']);
        $this->audit->record('staff.created', $user, ['roles' => $data['roles']]);

        return back()->with('status', $user->name.' can now sign in at '.route('staff.login').' with '.$email.' and the password you chose (they will be asked to change it).');
    }

    /**
     * Sets a new password for a staff member who forgot theirs; optionally turns their 2FA off (lost phone).
     * Only for people whose permissions the actor already holds; turning off someone else's 2FA needs
     * roles.manage (owners). The person must choose their own password at next sign-in, every other
     * session and API token is revoked, and they are told by email.
     */
    public function resetPassword(Request $request, User $user, Notifier $notifier): RedirectResponse
    {
        $this->authorize('team.manage');
        abort_unless($user->isStaff() || $user->roles()->exists(), 404);
        $actor = $request->user();
        $self = $user->is($actor);
        if ($user->hasRole('owner') && ! $actor->hasRole('owner')) {
            abort(403, 'Only an owner can reset an owner\'s password.');
        }
        if (! $self && ! $this->covers($actor, $user)) {
            abort(403, 'You can only reset people whose permissions you hold yourself.');
        }
        $data = $request->validate([
            'password' => ['nullable', 'required_without:disable_mfa', StaffAuthController::passwordRule()],
            'disable_mfa' => ['nullable', 'boolean'],
        ]);
        if (! empty($data['disable_mfa']) && ! $self && ! $actor->can('roles.manage')) {
            abort(403, 'Only an owner can turn off another person\'s two-factor sign-in.');
        }
        $changes = [];
        if (! empty($data['password'])) {
            $changes += ['password' => $data['password'], 'password_changed_at' => now(), 'password_must_change' => ! $self];
        }
        if (! empty($data['disable_mfa'])) {
            $changes += ['mfa_secret' => null, 'mfa_confirmed_at' => null];
        }
        $user->forceFill($changes)->save();
        DB::table('sessions')->where('user_id', $user->id)->when($self, fn ($q) => $q->where('id', '!=', $request->session()->getId()))->delete();
        $user->tokens()->delete();
        $this->audit->record('staff.password_reset', $user, ['password' => ! empty($data['password']), 'mfa_off' => ! empty($data['disable_mfa'])]);
        if (! $self) {
            $what = implode(' and ', array_filter([! empty($data['password']) ? 'your password was reset' : null, ! empty($data['disable_mfa']) ? 'your two-factor sign-in was turned off' : null]));
            $notifier->send($user, 'general', 'Your team account was changed', ucfirst($what).' by '.$actor->name.'. You were signed out everywhere. If you did not ask for this, tell an owner at once.', null, route('staff.login'), ['push', 'whatsapp']);
        }

        return back()->with('status', 'Saved for '.$user->name.'.'.(! empty($data['password']) ? ' Share the new password with them privately.' : ''));
    }

    public function revokeInvitation(Request $request, string $ref, StaffInvitations $inv): RedirectResponse
    {
        $this->authorize('team.manage');
        $inv->revoke($ref, $request->user());

        return back()->with('status', 'Invitation revoked.');
    }

    /**
     * Replaces the roles the actor may manage. Roles outside that set (practitioner, or roles with
     * permissions the actor lacks) are kept as they are. Nobody changes their own roles.
     */
    public function updateRoles(Request $request, User $user): RedirectResponse
    {
        $this->authorize('team.manage');
        $data = $request->validate(['roles' => ['array'], 'roles.*' => [Rule::in($this->assignableRoles())]]);
        if ($user->is($request->user())) {
            throw ValidationException::withMessages(['roles' => 'You cannot change your own roles. Ask another owner.']);
        }
        $before = $user->getRoleNames()->all();
        $kept = array_filter($before, fn (string $r) => ! in_array($r, $this->assignableRoles(), true) || ! $this->canGrant($request->user(), $r));
        $new = array_values(array_unique([...($data['roles'] ?? []), ...$kept]));
        $this->guardOwnerChanges($request->user(), $user, $new);
        $this->guardGrants($request->user(), array_diff($new, $before));
        $user->syncRoles($new);
        $this->audit->record('staff.roles_changed', $user, ['before' => $before, 'after' => $new]);

        return back()->with('status', 'Roles updated for '.$user->name.'.');
    }

    public function setStatus(Request $request, User $user): RedirectResponse
    {
        $this->authorize('team.manage');
        $data = $request->validate(['status' => ['required', Rule::in([User::STATUS_ACTIVE, User::STATUS_SUSPENDED])]]);
        if ($user->is($request->user())) {
            throw ValidationException::withMessages(['status' => 'You cannot change your own status.']);
        }
        if ($user->hasRole('owner') && ! $request->user()->hasRole('owner')) {
            abort(403);
        }
        if ($data['status'] === User::STATUS_SUSPENDED && $user->hasRole('owner') && $this->activeOwners() <= 1) {
            throw ValidationException::withMessages(['status' => 'The last active owner cannot be suspended.']);
        }
        $user->forceFill(['status' => $data['status']])->save();
        if ($data['status'] === User::STATUS_SUSPENDED) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
            $user->tokens()->delete();
        }
        $this->audit->record('staff.status_changed', $user, ['status' => $data['status']]);

        return back()->with('status', 'Status updated.');
    }

    private function guardOwnerChanges(User $actor, User $target, array $newRoles): void
    {
        $touchesOwner = $target->hasRole('owner') || in_array('owner', $newRoles, true);
        if ($touchesOwner && ! $actor->hasRole('owner')) {
            abort(403, 'Only an owner can change owner roles.');
        }
        if ($target->hasRole('owner') && ! in_array('owner', $newRoles, true) && $this->activeOwners() <= 1) {
            throw ValidationException::withMessages(['roles' => 'The last owner cannot lose the owner role.']);
        }
    }

    /** Rejects roles the actor may not grant or remove (see canGrant). */
    private function guardGrants(User $actor, array $roles): void
    {
        foreach ($roles as $role) {
            if (! $this->canGrant($actor, $role)) {
                abort(403, 'You can only give or remove roles whose permissions you hold yourself.');
            }
        }
    }

    /** Owners grant any role; anyone else only a role whose every permission they already hold. */
    private function canGrant(User $actor, string $role): bool
    {
        if ($actor->hasRole('owner')) {
            return true;
        }
        $permissions = config("rbac.roles.$role");

        return is_array($permissions) && ! in_array('*', $permissions, true)
            && collect($permissions)->every(fn (string $p) => $actor->can($p));
    }

    /** True when the actor is an owner or holds every permission the target has. */
    private function covers(User $actor, User $target): bool
    {
        return $actor->hasRole('owner')
            || $target->getRoleNames()->every(fn (string $r) => $this->canGrant($actor, $r));
    }

    private function activeOwners(): int
    {
        return User::role('owner')->where('status', User::STATUS_ACTIVE)->count();
    }

    private function assignableRoles(): array
    {
        return array_values(array_diff(array_keys(config('rbac.roles')), ['practitioner']));
    }
}
