<?php

declare(strict_types=1);

namespace Rts\Application;

use Rts\Domain\Repository\StaffRepository;
use Rts\Domain\Staff\StaffRole;
use Rts\Domain\Staff\StaffSession;
use Rts\Domain\Staff\StaffUser;

/**
 * Staff sign-in for the operator screens (CLAUDE.md §19.2).
 *
 * The operator screens show customer names, masked numbers, addresses and
 * order values. Until this existed they were only safe on a developer's own
 * machine; this is what lets the application sit on a public hostname.
 *
 * Choices, each fail-closed:
 *
 *  - **Passwords** are hashed with `password_hash` (bcrypt or better) and
 *    compared with `password_verify`. An unknown email still runs a verify
 *    against a dummy hash, so the response time does not reveal which emails
 *    exist.
 *  - **Sessions** are 32 random bytes in a cookie; only the SHA-256 of the
 *    value is stored. The cookie is `Secure`, `HttpOnly`, `SameSite=Strict`
 *    and `__Host-` prefixed, so it is never sent over plain HTTP, never
 *    readable by script, never sent on a cross-site request, and cannot be
 *    planted by a sibling subdomain.
 *  - **Expiry is absolute**, not sliding: a stolen cookie dies on schedule.
 *  - **Rate limiting**: after 5 failures for one email, or 20 from one
 *    address, within 15 minutes, sign-in is refused with the same generic
 *    message as a wrong password.
 *  - **Every failure reads the same.** "Email or password is incorrect" for a
 *    wrong password, an unknown email, a disabled account and a lockout alike.
 */
final class StaffAuth
{
    public const COOKIE = '__Host-rts_staff';
    public const MIN_PASSWORD_LENGTH = 12;
    public const GENERIC_FAILURE = 'Email or password is incorrect, or sign-in is temporarily locked. Try again later.';

    private const WINDOW_MILLIS = 15 * 60 * 1000;
    private const MAX_FAILURES_PER_EMAIL = 5;
    private const MAX_FAILURES_PER_ADDRESS = 20;

    /** A real bcrypt hash of a random string, verified when the email is unknown. */
    private const DUMMY_HASH = '$2y$10$eaXmeFoWQE52tnqpbhReDugsnmOkIwUmTn5ONxjJNhYHG6cm3BS72';

    public function __construct(
        private readonly StaffRepository $staff,
        private readonly Clock $clock,
        private readonly int $sessionTtlSeconds = 8 * 3600,
    ) {
    }

    /**
     * Adds a staff account, or resets the password of an existing one.
     *
     * Resetting also signs the account out everywhere: a password change that
     * leaves the old sessions alive does not remove a compromised session.
     */
    public function setPassword(string $email, string $password, StaffRole $role = StaffRole::ADMIN): StaffUser
    {
        $email = strtolower(trim($email));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('not a valid email address');
        }
        if (mb_strlen($password) < self::MIN_PASSWORD_LENGTH) {
            throw new \InvalidArgumentException(sprintf('password must be at least %d characters', self::MIN_PASSWORD_LENGTH));
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);
        $now = $this->clock->now();
        $existing = $this->staff->findByEmail($email);

        $user = $existing === null
            ? new StaffUser('stf_' . bin2hex(random_bytes(8)), $email, $hash, $role, true, $now)
            : new StaffUser($existing->staffId, $email, $hash, $role, true, $existing->createdAtMillis, $existing->lastLoginAtMillis);

        $this->staff->save($user);
        $this->staff->revokeSessionsFor($user->staffId, $now);

