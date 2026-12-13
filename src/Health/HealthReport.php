<?php

declare(strict_types=1);

namespace Cms\Health;

/**
 * The result of every check at one moment; its status is the worst of them.
 *
 * @internal
 */
final readonly class HealthReport
{
    /**
     * @param list<CheckResult> $checks
     */
    public function __construct(public \DateTimeImmutable $checkedAt, public array $checks) {}

    public function status(): HealthStatus
    {
        $status = HealthStatus::Ok;
        foreach ($this->checks as $check) {
            $status = $status->worse($check->status);
        }

        return $status;
    }

    public function check(string $name): ?CheckResult
    {
        foreach ($this->checks as $check) {
            if ($check->name === $name) {
                return $check;
            }
        }

        return null;
    }

    /**
     * @return array{status: string, checked_at: string, checks: list<array{name: string, status: string, message: string, parameters: array<string, string|int|float>, value: int|float|string|null}>}
     */
    public function toArray(): array
    {
        return [
            'status' => $this->status()->value,
            'checked_at' => $this->checkedAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'checks' => array_map(static fn(CheckResult $check): array => $check->toArray(), $this->checks),
        ];
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): ?self
    {
        if (!is_string($data['checked_at'] ?? null) || !is_array($data['checks'] ?? null)) {
            return null;
        }
        try {
            $at = new \DateTimeImmutable($data['checked_at'], new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
        $checks = [];
        foreach ($data['checks'] as $check) {
            $result = is_array($check) ? CheckResult::fromArray($check) : null;
            if ($result !== null) {
                $checks[] = $result;
            }
        }

        return new self($at, $checks);
    }
}
