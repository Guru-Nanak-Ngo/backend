<?php

namespace App\Services\Availability;

use App\Models\Practitioner;
use Illuminate\Support\Collection;

/**
 * Shapes slots for the API: grouped per day, slots of different practitioners
 * starting at the same time merged ("any doctor").
 */
class SlotPresenter
{
    /**
     * @param  Collection<int, Slot>  $slots
     * @return array{timezone: string, days: list<array{date: string, slots: list<array<string, mixed>>}>}
     */
    public function present(Collection $slots, bool $withPractitioners): array
    {
        $open = $slots->filter(fn (Slot $slot) => $slot->remaining() > 0);
        $practitioners = $withPractitioners
            ? Practitioner::query()->with('user')->whereIn('id', $open->pluck('practitionerId')->unique())->get()->keyBy('id')
            : collect();

        $days = $open
            ->groupBy(fn (Slot $slot) => $slot->start->toDateString())
            ->map(fn (Collection $daySlots, string $date) => [
                'date' => $date,
                'slots' => $daySlots
                    ->groupBy(fn (Slot $slot) => $slot->start->toIso8601String())
                    ->map(function (Collection $sameTime) use ($withPractitioners, $practitioners): array {
                        $first = $sameTime->first();
                        $slot = [
                            'start' => $first->start->toIso8601String(),
                            'end' => $first->end->toIso8601String(),
                            'remaining' => $sameTime->sum(fn (Slot $item) => $item->remaining()),
                        ];

                        if ($withPractitioners) {
                            $slot['practitioners'] = $sameTime->map(fn (Slot $item) => [
                                'id' => $practitioners[$item->practitionerId]?->ulid,
                                'name' => $practitioners[$item->practitionerId]?->displayName(),
                                'remaining' => $item->remaining(),
                            ])->values()->all();
                        }

                        return $slot;
                    })
                    ->values()
                    ->all(),
            ])
            ->values()
            ->all();

        return ['timezone' => config('app.timezone'), 'days' => $days];
    }
}
