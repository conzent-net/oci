<?php

declare(strict_types=1);

namespace OCI\Identity\Repository;

interface UserRepositoryInterface
{
    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array;

    /**
     * @return array<string, mixed>|null
     */
    public function findByEmail(string $email): ?array;

    /**
     * List users, enriched with their canonical subscription and site counts.
     *
     * $subscriptionStatus filters on the canonical subscription: a status
     * ('active', 'trialing', 'past_due', 'cancelled', 'expired'), 'paying'
     * (active + trialing), or 'none' (no subscription row at all).
     *
     * @return array<int, array<string, mixed>>
     */
    public function findAll(?string $role = null, ?string $search = null, bool $includeDeleted = false, int $limit = 50, int $offset = 0, ?string $subscriptionStatus = null): array;

    public function countAll(?string $role = null, ?string $search = null, bool $includeDeleted = false, ?string $subscriptionStatus = null): int;

    /**
     * List users from oci_users alone: no subscription, site or payment data.
     *
     * For operator tools that run on every edition. findAll() joins the cloud
     * billing tables, whose columns a self-hosted database does not have.
     * Never returns the password hash.
     *
     * @return list<array<string, mixed>>
     */
    public function findPlain(?string $role = null, ?string $search = null, bool $includeDeleted = false, int $limit = 50, int $offset = 0): array;

    /**
     * Count users by the status of their canonical subscription.
     *
     * Keys: active, trialing, past_due, cancelled, expired, none.
     *
     * @return array<string, int>
     */
    public function countBySubscriptionStatus(bool $includeDeleted = false): array;

    /**
     * @param array<string, mixed> $data
     */
    public function create(array $data): int;

    /**
     * @param array<string, mixed> $data
     */
    public function update(int $id, array $data): void;

    public function softDelete(int $id): void;

    public function restore(int $id): void;

    public function destroy(int $id): void;

    public function updateRole(int $id, string $role): void;

    public function setActive(int $id, bool $active): void;

    public function resetLoginAttempts(int $id): void;

    /**
     * Get active sessions for a user.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getUserSessions(int $userId): array;

    /**
     * Destroy all sessions for a user.
     */
    public function destroyUserSessions(int $userId): void;

    /**
     * Destroy every session of a user except one (persistent ones included).
     * With no session to keep, every session goes.
     *
     * @return int the number of sessions ended
     */
    public function destroyUserSessionsExcept(int $userId, ?string $keepSessionId): int;

    /**
     * Remove a user's "trust this device" tokens, so every device is asked
     * for the second factor again. The TOTP secret itself is not touched.
     *
     * @return int the number of devices revoked
     */
    public function revokeTrustedDevices(int $userId): int;

    /**
     * @return array<string, mixed>|null
     */
    public function getUserCompany(int $userId): ?array;

    /**
     * @param array<string, mixed> $data
     */
    public function upsertUserCompany(int $userId, array $data): void;

    /**
     * Count users by role.
     *
     * @return array<string, int>
     */
    public function countByRole(): array;
}
