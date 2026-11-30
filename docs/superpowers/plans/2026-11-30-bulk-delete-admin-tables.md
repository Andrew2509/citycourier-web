# Bulk Delete Buttons on Admin Tables — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add one "Hapus Semua" button to admin Pesanan, Kurir, and Pengiriman tables. One action hard-deletes every row in that table after an exact `HAPUS SEMUA` typed confirmation.

**Architecture:** Work directly on Laravel `main` at `C:\laragon\www\City-Courier-web`. Add two new DELETE endpoints (`admin.orders.destroy-all`, `admin.couriers.destroy-all`) and reuse the existing shipment endpoint (`admin.shipments.destroy-all`). Use one shared Blade confirmation partial on all three pages. Add two route→permission mappings. Keep existing single-row delete behavior unchanged.

**Tech Stack:** Laravel, Blade, PHPUnit feature tests, Spatie permissions.

**Spec:** `C:\laragon\www\City-Courier-web\docs\superpowers\specs\2026-11-30-bulk-delete-admin-tables-design.md`

## Global Constraints

- Work on Laravel `main`. Do not push.
- No migration, `SoftDeletes`, archive, restore, checkbox selection, or row filters.
- Confirmation token is exactly `HAPUS SEMUA`, case-sensitive.
- Use existing permissions only: `orders.delete`, `couriers.edit`, `shipments.delete`.
- Super-admin bypass stays unchanged.
- Existing single-row delete actions stay unchanged.
- Declare `/delete-all` routes before any `/{id}` route with the same HTTP method.
- Show unfiltered totals: `$statusCounts['all']` on Orders and Shipments, `$stats['total']` on Couriers.
- Use existing UI classes: `page-actions`, `modal-backdrop`, `modal-panel`, `modal-header`, `modal-body`, `form-input`, `btn btn-danger`, `btn btn-secondary`, `cc-icon`.

## Review Focus

- `admin.orders.destroy-all` maps to `orders.delete`; `admin.couriers.destroy-all` maps to `couriers.edit`; `admin.shipments.destroy-all` already maps to `shipments.delete`.
- Route order prevents `delete-all` from being captured as `{order}` or `{shipment}`.
- Every page button is guarded by `@canPerm` with the same permission as its endpoint.
- Modal input must reject anything except `HAPUS SEMUA`.
- New order/courier controllers reject a wrong or missing `confirmation`, then leave rows intact.
- Shipment backend is not changed; only the button/modal is added.

---

### Task 0: Preflight and commit design documents

**Files:**

- Already written: `docs/superpowers/specs/2026-11-30-bulk-delete-admin-tables-design.md`
- Being written: `docs/superpowers/plans/2026-11-30-bulk-delete-admin-tables.md`

**Interfaces:**

- Consumes: Laravel `main` at `0d1c4c4`, clean except the two docs.
- Produces: design doc and plan committed together before code changes.

- [ ] **Step 1: Confirm preflight**

```bash
git status --short --branch --untracked-files=all
git rev-parse --short HEAD
git rev-parse --short origin/main
```

Expected: branch `main`; only the two `docs/superpowers/...bulk-delete...` files listed as untracked; `HEAD` and `origin/main` both `0d1c4c4`.

- [ ] **Step 2: Commit docs**

```bash
git add docs/superpowers/specs/2026-11-30-bulk-delete-admin-tables-design.md docs/superpowers/plans/2026-11-30-bulk-delete-admin-tables.md
git commit -m "docs: plan bulk delete admin tables"
```

Expected: one new commit; working tree clean.

---

### Task 1: Add shared confirmation partial and Orders bulk delete

**Files:**

- Add: `resources/views/admin/partials/delete-all-confirm.blade.php`
- Modify: `routes/web.php`
- Modify: `app/Http/Controllers/AdminController.php`
- Modify: `app/Http/Middleware/CheckMenuPermission.php`
- Modify: `resources/views/admin/orders.blade.php`
- Add: `tests/Feature/AdminBulkDeleteTest.php`

