<?php

namespace App\Http\Controllers;

use App\Models\TicketingCustomer;
use App\Services\TicketingApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Search of Ticketing customers not yet in FiberMap, for filling a port's customer from Ticketing. */
class TicketingCustomerController extends Controller
{
    public function index(Request $request, TicketingApi $api): JsonResponse
    {
        abort_unless($request->user()->canEditNetwork(), 403);

        $data = $request->validate(['q' => ['nullable', 'string', 'max:100']]);

        return response()->json([
            'configured' => $api->configured(),
            'customers' => TicketingCustomer::unlinked()
                ->search($data['q'] ?? null)
                ->orderBy('name')
                ->limit(20)
                ->get(['ticketing_id', 'name', 'phone', 'address', 'lat', 'lng']),
        ]);
    }
}
