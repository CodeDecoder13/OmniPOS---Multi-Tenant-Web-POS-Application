<?php

namespace App\Http\Controllers\Tenant;

use App\Enums\BusinessType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\ChangeBusinessTypeRequest;
use App\Http\Requests\Tenant\SettingsRequest;
use App\Models\Tenant;
use App\Models\Tenant\Branch;
use App\Services\SociaMart\LinkSociaMartStore;
use App\Services\SociaMart\SociaMartHealth;
use App\Services\Tenant\ActivityLogService;
use App\Services\Tenant\CategoryService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class SettingsController extends Controller
{
    public function edit(Request $request, string $tenantSlug): Response
    {
        $tenant = $request->attributes->get('current_tenant');

        return Inertia::render('tenant/settings/Index', [
            'settings' => $tenant->data ?? [],
            'businessType' => $tenant->business_type->value,
            'businessTypes' => BusinessType::options(),
            'isOwner' => $tenant->owner_id === $request->user()->id,
            'sociamart' => $this->sociamart($tenant),
        ]);
    }

    /** Link state and last-success times for the SociaMart card; null when the store is not linked or the link is switched off. */
    private function sociamart(Tenant $tenant): ?array
    {
        $link = config('sociamart.enabled') ? $tenant->sociamartLink : null;
        if (! $link) {
            return null;
        }

        $health = app(SociaMartHealth::class)->status($link);
        $iso = fn ($d) => $d?->toIso8601String();

        return [
            'sync_enabled' => $link->sync_enabled,
            'online_branch_id' => $link->online_branch_id,
            'api_enabled' => (bool) config('sociamart.api_enabled'),
            'branches' => Branch::where('tenant_id', $tenant->id)->orderBy('name')->get(['id', 'name']),
            'status' => $health['status'],
            'problems' => array_map(SociaMartHealth::describe(...), $health['problems']),
            'orders_at' => $iso($health['orders_at']),
            'plan_at' => $iso($health['plan_at']),
            'stock_at' => $iso($health['stock_at']),
            'products_at' => $iso($health['products_at']),
            'products_skipped' => $health['products_skipped'],
        ];
    }

    /** Owner only: switch the SociaMart sync on or off and pick the branch sold online. The branch must be this store's own. */
    public function updateSociamart(Request $request, string $tenantSlug, LinkSociaMartStore $link): RedirectResponse
    {
        $tenant = $request->attributes->get('current_tenant');
        abort_unless($tenant->owner_id === $request->user()->id && config('sociamart.enabled'), 403);

        $data = $request->validate(['sync_enabled' => ['required', 'boolean'], 'online_branch_id' => ['nullable', 'integer']]);

        try {
            $link->handle($tenant, $data['online_branch_id'] ?? null, (bool) $data['sync_enabled']);
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['online_branch_id' => $e->getMessage()]);
        }

        return back()->with('success', 'SociaMart settings saved.');
    }

    public function changeBusinessType(
        ChangeBusinessTypeRequest $request,
        string $tenantSlug,
        CategoryService $categories,
        ActivityLogService $log,
    ): RedirectResponse {
        $tenant = $request->attributes->get('current_tenant');

        abort_unless($tenant->owner_id === $request->user()->id, 403, 'Only the business owner can change the business type.');

        $new = BusinessType::from($request->validated('business_type'));

        if ($new !== $tenant->business_type) {
            $old = $tenant->business_type;
            try {
                $categories->resetForBusinessType($tenant, $new);
            } catch (\DomainException $e) {
                return back()->with('error', $e->getMessage());
            }
            $log->log($tenant, $request->user()->id, 'business_type.changed', null, null, [
                'from' => $old->value,
                'to' => $new->value,
            ]);
        }

        return redirect()
            ->route('tenant.settings.edit', ['tenant' => $tenant->slug])
            ->with('success', 'Business type changed. Products and categories were reset.');
    }

    public function update(SettingsRequest $request, string $tenantSlug): RedirectResponse
    {
        $tenant = $request->attributes->get('current_tenant');

        $tenant->update([
            'data' => array_merge($tenant->data ?? [], $request->validated()),
        ]);

        return redirect()
            ->route('tenant.settings.edit', ['tenant' => $tenant->slug])
            ->with('success', 'Settings saved successfully.');
    }
}