**Interfaces:**

- Route: `DELETE /admin/orders/delete-all` → name `admin.orders.destroy-all` → `AdminController@destroyAllOrders`.
- Permission: `orders.delete`.
- New controller signature: `public function destroyAllOrders(Request $request)`.
- Request body from modal: `confirmation=HAPUS SEMUA`.
- Wrong or missing confirmation: redirect back with `error` = `Konfirmasi harus HAPUS SEMUA.` and no deletion.
- Success: redirect `admin.orders` with `success` = `Semua data pesanan berhasil dihapus.`
- Partial inputs: `$action`, `$total`, `$subject`, `$title`. For Orders: `route('admin.orders.destroy-all')`, `$statusCounts['all']`, `pesanan`, `Hapus Semua Pesanan?`.
- Button text: `Hapus Semua`; modal submit text: `Hapus Semua`; busy text: `Menghapus…`.

- [ ] **Step 1: Write failing tests**

Create `tests/Feature/AdminBulkDeleteTest.php` with this setup and helpers:

```php
<?php

namespace Tests\Feature;

use App\Models\Courier;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use Tests\Traits\CreatesPaymentWalletSchema;

class AdminBulkDeleteTest extends TestCase
{
    use CreatesPaymentWalletSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->runPaymentWalletMigrations();
        $this->setUpSpatiePermissionsForAdminTests();
    }

    private function adminWithPermissions(array $permissions): User
    {
        $role = Role::firstOrCreate([
            'name' => 'bulk-admin-' . Str::lower(Str::random(8)),
            'guard_name' => 'web',
        ]);

        $role->syncPermissions(array_map(function (string $name): Permission {
            return Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }, $permissions));

        $user = User::create([
            'name' => 'Bulk Admin',
            'email' => Str::lower(Str::random(8)) . '@city.test',
            'role' => 'staff',
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function createOrder(string $number): Order
    {
        return Order::create([
            'order_number' => $number,
            'customer_name' => 'Customer ' . $number,
            'customer_phone' => '081234567890',
            'pickup_address' => 'Jl. Darmo No. 1',
            'delivery_address' => 'Jl. Ahmad Yani No. 2',
            'status' => 'pending',
        ]);
    }

    private function createCourier(string $email): Courier
    {
        $user = User::create([
            'name' => 'Courier ' . $email,
            'email' => $email,
            'role' => 'courier',
        ]);

        return Courier::create([
            'user_id' => $user->id,
            'vehicle_type' => 'motor',
            'is_verified' => true,
            'is_active' => true,
        ]);
    }

    private function createShipment(string $number): Shipment
    {
        return Shipment::create([
            'shipment_number' => $number,
            'customer_name' => 'Customer ' . $number,
            'customer_phone' => '081234567890',
            'sender_name' => 'Sender',
            'sender_phone' => '081234567891',
            'receiver_name' => 'Receiver',
            'receiver_phone' => '081234567892',
            'status' => 'pending',
        ]);
    }
}
```

Add these Orders tests:

- `test_orders_page_shows_bulk_delete_button_only_with_orders_delete`: acting as `adminWithPermissions(['orders.view'])`, GET `route('admin.orders')`, assert status 200, `assertDontSee('Hapus Semua')`; then acting as `adminWithPermissions(['orders.view', 'orders.delete'])`, GET same route, assert status 200, `assertSee('Hapus Semua')`, `assertSee(route('admin.orders.destroy-all'), false)`, `assertSee('HAPUS SEMUA')`.
- `test_admin_can_delete_all_orders`: create two orders, acting as `adminWithPermissions(['orders.view', 'orders.delete'])`, `delete(route('admin.orders.destroy-all'), ['confirmation' => 'HAPUS SEMUA'])`, assert redirect `route('admin.orders')`, session success `Semua data pesanan berhasil dihapus.`, assert `Order::count() === 0`.
- `test_order_bulk_delete_rejects_wrong_confirmation`: create two orders, acting as permitted admin, `delete(route('admin.orders.destroy-all'), ['confirmation' => 'hapus semua'])`, assert session error `Konfirmasi harus HAPUS SEMUA.`, assert `Order::count() === 2`.
- `test_user_without_orders_delete_cannot_delete_all_orders`: create two orders, acting as `adminWithPermissions(['orders.view'])`, same DELETE with valid confirmation, assert redirect `route('admin.dashboard')`, session error `Anda tidak memiliki izin untuk mengakses halaman ini.`, assert `Order::count() === 2`.

