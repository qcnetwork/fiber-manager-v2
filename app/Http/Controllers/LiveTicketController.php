<?php

namespace App\Http\Controllers;

use App\Services\LiveTickets;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Tickets and gamas in progress in Ticketing, for the "Tiket berjalan" map layer (polled every minute). */
class LiveTicketController extends Controller
{
    public function index(Request $request, LiveTickets $live): JsonResponse
    {
        return response()->json($live->forUser($request->user()));
    }
}
