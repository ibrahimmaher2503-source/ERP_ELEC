<?php

namespace App\Modules\Organization\Application;

use App\Models\User;
use App\Modules\Organization\Application\Contracts\AuthorizeRequest;
use App\Modules\Organization\Application\Contracts\AuthorizeResult;
use App\Modules\Organization\Application\Contracts\ContractException;
use App\Modules\Organization\Application\Contracts\ErrorCode;
use App\Modules\Organization\Application\Contracts\GetBranchRequest;
use App\Modules\Organization\Application\Contracts\GetBranchResult;
use App\Modules\Organization\Application\Contracts\ListAllowedWarehousesRequest;
use App\Modules\Organization\Application\Contracts\ListAllowedWarehousesResult;
use App\Modules\Organization\Application\Contracts\OrganizationApi;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

final class OrganizationService implements OrganizationApi
{
    public function employeeIdentity(int $actor, int $employee): array
    {
        $row = DB::table('organization_employees')->find($employee);
        if (! $row) {
            throw new ContractException(ErrorCode::NotFound, 'هوية الموظف غير متاحة.');
        }
        $this->authorize(new AuthorizeRequest($actor, 'M01.employee_view', (int) $row->branch_id));

        return array_intersect_key((array) $row, array_flip(['id', 'code', 'name', 'branch_id', 'user_id', 'starts_on', 'ends_on', 'active', 'version']));
    }