- [ ] **Step 2: Run failing tests**

```bash
php artisan test --filter=AdminBulkDeleteTest
```

Expected: failures because `admin.orders.destroy-all` is not defined and no button exists.

- [ ] **Step 3: Add the shared partial**

Create `resources/views/admin/partials/delete-all-confirm.blade.php`. Required behavior:

- Root: `<div id="bulkDeleteModal" class="modal-backdrop hidden">` with `.modal-panel`, `.modal-header`, `.modal-body`, `.modal-footer` style classes already present in admin views.
- Header title: `{{ $title }}`.
- Body text shows total and subject, e.g. `Total: <strong>{{ $total }}</strong> {{ $subject }} akan dihapus permanen.`
- Warning text states no undo: `Tindakan ini tidak dapat dibatalkan.`
- Label: `Ketik <strong>HAPUS SEMUA</strong> untuk melanjutkan.`
- Input: `type="text"`, `id="bulkDeleteConfirmation"`, `class="form-input"`, `autocomplete="off"`, `required`.
- Inline error node: `id="bulkDeleteError"`, hidden by default.
- Form: `method="POST"`, `action="{{ $action }}"`, `@csrf`, `@method('DELETE')`.
- Cancel button: `type="button"`, class `btn btn-secondary`, calls `closeBulkDeleteModal()`.
- Submit button: `type="submit"`, `id="bulkDeleteSubmit"`, class `btn btn-danger`, text `Hapus Semua`.
- JS functions `openBulkDeleteModal()` and `closeBulkDeleteModal()` toggle `hidden`/`flex` on `bulkDeleteModal`.
- On open: clear input, clear error, enable submit, restore submit text `Hapus Semua`.
- On submit: compare `input.value === 'HAPUS SEMUA'`. If different, prevent default, show error `Konfirmasi harus HAPUS SEMUA.`, focus input. If equal, disable submit, set text `Menghapus…`.
- No new CSS files and no external JS dependency.

- [ ] **Step 4: Add Orders route**

In `routes/web.php`, inside the admin group under `// Orders`, insert before `Route::get('/orders/{order}', ...)`:

```php
Route::delete('/orders/delete-all', [AdminController::class, 'destroyAllOrders'])->name('orders.destroy-all');
```

Expected order: `/orders/delete-all` line appears before `/orders/{order}` and `/orders/{order}` DELETE.

- [ ] **Step 5: Add Orders permission mapping**

In `app/Http/Middleware/CheckMenuPermission.php`, inside `$routePermissionMap` under `// Orders`, add:

```php
'admin.orders.destroy-all' => 'orders.delete',
```

- [ ] **Step 6: Add controller method**

In `app/Http/Controllers/AdminController.php`, add after `destroyOrder()` and before the final class brace. Use one shared helper so Task 2 can reuse the same exact confirmation check:

```php
private function validateBulkDeleteConfirmation(Request $request): ?\Illuminate\Http\RedirectResponse
{
    if ($request->input('confirmation') === 'HAPUS SEMUA') {
        return null;
    }

    return back()->with('error', 'Konfirmasi harus HAPUS SEMUA.');
}

public function destroyAllOrders(Request $request)
{
    if ($redirect = $this->validateBulkDeleteConfirmation($request)) {
        return $redirect;
    }

    Order::query()->delete();

    return redirect()->route('admin.orders')
        ->with('success', 'Semua data pesanan berhasil dihapus.');
}
```

