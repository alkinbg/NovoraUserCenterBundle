<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Risk;

/** IP-derived estimate, not the physical location of a person. */
final readonly class RiskLocation
{
    public ?float $latitude;
    public ?float $longitude;
    public ?float $accuracyKm;

    public function __construct(
        public string $country,
        ?float $latitude = null,
        ?float $longitude = null,
        ?float $accuracyKm = null,
    ) {
        if (!preg_match('/\A[A-Z]{2}\z/', $country)) {
            throw new \InvalidArgumentException('Provide an uppercase two-letter country code.');
        }
        if (null === $latitude && null === $longitude && null === $accuracyKm) {
            $this->latitude = $this->longitude = $this->accuracyKm = null;

            return;
        }
        if (null === $latitude || null === $longitude || null === $accuracyKm
            || !is_finite($latitude) || !is_finite($longitude) || !is_finite($accuracyKm)
            || abs($latitude) > 90 || abs($longitude) > 180 || $accuracyKm < 1 || $accuracyKm > 20020) {
            throw new \InvalidArgumentException('Location coordinates require a finite accuracy radius.');
        }
        $this->latitude = round($latitude, 1);
        $this->longitude = round($longitude, 1);
        // Include coordinate quantization uncertainty, rounded conservatively.
        $this->accuracyKm = min(20020.0, ceil($accuracyKm + ($this->latitude !== $latitude || $this->longitude !== $longitude ? 10 : 0)));
    }

    public function minimumDistance(self $other): ?float
    {
        if (null === $this->latitude || null === $this->longitude || null === $this->accuracyKm
            || null === $other->latitude || null === $other->longitude || null === $other->accuracyKm) {
            return null;
        }
        $lat1 = deg2rad($this->latitude);
        $lat2 = deg2rad($other->latitude);
        $a = sin(($lat2 - $lat1) / 2) ** 2 + cos($lat1) * cos($lat2) * sin(deg2rad($other->longitude - $this->longitude) / 2) ** 2;
        $distance = 6371 * 2 * asin(sqrt(max(0.0, min(1.0, $a))));

        return max(0.0, $distance - $this->accuracyKm - $other->accuracyKm);
    }
}
