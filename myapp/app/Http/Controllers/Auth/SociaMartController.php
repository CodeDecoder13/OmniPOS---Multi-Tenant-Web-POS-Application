<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Jobs\SyncSociaMartProductsJob;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\Central\ProvisionSociaMartStore;
use App\Services\Central\SyncPlanFromSociaMart;
use App\Services\Central\SyncSociaMartRole;
use App\Services\SociaMart\SociaMartApiClient;
use App\Services\SociaMart\SyncSociaMartSeller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Laravel\Socialite\Contracts\User as SocialUser;
use Laravel\Socialite\Facades\Socialite;
use Throwable;

class SociaMartController extends Controller
{
    private const PENDING = 'sociamart_pending';

    public function redirect(): RedirectResponse
    {
        return Socialite::driver('sociamart')->redirect();
    }

    public function callback(Request $request): RedirectResponse
    {
        if ($request->filled('error')) {
            return $this->fail('SociaMart did not allow the sign-in. Please try again.');
        }

        try {
            $sm = Socialite::driver('sociamart')->user();
        } catch (Throwable $e) {
            logger()->warning('SociaMart sign-in failed', ['error' => $e::class.': '.$e->getMessage()]);

            return $this->fail('SociaMart sign-in failed. Please try again.');
        }

        $smId = $sm->getId();
        if (! $smId) {
            return $this->fail('SociaMart did not return an account. Please try again.');
        }

        // 1. Already linked: that is the only identity that counts.
        if ($user = User::where('sociamart_user_id', $smId)->first()) {
            return $this->signIn($request, $user, $sm);
        }

        // 2. A signed-in owner linking their own account: their session is the confirmation.
        if ($current = $request->user()) {
            if ($current->sociamart_user_id) {
                return $this->fail('Your account is already linked to a different SociaMart account.');
            }
            $this->link($current, $smId);

            return redirect('/dashboard');
        }

        // 3. Guests need an email SociaMart itself reports as verified.
        $email = $sm->getEmail();
        if (! $email || ! filter_var($sm->user['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return $this->fail('Your SociaMart email is not verified. Please verify it on SociaMart and try again.');
        }

        $existing = User::where('email', $email)->first();

        if (! $existing) {
            $user = new User(['name' => $sm->getName() ?: Str::before($email, '@'), 'email' => $email]);
            $user->forceFill(['sociamart_user_id' => $smId, 'email_verified_at' => now()])->save();

            return $this->signIn($request, $user, $sm);
        }

        if ($existing->sociamart_user_id) {
            return $this->fail('That email belongs to a different SociaMart account.');
        }

        // Email never verified in this app: whoever registered it chose the password, so drop it.
        // Previous Google users already proved the email with Google and have no password to confirm with.
        if (! $existing->hasVerifiedEmail() || $existing->google_id) {
            $this->link($existing, $smId, dropPassword: ! $existing->hasVerifiedEmail());

            return $this->signIn($request, $existing, $sm);
        }

        if (! $existing->password) {
            return $this->fail('Sign in to '.config('brand.name').' first, then connect SociaMart.');
        }

        // Verified password account: the owner must prove it with the password.
        $request->session()->put(self::PENDING, [
            'user_id' => $existing->id, 'sociamart_id' => $smId, 'expires' => now()->addMinutes(10)->timestamp,
        ]);

        return redirect()->route('sociamart.link');
    }

    public function showLink(Request $request): Response|RedirectResponse
    {
        if (! $user = $this->pendingUser($request)) {
            return $this->fail('That link request expired. Please sign in with SociaMart again.');
        }

        return Inertia::render('auth/SociaMartLink', ['email' => $user->email]);
    }

    public function confirmLink(Request $request): RedirectResponse
    {
        $request->validate(['password' => ['required', 'string']]);

        if (! $user = $this->pendingUser($request)) {
            return $this->fail('That link request expired. Please sign in with SociaMart again.');
        }

        if (! Hash::check($request->input('password'), $user->password)) {
            throw ValidationException::withMessages(['password' => 'The password is incorrect.']);
        }

        $this->link($user, $request->session()->pull(self::PENDING)['sociamart_id']);

        return $this->signIn($request, $user);
    }

    private function pendingUser(Request $request): ?User
    {
        $p = $request->session()->get(self::PENDING);
        if (! $p || $p['expires'] < now()->timestamp) {
            $request->session()->forget(self::PENDING);

            return null;
        }

        $user = User::find($p['user_id']);

        return $user && ! $user->sociamart_user_id && $user->password
            && ! User::where('sociamart_user_id', $p['sociamart_id'])->exists() ? $user : null;
    }

    private function link(User $user, string $smId, bool $dropPassword = false): void
    {
        $user->forceFill([
            'sociamart_user_id' => $smId,
            'google_id' => null, // old Google identity retired once SociaMart is linked
            // Only the email-match path proves the email; a signed-in user's own email is not checked here.
            ...($dropPassword ? ['email_verified_at' => now(), 'password' => null, 'remember_token' => Str::random(60)] : []),
        ])->save();

        // Whoever registered the unverified account must not keep a live session.
        if ($dropPassword && config('session.driver') === 'database') {
            DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
        }
    }

    private function signIn(Request $request, User $user, ?SocialUser $sm = null): RedirectResponse
    {
        // The link-with-password path has no SociaMart payload, so it skips provisioning: that user gets a store on their next sign-in.
        $home = '/dashboard';
        $sellerKey = $sm ? ($sm->seller_id ?: 'user:'.$sm->getId()) : null;
        if ($sm && ! $user->tenants()->exists()) {
            $provisioner = app(ProvisionSociaMartStore::class);

            if (! $provisioner->canCreateStore($sm->pos_role)) {
                return $this->fail('Only the SociaMart main account can create a store. Ask the store owner to add you as staff, then sign in again.');
            }

            $tenant = $provisioner->handle($user, $sellerKey, $sm->store_name ?: $user->name."'s Store", $sm->plan);
            if ($tenant->owner_id !== $user->id) {
                return $this->fail('A store already exists for this SociaMart seller under another account.');
            }
            $home = "/{$tenant->slug}/setup";
        } elseif ($sm) {
            // With the API on, SociaMart's staff list is the source of truth for every store the user belongs to (it also catches a
            // removed role when the payload carries no seller_id). On an API failure the last known roles stay.
            // null: no API in play, the payload applies in full. true: the API answered, the payload is ignored.
            // false: the API is on but failed: the payload may only take access away (removal, downgrade), never add.
            $viaApi = $this->syncFromApi($user);
            if ($viaApi !== true) {
                app(SyncSociaMartRole::class)->handle($user, $sellerKey, $sm->pos_role, downgradeOnly: $viaApi === false);
            }

            if (! TenantUser::where('user_id', $user->id)->where('is_active', true)->exists()) {
                return $this->fail('Your SociaMart account no longer has access to this store. Ask the store owner.');
            }

            if ($viaApi !== true) {
                $this->syncPlan($user, $sellerKey, $sm, downgradeOnly: $viaApi === false);
            }
        }

        if ($sm) {
            foreach ($user->tenants()->whereHas('sociamartLink', fn ($q) => $q->where('sync_enabled', true))->get() as $store) {
                SyncSociaMartProductsJob::dispatchFor($store);
            }
        }

        $request->session()->put('sociamart_checked_at', now()->timestamp); // see EnsureSociaMartSessionFresh

        if ($user->hasEnabledTwoFactorAuthentication()) {
            $request->session()->put('login', ['id' => $user->id, 'remember' => false]);

            return redirect('/two-factor-challenge');
        }

        Auth::login($user); // no remember cookie: it would outlive SociaMart removing a role
        $request->session()->regenerate();

        // A store created just now must be set up first, whatever page was intended.
        return $home === '/dashboard' ? redirect()->intended($home) : redirect($home);
    }

    /** Best effort: a bad plan in the payload must never block a sign-in. Only members of that seller's store can trigger it. */
    private function syncPlan(User $user, string $sellerKey, SocialUser $sm, bool $downgradeOnly = false): void
    {
        $tenant = Tenant::where('sociamart_seller_id', $sellerKey)->first();
        if (! $tenant || ! TenantUser::where('tenant_id', $tenant->id)->where('user_id', $user->id)->where('is_active', true)->exists()) {
            return;
        }

        try {
            app(SyncPlanFromSociaMart::class)->handle($tenant, $sm->plan, $sm->plan_status, $downgradeOnly);
        } catch (InvalidArgumentException $e) {
            logger()->warning('SociaMart plan not applied', ['tenant' => $tenant->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Pulls plan and staff from the SociaMart API for each linked store this user belongs to, within one short time budget
     * (about 8 seconds in all, 3 second timeout, one retry), so a sick API can never hang the sign-in.
     * Null when the API is off or the user has no linked store (the payload applies as before); true when every store synced;
     * false when any call failed (the payload may then only remove or lower access).
     */
    private function syncFromApi(User $user): ?bool
    {
        if (! config('sociamart.api_enabled')) {
            return null;
        }

        $tenants = $user->tenants()->whereHas('sociamartLink', fn ($q) => $q->where('sync_enabled', true))->get();
        if ($tenants->isEmpty()) {
            return null;
        }

        $api = app(SociaMartApiClient::class)->withBudget(8);
        $allOk = true;
        foreach ($tenants as $tenant) {
            $allOk = app(SyncSociaMartSeller::class)->handle($tenant, $api) && $allOk;
        }

        return $allOk;
    }

    private function fail(string $message): RedirectResponse
    {
        return redirect(Auth::check() ? '/dashboard' : '/login')->with('sociamart_error', $message);
    }
}