`Request` is already imported. Do not change `destroyOrder()`. Task 2 reuses `validateBulkDeleteConfirmation()`; do not duplicate its body.

- [ ] **Step 7: Add Orders button**

In `resources/views/admin/orders.blade.php`, inside `.page-actions`, after the total badge, add:

```blade
@canPerm('orders.delete')
    @include('admin.partials.delete-all-confirm', [
        'action' => route('admin.orders.destroy-all'),
        'total' => $statusCounts['all'],
        'subject' => 'pesanan',
        'title' => 'Hapus Semua Pesanan?',
    ])
@endcanPerm
```

Use `$statusCounts['all']`, not `$orders->total()`, so the count is unfiltered.

- [ ] **Step 8: Run Orders tests**

```bash
php artisan test --filter=AdminBulkDeleteTest
```

Expected: all current `AdminBulkDeleteTest` tests pass. Courier and shipment tests are added in later tasks.

- [ ] **Step 9: Commit Task 1**

```bash
git add routes/web.php app/Http/Controllers/AdminController.php app/Http/Middleware/CheckMenuPermission.php resources/views/admin/orders.blade.php resources/views/admin/partials/delete-all-confirm.blade.php tests/Feature/AdminBulkDeleteTest.php
git commit -m "feat: add bulk delete for admin orders"
```

---

### Task 2: Add Couriers bulk delete

**Files:**

- Modify: `routes/web.php`
- Modify: `app/Http/Controllers/AdminController.php`
- Modify: `app/Http/Middleware/CheckMenuPermission.php`
- Modify: `resources/views/admin/couriers.blade.php`
- Modify: `tests/Feature/AdminBulkDeleteTest.php`

**Interfaces:**

- Route: `DELETE /admin/couriers/delete-all` → name `admin.couriers.destroy-all` → `AdminController@destroyAllCouriers`.
- Permission: `couriers.edit`.
- New controller signature: `public function destroyAllCouriers(Request $request)`.
- Wrong or missing confirmation: redirect back with `error` = `Konfirmasi harus HAPUS SEMUA.` and no deletion.
- Success: redirect `admin.couriers` with `success` = `Semua data kurir berhasil dihapus.`
- Partial inputs: `route('admin.couriers.destroy-all')`, `$stats['total']`, `kurir`, `Hapus Semua Kurir?`.
- Courier user accounts remain; only `couriers` rows and DB-cascaded courier data are deleted.

- [ ] **Step 1: Write failing Courier tests**

Add to `AdminBulkDeleteTest.php`:

- `test_couriers_page_shows_bulk_delete_button_only_with_couriers_edit`: GET `route('admin.couriers')` as `adminWithPermissions(['couriers.view'])`, assert 200 and no `Hapus Semua`; then as `adminWithPermissions(['couriers.view', 'couriers.edit'])`, assert 200, `Hapus Semua`, `route('admin.couriers.destroy-all')`, and `HAPUS SEMUA`.
- `test_admin_can_delete_all_couriers`: create two couriers, acting as permitted admin, `delete(route('admin.couriers.destroy-all'), ['confirmation' => 'HAPUS SEMUA'])`, assert redirect `route('admin.couriers')`, session success `Semua data kurir berhasil dihapus.`, assert `Courier::count() === 0`.
- `test_courier_bulk_delete_rejects_wrong_confirmation`: create two couriers, use `confirmation` = `HAPUS SEMUA ` (trailing space), assert session error, assert `Courier::count() === 2`.
- `test_user_without_couriers_edit_cannot_delete_all_couriers`: create two couriers, acting as `adminWithPermissions(['couriers.view'])`, valid confirmation, assert redirect `route('admin.dashboard')`, session error, assert `Courier::count() === 2`.

