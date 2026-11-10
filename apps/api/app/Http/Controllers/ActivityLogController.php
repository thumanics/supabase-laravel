<?php

namespace App\Http\Controllers;

use App\Http\Requests\ListActivityLogsRequest;
use App\Http\Resources\ActivityLogCollection;
use App\Models\User;
use Carbon\Carbon;
use Spatie\Activitylog\Models\Activity;

class ActivityLogController extends Controller
{
    /**
     * Récupère les logs d'activité et les retourne en JSON.
     * Un utilisateur ne voit que ses propres actions ; un admin voit tout
     * et peut filtrer par auteur (`causer_id`).
     */
    public function index(ListActivityLogsRequest $request): ActivityLogCollection
    {
        $user = $request->user();
        $query = Activity::query();

        if (! $user || ! $user->hasRole('admin')) {
            $query->where('causer_type', User::class)
                ->where('causer_id', $user?->id);
        } elseif ($request->filled('causer_id')) {
            $query->where('causer_type', User::class)
                ->where('causer_id', (int) $request->validated('causer_id'));
        }

        if ($request->filled('date_debut') && $request->filled('date_fin')) {
            $query->whereBetween('created_at', [
                Carbon::parse($request->validated('date_debut')),
                Carbon::parse($request->validated('date_fin')),
            ]);
        }

        if ($request->filled('event')) {
            $query->where('event', (string) $request->validated('event'));
        }

        if ($request->filled('search')) {
            $search = (string) $request->validated('search');
            $query->where(function ($q) use ($search) {
                $q->where('description', 'like', "%{$search}%")
                    ->orWhere('event', 'like', "%{$search}%")
                    ->orWhere('subject_type', 'like', "%{$search}%")
                    ->orWhere('causer_type', 'like', "%{$search}%");
            });
        }

        return new ActivityLogCollection($query->latest()->paginate($request->perPage()));
    }
}
