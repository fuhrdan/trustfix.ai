<?php

namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Validation\ValidationException;

class AppointmentTime
{
    public static function zone(string $zone): DateTimeZone
    {
        if (!in_array($zone, DateTimeZone::listIdentifiers(DateTimeZone::ALL), true) && $zone !== 'UTC') {
            throw ValidationException::withMessages(['timezone' => 'Choose a valid IANA timezone.']);
        }
        return new DateTimeZone($zone);
    }

    /**
     * Resolve a wall-clock minute to exactly one UTC instant. Never normalize
     * spring-forward gaps or silently pick one of two fall-back times.
     */
    public static function local(string $value, string $zone, string $field): DateTimeImmutable
    {
        if (!preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}\z/', $value)) {
            throw ValidationException::withMessages([$field => 'Enter a valid date and time.']);
        }
        $tz = self::zone($zone);
        $utc = new DateTimeZone('UTC');
        $wall = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, $utc);
        if (!$wall || $wall->format('Y-m-d\TH:i') !== $value) {
            throw ValidationException::withMessages([$field => 'Enter a valid date and time.']);
        }
        $seconds = $wall->getTimestamp();
        $matches = [];
        foreach ($tz->getTransitions($seconds - 172800, $seconds + 172800) as $transition) {
            $candidate = (new DateTimeImmutable('@'.($seconds - $transition['offset'])))->setTimezone($tz);
            if ($candidate->format('Y-m-d\TH:i') === $value) {
                $matches[$candidate->getTimestamp()] = $candidate;
            }
        }
        if (count($matches) !== 1) {
            throw ValidationException::withMessages([$field => 'This time is skipped or repeated by a timezone change. Choose another time.']);
        }
        return reset($matches)->setTimezone($utc);
    }

    public static function interval(array $data): array
    {
        $start = self::local($data['start_local'], $data['timezone'], 'start_local');
        $end = self::local($data['end_local'], $data['timezone'], 'end_local');
        $now = now()->getTimestamp();
        if ($start->getTimestamp() <= $now || $start->getTimestamp() > $now + 366 * 86400) {
            throw ValidationException::withMessages(['start_local' => 'Choose a future start within the next year.']);
        }
        if ($end->getTimestamp() <= $start->getTimestamp() || $end->getTimestamp() - $start->getTimestamp() > 86400) {
            throw ValidationException::withMessages(['end_local' => 'End must be after start, within 24 hours.']);
        }
        return [$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')];
    }
}