- [ ] **Step 2: Run failing tests**

```bash
php artisan test --filter=AdminBulkDeleteTest
```

Expected: new Courier tests fail on undefined route and missing button.

- [ ] **Step 3: Add Couriers route**

In `routes/web.php`, under `// Couriers`, insert before `Route::put('/couriers/{courier}', ...)`:

```php
Route::delete('/couriers/delete-all', [AdminController::class, 'destroyAllCouriers'])->name('couriers.destroy-all');
```

- [ ] **Step 4: Add Couriers permission mapping**

In `CheckMenuPermission.php`, under `// Couriers`, add:

```php
'admin.couriers.destroy-all' => 'couriers.edit',
```

- [ ] **Step 5: Add controller method**

In `AdminController.php`, after `destroyAllOrders()`. Reuse the helper created in Task 1; do not duplicate the confirmation check:

```php
public function destroyAllCouriers(Request $request)
{
    if ($redirect = $this->validateBulkDeleteConfirmation($request)) {
        return $redirect;
    }

    Courier::query()->delete();

    return redirect()->route('admin.couriers')
        ->with('success', 'Semua data kurir berhasil dihapus.');
}
```

`Courier` and `Request` are already imported.

- [ ] **Step 6: Add Couriers button**

In `resources/views/admin/couriers.blade.php`, inside `.page-actions` near line 80, after the existing Tambah Kurir button, add:

```blade
@canPerm('couriers.edit')
    @include('admin.partials.delete-all-confirm', [
        'action' => route('admin.couriers.destroy-all'),
        'total' => $stats['total'],
        'subject' => 'kurir',
        'title' => 'Hapus Semua Kurir?',
    ])
@endcanPerm
```

Use `$stats['total']`, not `$couriers->total()`, so the count is unfiltered. Do not touch `addCourierModal` or its JS.

- [ ] **Step 7: Run tests**

```bash
php artisan test --filter=AdminBulkDeleteTest
```

Expected: all Orders and Couriers tests pass.

- [ ] **Step 8: Commit Task 2**

```bash
git add routes/web.php app/Http/Controllers/AdminController.php app/Http/Middleware/CheckMenuPermission.php resources/views/admin/couriers.blade.php tests/Feature/AdminBulkDeleteTest.php
git commit -m "feat: add bulk delete for admin couriers"
```

---

### Task 3: Add Shipments bulk delete button to existing endpoint

**Files:**

- Modify: `resources/views/admin/shipments/index.blade.php`
- Modify: `tests/Feature/AdminBulkDeleteTest.php`

**Interfaces:**

- Reuse existing `DELETE /admin/shipments/delete-all`, name `admin.shipments.destroy-all`, controller `ShipmentController@destroyAll`.
- Permission mapping already exists: `admin.shipments.destroy-all` → `shipments.delete`.
- Success message already exists: `Semua data pengiriman berhasil dihapus.`
- Partial inputs: `route('admin.shipments.destroy-all')`, `$statusCounts['all']`, `pengiriman`, `Hapus Semua Pengiriman?`.
- Do not modify the existing route, controller, or permission map for shipments.

- [ ] **Step 1: Write failing Shipment tests**

Add to `AdminBulkDeleteTest.php`:

- `test_shipments_page_shows_bulk_delete_button_only_with_shipments_delete`: GET `route('admin.shipments.index')` as `adminWithPermissions(['shipments.view'])`, assert 200 and no `Hapus Semua`; then as `adminWithPermissions(['shipments.view', 'shipments.delete'])`, assert 200, `Hapus Semua`, `route('admin.shipments.destroy-all')`, and `HAPUS SEMUA`.
- `test_admin_can_delete_all_shipments_through_existing_endpoint`: create two shipments, acting as permitted admin, `delete(route('admin.shipments.destroy-all'))`, assert redirect `route('admin.shipments.index')`, session success `Semua data pengiriman berhasil dihapus.`, assert `Shipment::count() === 0`.
- `test_user_without_shipments_delete_cannot_delete_all_shipments`: create two shipments, acting as `adminWithPermissions(['shipments.view'])`, DELETE existing route, assert redirect `route('admin.dashboard')`, session error, assert `Shipment::count() === 2`.