    public function employees(int $actor, int $branch, string $search = '', bool $activeOnly = true): array
    {
        $this->authorize(new AuthorizeRequest($actor, 'M01.employee_view', $branch));
        abort_unless(mb_strlen($search) <= 200 && ! str_contains($search, "\0"), 422);

        return DB::table('organization_employees')->where('branch_id', $branch)->when($activeOnly, fn ($q) => $q->where('active', true))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'ilike', '%'.$search.'%')->orWhere('code', 'ilike', '%'.$search.'%')))
            ->orderBy('code')->limit(100)->get(['id', 'code', 'name', 'branch_id', 'starts_on', 'ends_on', 'active'])->map(fn ($r) => (array) $r)->all();
    }

    public function employee(int $actor, int $employee, int $branch, string $date): array
    {
        $this->authorize(new AuthorizeRequest($actor, 'M01.employee_view', $branch));
        Validator::make(['date' => $date], ['date' => 'required|date_format:Y-m-d'])->validate();
        $row = DB::table('organization_employees')->where('id', $employee)->where('branch_id', $branch)->first();
        if (! $row || ! $row->active || $row->starts_on > $date || ($row->ends_on !== null && $row->ends_on < $date)) {
            throw new ContractException(ErrorCode::ValidationFailed, 'توظيف الموظف غير متاح لهذا الفرع أو التاريخ.');
        }

        return array_intersect_key((array) $row, array_flip(['id', 'code', 'name', 'branch_id', 'user_id', 'starts_on', 'ends_on', 'active', 'version']));
    }

    public function financialClosingBranches(int $actor): array
    {
        PermissionAccess::forgetRequestSnapshot();
        $this->authorize(new AuthorizeRequest($actor, 'M11.period_close'));
        $branches = DB::table('branches')->where('company_id', 1)->orderBy('id')->get(['id', 'code', 'name', 'active']);
        if ($branches->isEmpty()) {
            throw new ContractException(ErrorCode::IncompleteSetup, 'يلزم وجود فروع الشركة لإقفال الفترة المالية.');
        }
        foreach ($branches as $branch) {
            $this->authorize(new AuthorizeRequest($actor, 'M11.report_view', (int) $branch->id));
        }

        return $branches->map(fn ($branch) => (array) $branch)->all();
    }

    public function documentCompany(int $actor): array
    {
        $this->actor($actor);
        $company = DB::table('companies')->where('setup_complete', true)->find(1, ['id', 'code', 'name', 'legal_name', 'tax_registration', 'address', 'currency', 'logo_path']);
        if (! $company || ! $company->legal_name || ! $company->address) {
            throw new ContractException(ErrorCode::IncompleteSetup, 'أكمل الاسم القانوني والعنوان الفعلي للشركة قبل الإصدار الرسمي.');
        }

        $identity = (array) $company;
        unset($identity['logo_path']);
        if ($company->logo_path) {
            $disk = Storage::disk('local');
            if (! $disk->exists($company->logo_path)) {
                throw new ContractException(ErrorCode::IncompleteSetup, 'استعد شعار الشركة الخاص قبل الإصدار الرسمي.');
            }
            $mime = $disk->mimeType($company->logo_path);
            abort_unless(in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true), 422);
            $identity['logo_data_uri'] = 'data:'.$mime.';base64,'.base64_encode($disk->get($company->logo_path));
        }

        return $identity;
    }

    private const BRANCH_FIELDS = ['id', 'company_id', 'code', 'name', 'active', 'address'];

    public function projectScopedBranches(int $actor): array
    {
        $this->actor($actor);

        return array_keys(array_filter(app(PermissionAccess::class)->scopedBranches($actor), fn ($branch) => $branch->active));
    }

    public function projectScopedBranchOptions(int $actor): array
    {
        $this->actor($actor);
        $branches = array_values(array_filter(app(PermissionAccess::class)->scopedBranches($actor), fn ($branch) => $branch->active));
        usort($branches, fn ($a, $b) => strcmp($a->name, $b->name));

        return array_map(fn ($branch) => ['id' => (int) $branch->id, 'name' => (string) $branch->name], $branches);
    }

    public function projectBranchMember(int $actor, int $branch): bool
    {
        $this->actor($actor);

        return (bool) (app(PermissionAccess::class)->scopedBranches($actor)[$branch]->active ?? false);
    }

    public function projectAssignees(int $actor, int $branch): array
    {
        if (! $this->projectBranchMember($actor, $branch)) {
            throw new ContractException(ErrorCode::Forbidden, 'يلزم نطاق فرع.');
        }

        return DB::table('users as u')
            ->where('u.active', true)
            ->whereNotNull('u.email_verified_at')
            ->where(function ($q) use ($branch) {
                $q->whereExists(fn ($s) => $s->selectRaw('1')->from('user_branch_scopes as bs')->whereColumn('bs.user_id', 'u.id')->where('bs.branch_id', $branch))
                    ->orWhereExists(fn ($r) => $r->selectRaw('1')->from('user_roles as ur')->join('roles as ro', 'ro.id', '=', 'ur.role_id')->whereColumn('ur.user_id', 'u.id')->where('ro.code', 'Administrator'));
            })
            ->orderBy('u.name')
            ->get(['u.id', 'u.name'])
            ->map(fn ($u) => (array) $u)
            ->all();
    }

    public function projectParticipantNames(int $actor, int $branch, array $users): array
    {
        if (! $this->projectBranchMember($actor, $branch)) {
            throw new ContractException(ErrorCode::Forbidden, 'يلزم نطاق فرع.');
        }

        return DB::table('users as u')
            ->whereIn('u.id', $users)
            ->where(function ($q) use ($branch) {
                $q->whereExists(fn ($s) => $s->selectRaw('1')->from('user_branch_scopes as bs')->whereColumn('bs.user_id', 'u.id')->where('bs.branch_id', $branch))
                    ->orWhere(fn ($a) => $a->where('u.active', true)->whereNotNull('u.email_verified_at')->whereExists(fn ($r) => $r->selectRaw('1')->from('user_roles as ur')->join('roles as ro', 'ro.id', '=', 'ur.role_id')->whereColumn('ur.user_id', 'u.id')->where('ro.code', 'Administrator')));
            })
            ->pluck('u.name', 'u.id')
            ->all();
    }

    public function inventoryScopes(int $actor): array
    {
        $this->actor($actor);

        return app(PermissionAccess::class)->inventoryScopes($actor);
    }

    public function authorizeInventoryLookup(int $actor): void
    {
        foreach ($this->inventoryScopes($actor) as $scope) {
            if ($scope['permissions'] !== []) {
                return;
            }
        }
        throw new ContractException(ErrorCode::Forbidden, 'يتطلب البحث في المخزون صلاحية مستودع سارية.');
    }

    public function authorizeWarehouseDirectory(int $actor): void
    {
        $user = $this->actor($actor);
        $access = app(PermissionAccess::class);
        if ($access->allows($user, 'M01.security_admin') || $access->isAutoScopedAdministrator($actor)) {
            return;
        }
        throw new ContractException(ErrorCode::Forbidden, 'العملية أو النطاق غير مصرح بهما.');
    }

    public function isAdministrator(int $actorId): bool
    {
        $user = app(PermissionAccess::class)->actor($actorId);

        return (bool) $user?->active && app(PermissionAccess::class)->isAutoScopedAdministrator($actorId);
    }

    public function authorize(AuthorizeRequest $request): AuthorizeResult
    {
        $actor = $this->actor($request->actorId);
        if (! app(PermissionAccess::class)->allows($actor, $request->permissionCode, $request->recordBranchId, $request->warehouseId)) {
            throw new ContractException(ErrorCode::Forbidden, 'العملية أو النطاق غير مصرح بهما.');
        }
        if ($request->warehouseId !== null && ! str_ends_with($request->permissionCode, '_view') && $request->permissionCode !== 'M06.export'
            && ! DB::table('branches')->where('id', $request->recordBranchId)->where('active', true)->exists()) {
            throw new ContractException(ErrorCode::Forbidden, 'لا يقبل الفرع غير النشط عمليات المستودعات.');
        }
        $fields = match ($request->permissionCode) {
            'M01.branch_view' => self::BRANCH_FIELDS,
            'M01.company_view' => ['id', 'code', 'name', 'legal_name', 'tax_registration', 'address', 'currency'],
            'M01.user_view' => ['id', 'name', 'email', 'active', 'branch_id', 'gender', 'created_at', 'last_login_at'],
            default => [],
        };
        $this->fields($request->requestedFields, $fields);

        return new AuthorizeResult($request->requestedFields, $request->recordBranchId === null ? [] : [$request->recordBranchId], $request->warehouseId === null ? [] : [$request->warehouseId]);
    }

    public function getBranch(GetBranchRequest $request): GetBranchResult
    {
        $actor = $this->actor($request->actorId);
        $this->query($request->scopeBranchId, $request->warehouseIds, $request->filters, $request->page, $request->pageSize);
        if ($request->branchId < 1) {
            throw new ContractException(ErrorCode::ValidationFailed, 'معرّف الفرع غير صالح.');
        }
        $fields = $request->requestedFields ?: self::BRANCH_FIELDS;
        $this->fields($fields, self::BRANCH_FIELDS);
        if (($request->scopeBranchId !== null && $request->scopeBranchId !== $request->branchId) || $request->warehouseIds !== [] || ! app(OrganizationAccess::class)->branchAllows($actor, 'M01.branch_view', $request->branchId)) {
            throw new ContractException(ErrorCode::NotFound, 'الفرع غير متاح.');
        }
        $branch = DB::table('branches')->where('id', $request->branchId)->where('company_id', 1)->first($fields);
        if (! $branch) {
            throw new ContractException(ErrorCode::NotFound, 'الفرع غير متاح.');
        }

        return new GetBranchResult((array) $branch);
    }

    public function listAllowedWarehouses(ListAllowedWarehousesRequest $request): ListAllowedWarehousesResult
    {
        $this->actor($request->actorId);
        $this->query($request->scopeBranchId, $request->warehouseIds, $request->filters, $request->page, $request->pageSize);
        $map = app(PermissionAccess::class)->warehouseScopeMap($request->actorId);
        if ($request->scopeBranchId !== null) {
            $map = array_filter($map, fn ($branchId) => $branchId === $request->scopeBranchId);
        }
        if ($request->warehouseIds !== []) {
            $map = array_intersect_key($map, array_flip($request->warehouseIds));
        }
        $ids = array_keys($map);
        sort($ids);
        $total = count($ids);

        return new ListAllowedWarehousesResult(array_map('intval', array_slice($ids, ($request->page - 1) * $request->pageSize, $request->pageSize)), $request->page, $request->pageSize, $total);
    }

    public function listBranchesForPermission(AuthorizeRequest $request): array
    {
        $actor = $this->actor($request->actorId);
        if ((PermissionCatalog::DEFINITIONS[$request->permissionCode][1] ?? null) !== 'branch' || $request->warehouseId !== null || $request->requestedFields !== []) {
            throw new ContractException(ErrorCode::Forbidden, 'يلزم تصريح مقيد بنطاق فرع.');
        }
        $rows = app(PermissionAccess::class)->permissionBranches($actor->id, $request->permissionCode);

        return $request->recordBranchId === null ? $rows : array_values(array_filter($rows, fn ($row) => $row['id'] === $request->recordBranchId));
    }

    public function securityRoles(int $actorId): array
    {
        $this->authorize(new AuthorizeRequest($actorId, 'M01.security_admin'));

        return DB::table('roles')->whereIn('code', array_keys(PermissionCatalog::ROLES))->orderBy('id')->get(['id', 'code', 'name'])->map(fn ($r) => (array) $r)->all();
    }

    public function hasRole(int $actorId, int $roleId): bool
    {
        $this->actor($actorId);

        return DB::table('user_roles')->where('user_id', $actorId)->where('role_id', $roleId)->exists();
    }

    public function allowsSelfApproval(int $actorId, string $scope): bool
    {
        return app(SelfApprovalPolicy::class)->allows($actorId, $scope);
    }

    public function permissionHolders(int $actorId, array $permissionCodes): array
    {
        $actor = $this->actor($actorId);
        $access = app(PermissionAccess::class);
        $allowed = $access->allows($actor, 'M11.setup_view')
            || $access->allows($actor, 'M01.security_admin')
            || $access->permissionBranches($actor->id, 'M01.user_view') !== [];
        if (! $allowed) {
            throw new ContractException(ErrorCode::Forbidden, 'صلاحية عرض المسؤوليات غير متاحة.');
        }

        $result = [];
        foreach (array_unique(array_filter($permissionCodes, fn ($c) => is_string($c) && isset(PermissionCatalog::DEFINITIONS[$c]))) as $code) {
            $roles = DB::table('roles as r')
                ->where(function ($q) use ($code): void {
                    $q->where('r.code', 'Administrator')
                        ->orWhereExists(fn ($rp) => $rp->selectRaw('1')->from('role_permissions as p')->whereColumn('p.role_id', 'r.id')->where('p.permission_code', $code));
                })
                ->orderBy('r.id')
                ->pluck('r.name')
                ->all();

            $users = DB::table('users as u')
                ->where('u.active', true)
                ->whereNotNull('u.email_verified_at')
                ->where(function ($q) use ($code): void {
                    $q->whereExists(fn ($r) => $r->selectRaw('1')->from('user_roles as ur')->join('roles as ro', 'ro.id', '=', 'ur.role_id')->whereColumn('ur.user_id', 'u.id')->where('ro.code', 'Administrator'))
                        ->orWhereExists(fn ($rp) => $rp->selectRaw('1')->from('user_roles as ur')->join('role_permissions as p', 'p.role_id', '=', 'ur.role_id')->whereColumn('ur.user_id', 'u.id')->where('p.permission_code', $code))
                        ->orWhereExists(fn ($ag) => $ag->selectRaw('1')->from('access_grants as g')->whereColumn('g.user_id', 'u.id')->where('g.permission_code', $code));
                })
                ->orderBy('u.name')
                ->get(['u.id', 'u.name'])
                ->map(fn ($u) => ['id' => (int) $u->id, 'name' => (string) $u->name])
                ->all();

            $result[$code] = [
                'code' => $code,
                'label' => PermissionCatalog::DEFINITIONS[$code][0],
                'roles' => $roles,
                'users' => $users,
            ];
        }

        return $result;
    }

    public function authenticateMobileEmployee(string $email, string $password, string $businessDate): array
    {
        Validator::make(['date' => $businessDate], ['date' => 'required|date_format:Y-m-d'])->validate();
        $normalized = mb_strtolower(trim($email));
        if ($normalized === '' || $password === '') {
            return ['ok' => false, 'reason' => 'INVALID_CREDENTIALS'];
        }
        $user = DB::table('users')->whereRaw('lower(email) = ?', [$normalized])->first();
        if (! $user || ! Hash::check($password, (string) $user->password)) {
            return [
                'ok' => false,
                'reason' => 'INVALID_CREDENTIALS',
                'user_id' => $user ? (int) $user->id : null,
            ];
        }
        if (! $user->active) {
            return ['ok' => false, 'reason' => 'ACCOUNT_INACTIVE', 'user_id' => (int) $user->id];
        }
        if (! $user->email_verified_at) {
            return ['ok' => false, 'reason' => 'ACCOUNT_UNVERIFIED', 'user_id' => (int) $user->id];
        }
        $employee = DB::table('organization_employees')->where('user_id', $user->id)->first();
        if (! $employee) {
            return ['ok' => false, 'reason' => 'EMPLOYEE_NOT_LINKED', 'user_id' => (int) $user->id];
        }
        if (! $employee->active || $employee->starts_on > $businessDate || ($employee->ends_on !== null && $employee->ends_on < $businessDate)) {
            return [
                'ok' => false,
                'reason' => 'EMPLOYEE_INACTIVE',
                'user_id' => (int) $user->id,
                'employee_id' => (int) $employee->id,
                'branch_id' => (int) $employee->branch_id,
            ];
        }
        $branch = DB::table('branches')->where('id', $employee->branch_id)->where('company_id', 1)->first(['id', 'code', 'name', 'address', 'active']);
        if (! $branch || ! $branch->active) {
            return [
                'ok' => false,
                'reason' => 'PRIMARY_BRANCH_INACTIVE',
                'user_id' => (int) $user->id,
                'employee_id' => (int) $employee->id,
                'branch_id' => (int) $employee->branch_id,
            ];
        }

        DB::table('users')->where('id', $user->id)->update(['last_login_at' => now()]);

        return [
            'ok' => true,
            'user' => [
                'id' => (int) $user->id,
                'name' => (string) $user->name,
                'email' => (string) $user->email,
                'session_version' => (int) $user->session_version,
            ],
            'employee' => [
                'id' => (int) $employee->id,
                'code' => (string) $employee->code,
                'name' => (string) $employee->name,
                'branch_id' => (int) $employee->branch_id,
                'job_title' => $employee->job_title,
                'starts_on' => (string) $employee->starts_on,
                'ends_on' => $employee->ends_on,
                'active' => (bool) $employee->active,
            ],
            'primary_branch' => [
                'id' => (int) $branch->id,
                'code' => (string) $branch->code,
                'name' => (string) $branch->name,
                'address' => $branch->address,
                'active' => (bool) $branch->active,
            ],
        ];
    }

    public function verifyMobileSessionActor(int $userId, int $employeeId, int $expectedSessionVersion, ?string $businessDate = null): array
    {
        if ($businessDate !== null) {
            Validator::make(['date' => $businessDate], ['date' => 'required|date_format:Y-m-d'])->validate();
        }
        $user = DB::table('users')->where('id', $userId)->first();
        if (! $user || ! $user->active || ! $user->email_verified_at) {
            return ['ok' => false, 'reason' => 'ACCOUNT_INACTIVE'];
        }
        if ((int) $user->session_version !== $expectedSessionVersion) {
            return ['ok' => false, 'reason' => 'SESSION_REVOKED'];
        }
        $employee = DB::table('organization_employees')
            ->where('id', $employeeId)
            ->where('user_id', $userId)
            ->first();
        if (! $employee || ! $employee->active) {
            return ['ok' => false, 'reason' => 'EMPLOYEE_INACTIVE'];
        }
        if ($businessDate !== null && ($employee->starts_on > $businessDate || ($employee->ends_on !== null && $employee->ends_on < $businessDate))) {
            return ['ok' => false, 'reason' => 'EMPLOYEE_OUTSIDE_EMPLOYMENT_DATES'];
        }
        $branch = DB::table('branches')->where('id', $employee->branch_id)->where('company_id', 1)->first(['id', 'code', 'name', 'address', 'active']);
        if (! $branch) {
            return ['ok' => false, 'reason' => 'PRIMARY_BRANCH_NOT_FOUND'];
        }

        return [
            'ok' => true,
            'user' => [
                'id' => (int) $user->id,
                'name' => (string) $user->name,
                'email' => (string) $user->email,
                'session_version' => (int) $user->session_version,
            ],
            'employee' => [
                'id' => (int) $employee->id,
                'code' => (string) $employee->code,
                'name' => (string) $employee->name,
                'branch_id' => (int) $employee->branch_id,
                'job_title' => $employee->job_title,
                'starts_on' => (string) $employee->starts_on,
                'ends_on' => $employee->ends_on,
                'active' => (bool) $employee->active,
            ],
            'primary_branch' => [
                'id' => (int) $branch->id,
                'code' => (string) $branch->code,
                'name' => (string) $branch->name,
                'address' => $branch->address,
                'active' => (bool) $branch->active,
            ],
        ];
    }

    public function findVerifiedActiveUser(int $userId): ?User
    {
        $user = $userId > 0 ? User::find($userId) : null;
        if (! $user?->active || ! $user->email_verified_at) {
            return null;
        }

        return $user;
    }

    public function companyBranches(): array
    {
        return DB::table('branches')
            ->where('company_id', 1)
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'address', 'active'])
            ->map(fn ($b) => [
                'id' => (int) $b->id,
                'code' => (string) $b->code,
                'name' => (string) $b->name,
                'address' => $b->address,
                'active' => (bool) $b->active,
            ])
            ->all();
    }

    public function employeesByBranches(int $actor, array $branchIds, string $search = '', bool $activeOnly = false): array
    {
        $actorModel = $this->actor($actor);
        $access = app(PermissionAccess::class);
        $ids = array_values(array_unique(array_filter(array_map('intval', $branchIds), fn ($id) => $id > 0)));
        if ($ids === []) {
            return [];
        }
        foreach ($ids as $branchId) {
            if (! $access->allows($actorModel, 'M15.view', $branchId) && ! $access->allows($actorModel, 'M01.employee_view', $branchId)) {
                throw new ContractException(ErrorCode::Forbidden, 'العملية أو النطاق غير مصرح بهما.');
            }
        }
        abort_unless(mb_strlen($search) <= 200 && ! str_contains($search, "\0"), 422);

        return DB::table('organization_employees')
            ->whereIn('branch_id', $ids)
            ->when($activeOnly, fn ($q) => $q->where('active', true))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'ilike', '%'.$search.'%')->orWhere('code', 'ilike', '%'.$search.'%')))
            ->orderBy('code')
            ->limit(500)
            ->get(['id', 'code', 'name', 'branch_id', 'user_id', 'job_title', 'starts_on', 'ends_on', 'active'])
            ->map(fn ($r) => (array) $r)
            ->all();
    }

    public function linkableUsersForBranch(int $actor, int $branchId, ?int $currentUserId = null): array
    {
        $this->authorize(new AuthorizeRequest($actor, 'M01.user_view', $branchId));

        return DB::table('users as u')
            ->where('u.active', true)
            ->whereNotNull('u.email_verified_at')
            ->where(function ($q) use ($branchId): void {
                $q->whereExists(fn ($s) => $s->selectRaw('1')->from('user_branch_scopes as bs')->whereColumn('bs.user_id', 'u.id')->where('bs.branch_id', $branchId))
                    ->orWhereExists(fn ($r) => $r->selectRaw('1')->from('user_roles as ur')->join('roles as ro', 'ro.id', '=', 'ur.role_id')->whereColumn('ur.user_id', 'u.id')->where('ro.code', 'Administrator'));
            })
            ->where(function ($q) use ($currentUserId): void {
                $q->whereNotExists(fn ($e) => $e->selectRaw('1')->from('organization_employees as emp')->whereColumn('emp.user_id', 'u.id'));
                if ($currentUserId !== null && $currentUserId > 0) {
                    $q->orWhere('u.id', $currentUserId);
                }
            })
            ->orderBy('u.name')
            ->get(['u.id', 'u.name', 'u.email'])
            ->map(fn ($u) => ['id' => (int) $u->id, 'name' => (string) $u->name, 'email' => (string) $u->email])
            ->all();
    }

    public function userDisplayNames(int $actor, array $userIds): array
    {
        $this->actor($actor);
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), fn ($id) => $id > 0)));
        if ($ids === []) {
            return [];
        }

        return DB::table('users')->whereIn('id', $ids)->pluck('name', 'id')->all();
    }

    public function hasActiveLinkedEmployee(int $userId, ?string $businessDate = null): bool
    {
        if ($userId < 1) {
            return false;
        }
        if ($businessDate !== null) {
            Validator::make(['date' => $businessDate], ['date' => 'required|date_format:Y-m-d'])->validate();
        }
        $date = $businessDate ?? now('Africa/Cairo')->toDateString();

        $user = DB::table('users')->where('id', $userId)->first(['id', 'active', 'email_verified_at']);
        if (! $user || ! $user->active || ! $user->email_verified_at) {
            return false;
        }

        $employee = DB::table('organization_employees')
            ->where('user_id', $userId)
            ->first(['id', 'branch_id', 'active', 'starts_on', 'ends_on']);
        if (! $employee || ! $employee->active || $employee->starts_on > $date || ($employee->ends_on !== null && $employee->ends_on < $date)) {
            return false;
        }

        return DB::table('branches')
            ->where('id', $employee->branch_id)
            ->where('company_id', 1)
            ->where('active', true)
            ->exists();
    }

    private function actor(int $id): User
    {
        $actor = app(PermissionAccess::class)->actor($id);
        if (! $actor?->active || ! $actor->email_verified_at) {
            throw new ContractException(ErrorCode::Forbidden, 'يلزم حساب نشط ومؤكد.');
        }

        return $actor;
    }

    private function fields(array $requested, array $allowed): void
    {
        if (! array_is_list($requested) || count($requested) > 100 || array_filter($requested, fn ($field) => ! is_string($field)) || array_diff($requested, $allowed)) {
            throw new ContractException(ErrorCode::Forbidden, 'الحقول المطلوبة غير متاحة.');
        }
    }

    private function query(?int $scopeBranchId, array $warehouseIds, array $filters, int $page, int $pageSize): void
    {
        if (($scopeBranchId !== null && $scopeBranchId < 1) || $page < 1 || $pageSize < 1 || $pageSize > 100 || ! array_is_list($warehouseIds) || count($warehouseIds) > 100 || array_filter($warehouseIds, fn ($id) => ! is_int($id) || $id < 1) || $filters !== []) {
            throw new ContractException(ErrorCode::ValidationFailed, 'سياق البحث غير صالح أو غير مدعوم.');
        }
    }
}
