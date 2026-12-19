<?php

declare(strict_types=1);

namespace Prism\Harness\Fallback;

use InvalidArgumentException;

/**
 * One provider/model a run may be answered by (G-391.6).
 *
 * The primary binding is the run's own provider and model; every other one
 * comes from an explicit list the host wrote (the mode's `fallback` chain,
 * narrowed per run). Nothing else is ever a binding: there is no implicit
 * fallback, and nothing here is derived from what a provider returned.
 *
 * Compared EXACTLY, field by field. No trim, no case fold: a near-miss name
 * is a different binding, and a different binding is one the host did not
 * list (the shape of G-36).
 *
 * `account` names the rate-limit window the binding draws on. It never
 * selects credentials: core resolves each binding's credentials from its
 * own provider key, through its scoped registry (G-322), so a key never
 * follows a fallback hop.
 */
final readonly class FallbackBinding
{
    /** The identifier rule, spelled identically in all three languages. */
    public const PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._:\/@+-]{0,127}$/D';

    public function __construct(
        public string $provider,
        public string $model,
        public ?string $account = null,
    ) {
        foreach (['provider' => $provider, 'model' => $model, 'account' => $account] as $field => $value) {
            if ($value !== null && preg_match(self::PATTERN, $value) !== 1) {
                throw new InvalidArgumentException(sprintf('A fallback binding declares a malformed %s.', $field));
            }
        }
    }

    public function equals(self $other): bool
    {
        return $this->provider === $other->provider
            && $this->model === $other->model
            && $this->account === $other->account;
    }

    /** The limit windows this binding draws on: per account and provider. */
    public function windowKey(): string
    {
        return ($this->account ?? '')."\n".$this->provider;
    }

    /** @return array{provider: string, model: string, account: ?string} */
    public function toArray(): array
    {
        return ['provider' => $this->provider, 'model' => $this->model, 'account' => $this->account];
    }

    /**
     * A stored or declared binding, read strictly: exactly the keys
     * provider, model and optionally account. Null when it is not one.
     */
    public static function fromArray(mixed $value): ?self
    {
        if (! is_array($value) || array_is_list($value) && $value !== []) {
            return null;
        }
        foreach (array_keys($value) as $key) {
            if (! in_array($key, ['provider', 'model', 'account'], true)) {
                return null;
            }
        }
        $provider = $value['provider'] ?? null;
        $model = $value['model'] ?? null;
        $account = $value['account'] ?? null;
        if (! is_string($provider) || ! is_string($model) || ($account !== null && ! is_string($account))) {
            return null;
        }
        try {
            return new self($provider, $model, $account);
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
