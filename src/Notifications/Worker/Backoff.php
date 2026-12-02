<?php

declare(strict_types=1);

namespace App\Notifications\Worker;

/** Bounded exponential backoff with "equal jitter"; never shorter than the provider's Retry-After. */
final class Backoff
{
    /** @var callable(): float */
    private $random;

    /** @param (callable(): float)|null $random returns a float in [0, 1) */
    public function __construct(private readonly int $baseSeconds, private readonly int $maxSeconds, ?callable $random = null)
    {
        $this->random = $random ?? static fn (): float => mt_rand() / (mt_getrandmax() + 1);
    }

    public function delaySeconds(int $attempt, ?int $retryAfterSeconds = null): int
    {
        $attempt = max(1, $attempt);
        $exp = min($this->maxSeconds, $this->baseSeconds * (2 ** min(20, $attempt - 1)));
        $half = $exp / 2;
        $delay = (int) ceil($half + ($this->random)() * $half);
        if ($retryAfterSeconds !== null) {
            $delay = max($delay, $retryAfterSeconds);
        }

        return max(1, min($delay, max($this->maxSeconds, $retryAfterSeconds ?? 0)));
    }
}
