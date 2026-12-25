<?php

namespace App\Modules\Organization\Application\Contracts;

use App\Models\User;

interface OrganizationApi
{
    /** Authorized identity including inactive employment, for retained operational history. */
    public function employeeIdentity(int $actor, int $employee): array;

    public function employees(int $actor, int $branch, string $search = '', bool $activeOnly = true): array;

    /** Scoped employment identity at the requested business date. No salary, rate or login authority. */
    public function employee(int $actor, int $employee, int $branch, string $date): array;

    /** Complete company set, including inactive branches; close and every branch's report authority required. */
    public function financialClosingBranches(int $actor): array;

    /** Internal projection for an already authorized source document. No permission grant. */
    public function documentCompany(int $actor): array;

    /** Active account and explicit branch scope; does not grant an operation. */
    public function projectScopedBranches(int $actor): array;

    /** @return list<array{id:int,name:string}> */
    public function projectScopedBranchOptions(int $actor): array;

    public function projectBranchMember(int $actor, int $branch): bool;

    /** Safe names only, for an authorized project assignment selector. */
    public function projectAssignees(int $actor, int $branch): array;

    /** Names only for retained participants in an authorized branch, including inactive accounts. */
    public function projectParticipantNames(int $actor, int $branch, array $users): array;

    public function inventoryScopes(int $actor): array;

    public function authorizeInventoryLookup(int $actor): void;

    public function authorizeWarehouseDirectory(int $actor): void;

    public function isAdministrator(int $actorId): bool;

    public function authorize(AuthorizeRequest $request): AuthorizeResult;

    public function getBranch(GetBranchRequest $request): GetBranchResult;

    /** @return list<array{id:int,code:string,name:string,address:?string,active:bool}> */
    public function listBranchesForPermission(AuthorizeRequest $request): array;

    /** Fixed approved roles for a security administrator configuring responsibility. */
    public function securityRoles(int $actorId): array;

    public function hasRole(int $actorId, int $roleId): bool;

    public function allowsSelfApproval(int $actorId, string $scope): bool;

    /**
     * Active, verified users and roles holding each permission code (read-only attribution).
     *
     * @param  list<string>  $permissionCodes
     * @return array<string, array{code:string,label:string,roles:list<string>,users:list<array{id:int,name:string}>}>
     */
    public function permissionHolders(int $actorId, array $permissionCodes): array;

    public function listAllowedWarehouses(ListAllowedWarehousesRequest $request): ListAllowedWarehousesResult;

    /** Authenticates an active, verified user linked to an active employee for mobile attendance. */
    public function authenticateMobileEmployee(string $email, string $password, string $businessDate): array;

    /** Verifies active user, email verification, session_version, and active employee employment for mobile Bearer tokens. */
    public function verifyMobileSessionActor(int $userId, int $employeeId, int $expectedSessionVersion, ?string $businessDate = null): array;

    /** Returns the User model instance owned by Organization for authenticated API request binding. */
    public function findVerifiedActiveUser(int $userId): ?User;

    /** Safe internal branch directory projection (id, code, name, address, active) for company 1. */
    public function companyBranches(): array;

    /** Scoped employee list across multiple authorized branches for M15/M01 HR directories. */
    public function employeesByBranches(int $actor, array $branchIds, string $search = '', bool $activeOnly = false): array;

    /** Active verified users in a branch eligible to be linked to an employee record. */
    public function linkableUsersForBranch(int $actor, int $branchId, ?int $currentUserId = null): array;

    /** Safe display names keyed by user id for an active verified ERP actor. */
    public function userDisplayNames(int $actor, array $userIds): array;

    /** True when the user is active, verified, and linked to an active employee on an active company branch. */
    public function hasActiveLinkedEmployee(int $userId, ?string $businessDate = null): bool;
}
