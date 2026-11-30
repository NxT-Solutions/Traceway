<?php

declare(strict_types=1);

/*
| The sun times the planner's daylight line works out in the browser, in
| resources/js/lib/daylight.ts, are a port of PHP's date_sun_info. These are
| the reference values the DaylightLine stories expect from that port. Near
| the date line PHP's sun is a day off, so the port reads that day's own sun
| there (the NearTheDateLine story); none of these places is that close.
*/

it('pins the sun times the planner port must match, whatever the default zone', function (string $zone): void {
    $before = date_default_timezone_get();
    date_default_timezone_set($zone);

    try {
        $brussels = date_sun_info(mktime(12, 0, 0, 11, 29, 2026), 50.8503, 4.3517);
        $nextDay = date_sun_info(mktime(12, 0, 0, 11, 30, 2026), 50.8503, 4.3517);
        $polarNight = date_sun_info(mktime(12, 0, 0, 12, 21, 2026), 69.6492, 18.9553);
        $midnightSun = date_sun_info(mktime(12, 0, 0, 6, 21, 2026), 69.6492, 18.9553);
    } finally {
        date_default_timezone_set($before);
    }

    // Brussels: 08:20 sunrise, 16:41 sunset, and 17:19 at the end of civil twilight.
    expect($brussels['sunrise'])->toBe(1_795_936_809)
        ->and($brussels['sunset'])->toBe(1_795_966_895)
        ->and($brussels['civil_twilight_end'])->toBe(1_795_969_171)
        // The next day: 08:21 and 16:40.
        ->and($nextDay['sunrise'])->toBe(1_796_023_293)
        ->and($nextDay['sunset'])->toBe(1_796_053_254)
        // Tromsø: no sunrise in December, no sunset in June.
        ->and($polarNight['sunrise'])->toBeFalse()
        ->and($midnightSun['sunrise'])->toBeTrue()
        ->and($midnightSun['sunset'])->toBeTrue()
        ->and(date_default_timezone_get())->toBe($before);
})->with(['UTC', 'Pacific/Kiritimati', 'America/Los_Angeles']);
