<?php

use App\Domain\StayRange;
use App\Models\Apartment;
use App\Models\Reservation;
use Illuminate\Support\Facades\DB;

/*
 * How the slots are stored. Overlaps are rejected by the actions (see
 * CreateReservationTest and friends); the database has no overlap constraint.
 */

beforeEach(function () {
    $this->apartment = Apartment::factory()->create();
});

test('the model derives the slots from dates and flags', function () {
    $reservation = Reservation::factory()->for($this->apartment)->between('2026-11-10', '2026-11-12')->create([
        'early_check_in' => true,
    ]);

    $stay = StayRange::make('2026-11-10', '2026-11-12', earlyCheckIn: true);

    expect($reservation->start_slot)->toBe($stay->startSlot)
        ->and($reservation->end_slot)->toBe($stay->endSlot);

    $reservation->update(['late_check_out' => true]);

    expect($reservation->fresh()->end_slot)->toBe($stay->endSlot + 1);
});


test('a morning checkout and an afternoon check-in coexist', function () {
    Reservation::factory()->for($this->apartment)->between('2026-11-10', '2026-11-12')->create();
    Reservation::factory()->for($this->apartment)->between('2026-11-12', '2026-11-14')->create();

    expect($this->apartment->reservations()->count())->toBe(2);
});


test('different apartments never collide', function () {
    Reservation::factory()->for($this->apartment)->between('2026-11-10', '2026-11-14')->create();
    Reservation::factory()->for(Apartment::factory())->between('2026-11-10', '2026-11-14')->create();

    expect(Reservation::count())->toBe(2);
});

test('a cancelled reservation no longer occupies the apartment', function () {
    $cancelled = Reservation::factory()->for($this->apartment)->between('2026-11-10', '2026-11-14')->create();
    $cancelled->delete();

    Reservation::factory()->for($this->apartment)->between('2026-11-10', '2026-11-14')->create();

    expect(Reservation::count())->toBe(1)
        ->and(Reservation::withTrashed()->count())->toBe(2);
});

test('the connection reads committed data, so the overlap check after lockForUpdate sees the latest reservations', function () {
    $level = DB::selectOne('select @@transaction_isolation as level')->level;

    expect($level)->toBe('READ-COMMITTED');
});
