<?php

namespace App\Http\Controllers\Vehicles;

use App\Domain\Shared\Services\AdminAuditService;
use App\Http\Controllers\Concerns\HandlesAdminContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Vehicles\ReorderFleetRequest;
use App\Models\Vehicle;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Saves the order an admin dragged on the Fleet page.
 *
 * The request lists only the vehicles the admin saw (one page, maybe filtered).
 * They keep the places they already occupy in the full fleet order and are
 * shuffled among those places; every other vehicle stays where it was. The
 * whole fleet is then renumbered 10, 20, 30… so equal sort_order values never
 * make the order ambiguous again. The same order is used by the bot, the
 * website, the timeline and the booking form.
 */
class FleetOrderController extends Controller
{
    use HandlesAdminContext;

    private const STEP = 10;

    public function __invoke(ReorderFleetRequest $request, AdminAuditService $audit): JsonResponse
    {
        /** @var list<int> $moved */
        $moved = array_map('intval', $request->validated('ids'));

        $changed = DB::transaction(function () use ($request, $audit, $moved): int {
            $vehicles = Vehicle::query()
                ->lockForUpdate()
                ->orderBy('sort_order')
                ->orderBy('name')
                ->orderBy('id')
                ->get(['id', 'sort_order']);

            $order = $vehicles->pluck('id')->map(fn ($id): int => (int) $id)->all();
            $slots = array_keys(array_filter($order, fn (int $id): bool => in_array($id, $moved, true)));

            foreach ($slots as $index => $slot) {
                $order[$slot] = $moved[$index];
            }

            $current = $vehicles->keyBy('id');
            $changed = 0;

            foreach ($order as $position => $id) {
                $vehicle = $current[$id];
                $old = (int) $vehicle->sort_order;
                $new = ($position + 1) * self::STEP;

                if ($old === $new) {
                    continue;
                }

                // Plain update: a new place in the list is not an edit of the vehicle itself.
                Vehicle::query()->whereKey($id)->toBase()->update(['sort_order' => $new]);
                $changed++;

                if (in_array($id, $moved, true)) {
                    $audit->record(
                        $this->admin($request),
                        $vehicle,
                        'vehicle.reordered',
                        ['sort_order' => $old],
                        ['sort_order' => $new],
                        $this->requestId($request),
                        $request->ip(),
                        $this->userAgent($request),
                    );
                }
            }

            return $changed;
        });

        return response()->json(['data' => ['changed' => $changed]]);
    }
}
