<?php

namespace App\Modules\Shipping\Support;

/**
 * One pincode's answer. `unknown` means Delhivery could not be asked
 * (no token, timeout, error) and is never cached or treated as serviceable.
 */
final readonly class Serviceability
{
    public const SERVICEABLE = 'serviceable';

    public const NOT_SERVICEABLE = 'not_serviceable';

    public const UNKNOWN = 'unknown';

    public function __construct(
        public string $pincode,
        public string $status,
        public bool $prepaid = false,
        public bool $cod = false,
        public bool $oda = false,
        public ?string $city = null,
        public ?string $district = null,
        public ?string $stateCode = null,
    ) {}

    public static function unknown(string $pincode): self
    {
        return new self($pincode, self::UNKNOWN);
    }

    public static function notServiceable(string $pincode): self
    {
        return new self($pincode, self::NOT_SERVICEABLE);
    }

    public function isServiceable(): bool
    {
        return $this->status === self::SERVICEABLE;
    }

    public function isUnknown(): bool
    {
        return $this->status === self::UNKNOWN;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $known = ! $this->isUnknown();

        return [
            'pincode' => $this->pincode,
            'status' => $this->status,
            'serviceable' => $known ? $this->isServiceable() : null,
            'prepaid' => $known ? $this->prepaid : null,
            'cod' => $known ? $this->cod : null,
            'oda' => $known ? $this->oda : null,
            'city' => $this->city,
            'district' => $this->district,
            'state_code' => $this->stateCode,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) $data['pincode'],
            (string) $data['status'],
            (bool) ($data['prepaid'] ?? false),
            (bool) ($data['cod'] ?? false),
            (bool) ($data['oda'] ?? false),
            $data['city'] ?? null,
            $data['district'] ?? null,
            $data['state_code'] ?? null,
        );
    }
}