        return $user;
    }

    /** Disables an account and ends every session it holds. */
    public function disable(string $email): bool
    {
        $user = $this->staff->findByEmail($email);
        if ($user === null) {
            return false;
        }

        $this->staff->save($user->withActive(false));
        $this->staff->revokeSessionsFor($user->staffId, $this->clock->now());

        return true;
    }

    /**
     * @return array{ok:bool,cookie?:string,session?:StaffSession} the raw
     *         cookie value is returned exactly once, here, to be set on the
     *         response. It is not stored anywhere.
     */
    public function signIn(string $email, string $password, string $remoteAddress): array
    {
        $now = $this->clock->now();
        $emailHash = hash('sha256', 'email:' . strtolower(trim($email)));
        $ipHash = hash('sha256', 'ip:' . $remoteAddress);

        $failures = $this->staff->failedAttemptsSince($emailHash, $ipHash, $now - self::WINDOW_MILLIS);
        $locked = $failures['email'] >= self::MAX_FAILURES_PER_EMAIL
            || $failures['ip'] >= self::MAX_FAILURES_PER_ADDRESS;

        $user = $this->staff->findByEmail($email);
        // Verify even when the answer is already "no", so timing is the same
        // for a locked account, an unknown email and a wrong password.
        $passwordOk = password_verify($password, $user?->passwordHash ?? self::DUMMY_HASH);

        if ($locked || $user === null || !$user->active || !$passwordOk) {
            $this->staff->recordLoginAttempt($emailHash, $ipHash, false, $now);

            return ['ok' => false];
        }

        if (password_needs_rehash($user->passwordHash, PASSWORD_DEFAULT)) {
            $this->staff->save($user->withPasswordHash(password_hash($password, PASSWORD_DEFAULT)));
        }

        $this->staff->recordLoginAttempt($emailHash, $ipHash, true, $now);
        $this->staff->markLogin($user->staffId, $now);

        $cookie = bin2hex(random_bytes(32));
        $session = new StaffSession(
            hash('sha256', $cookie),
            $user->staffId,
            bin2hex(random_bytes(32)),
            $now,
            $now + $this->sessionTtlSeconds * 1000,
        );
        $this->staff->saveSession($session);

        return ['ok' => true, 'cookie' => $cookie, 'session' => $session];
    }

    /**
     * The signed-in staff member for a request, or null.
     *
     * Null for a missing cookie, an unknown one, an expired or revoked
     * session, and a session whose account has since been disabled.
     *
     * @param array<string,mixed> $server
     * @return array{user:StaffUser,session:StaffSession}|null
     */
    public function current(array $server): ?array
    {
        $cookie = self::cookieFrom($server);
        if ($cookie === null) {
            return null;
        }

        $session = $this->staff->findSession(hash('sha256', $cookie));
        if ($session === null || !$session->isLiveAt($this->clock->now())) {
            return null;
        }

        $user = $this->staff->find($session->staffId);
        if ($user === null || !$user->active) {
            return null;
        }

        return ['user' => $user, 'session' => $session];
    }

    public function signOut(StaffSession $session): void
    {
        $this->staff->revokeSession($session->sessionHash, $this->clock->now());
    }

    public function setCookieHeader(string $value): string
    {
        return sprintf(
            '%s=%s; Path=/; Max-Age=%d; Secure; HttpOnly; SameSite=Strict',
            self::COOKIE,
            $value,
            $this->sessionTtlSeconds,
        );
    }

    public static function clearCookieHeader(): string
    {
        return self::COOKIE . '=; Path=/; Max-Age=0; Secure; HttpOnly; SameSite=Strict';
    }

    /**
     * True when a state-changing request plainly came from this site.
     *
     * The `Origin` header must be present and name the host the request was
     * sent to. Every current browser sends it on a POST; a request without one
     * is refused rather than given the benefit of the doubt.
     *
     * @param array<string,mixed> $server
     */
    public static function isSameOrigin(array $server): bool
    {
        $origin = (string) ($server['HTTP_ORIGIN'] ?? '');
        $host = (string) ($server['HTTP_HOST'] ?? '');
        if ($origin === '' || $host === '') {
            return false;
        }

        $originHost = parse_url($origin, PHP_URL_HOST);
        $originPort = parse_url($origin, PHP_URL_PORT);
        $origin = $originHost === null || $originHost === false
            ? ''
            : strtolower($originHost) . ($originPort !== null && $originPort !== false ? ':' . $originPort : '');

        return $origin !== '' && hash_equals(strtolower($host), $origin);
    }

    /** @param array<string,mixed> $server */
    private static function cookieFrom(array $server): ?string
    {
        $header = (string) ($server['HTTP_COOKIE'] ?? '');
        foreach (explode(';', $header) as $pair) {
            [$name, $value] = array_pad(explode('=', trim($pair), 2), 2, '');
            if ($name === self::COOKIE && preg_match('/^[0-9a-f]{64}$/', $value) === 1) {
                return $value;
            }
        }

        return null;
    }
}