- [ ] **Step 2: Run failing tests**

```bash
php artisan test --filter=AdminBulkDeleteTest
```

Expected: only the new Shipments UI test fails; endpoint tests should already pass.

- [ ] **Step 3: Add Shipments button**

In `resources/views/admin/shipments/index.blade.php`, inside `.page-actions`, after the Tambah Pengiriman Baru link and before the total badge, add:

```blade
@canPerm('shipments.delete')
    @include('admin.partials.delete-all-confirm', [
        'action' => route('admin.shipments.destroy-all'),
        'total' => $statusCounts['all'],
        'subject' => 'pengiriman',
        'title' => 'Hapus Semua Pengiriman?',
    ])
@endcanPerm
```

Use `$statusCounts['all']`, not `$shipments->total()`.

- [ ] **Step 4: Run tests**

```bash
php artisan test --filter=AdminBulkDeleteTest
```

Expected: all Orders, Couriers, and Shipments tests pass.

- [ ] **Step 5: Commit Task 3**

```bash
git add resources/views/admin/shipments/index.blade.php tests/Feature/AdminBulkDeleteTest.php
git commit -m "feat: add bulk delete button for admin shipments"
```

---

### Task 4: Final verification gate

**Files:** no source edits expected.

- [ ] **Step 1: Run focused tests**

```bash
php artisan test --filter=AdminBulkDeleteTest
```

Expected: PASS, no skipped tests.

- [ ] **Step 2: Verify route order and names**

```bash
php artisan route:list --name=admin.orders --except-vendor
php artisan route:list --name=admin.couriers --except-vendor
php artisan route:list --name=admin.shipments --except-vendor
```

Expected: `admin.orders.destroy-all` appears before `admin.orders.detail` and `admin.orders.destroy`; `admin.couriers.destroy-all` appears before courier parameter routes; `admin.shipments.destroy-all` remains before `admin.shipments.show`.

- [ ] **Step 3: Verify partial reuse and permission guards**

```bash
grep -rn "partials.delete-all-confirm" resources/views/admin
grep -n "admin.orders.destroy-all\|admin.couriers.destroy-all" app/Http/Middleware/CheckMenuPermission.php
grep -n "HAPUS SEMUA" app/Http/Controllers/AdminController.php
```

Expected: three view includes, two new permission lines, one shared exact confirmation comparison in `AdminController.php`.

- [ ] **Step 4: Verify original proof feature still passes**

```bash
php artisan test --filter=ProofPhotoTrackingTest
```

Expected: PASS. This guards the feature preserved before this task.

- [ ] **Step 5: Check working tree and diff**

```bash
git diff --check
git status --short --branch
git log --oneline origin/main..HEAD
```

Expected: no whitespace errors; clean tree; four new commits above `0d1c4c4`.

- [ ] **Step 6: No push**

Do not push. Ask the user before any push.

## Self-Review Against Spec

- Three pages covered: Orders, Couriers, Shipments.
- One button per page; no checkbox or filter scope.
- Exact typed confirmation `HAPUS SEMUA` enforced in shared modal and in new server endpoints.
- Existing permissions reused; no permission records added.
- Existing single-row delete actions untouched.
- Hard delete with no migration, `SoftDeletes`, archive, or undo.
- Unfiltered totals passed to modal.
- Existing shipment endpoint reused; only UI added.
- Focused tests pin button visibility, permission denial, confirmation rejection, and all rows deleted.
