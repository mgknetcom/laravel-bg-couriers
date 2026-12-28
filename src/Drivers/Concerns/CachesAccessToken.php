<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Drivers\Concerns;

use Closure;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * For APIs that hand out a short lived token (BOX NOW, Sameday). The token is
 * kept in the Laravel cache; on a 401 it is dropped and the call is retried
 * once with a fresh one.
 */
trait CachesAccessToken
{
    /**
     * Logs in and returns the token with its lifetime in seconds.
     *
     * @return array{0: string, 1: int}
     */
    abstract protected function fetchToken(): array;

    /** Adds the token to a request. */
    abstract protected function withAccessToken(PendingRequest $http, string $token): PendingRequest;

    /** What makes the token unique, for example the login name. */
    abstract protected function tokenOwner(): string;

    /**
     * @param  Closure(PendingRequest): Response  $call
     */
    protected function authorized(Closure $call): Response
    {
        $send = fn (): Response => $this->send(fn (PendingRequest $http): Response => $call($this->withAccessToken($http, $this->accessToken())));

        $response = $send();

        if ($this->tokenRejected($response)) {
            $this->cache->store($this->cacheStore())->forget($this->tokenKey());
            $response = $send();
        }

        return $response;
    }

    /** True when the courier refused the token, so it is fetched again once. */
    protected function tokenRejected(Response $response): bool
    {
        return $response->status() === 401;
    }

    protected function accessToken(): string
    {
        $store = $this->cache->store($this->cacheStore());
        $cached = $store->get($this->tokenKey());

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        [$token, $ttl] = $this->fetchToken();
        $store->put($this->tokenKey(), $token, max(60, $ttl));

        return $token;
    }

    private function tokenKey(): string
    {
        return 'bg-couriers:'.$this->name().':token:'.sha1($this->baseUrl().'|'.$this->tokenOwner());
    }
}
