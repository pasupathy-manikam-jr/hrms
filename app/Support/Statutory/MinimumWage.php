<?php

namespace App\Support\Statutory;

use Carbon\CarbonInterface;

/**
 * The national minimum monthly wage. Used only to warn: part-time workers may be paid less for fewer hours, and
 * apprentices and domestic workers are outside the Order.
 */
class MinimumWage
{
    /**
     * First day => sen a month. Add a line when a new Order is gazetted.
     *
     * RM1,700: Minimum Wages Order 2024 [P.U.(A) 376/2024], from 1 February 2025 for employers with five or more
     * employees and from 1 August 2025 for everyone. The Order itself could not be opened when this was written
     * (29 December 2026), only search results quoting it. Budget 2027 announced RM2,000 from June 2027; no Order
     * for it had been found by then, so it is not here yet.
     */
    public const MONTHLY = ['2025-02-01' => 170000];

    /**
     * The monthly minimum in sen on a day; 0 before the first Order listed.
     */
    public static function on(CarbonInterface $day): int
    {
        return (int) collect(self::MONTHLY)->last(fn (int $amount, string $from) => $from <= $day->toDateString(), 0);
    }
}
