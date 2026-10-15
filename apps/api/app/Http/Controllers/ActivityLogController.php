<?php

namespace App\Http\Controllers;

use App\Http\Resources\ActivityLogCollection;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Spatie\Activitylog\Models\Activity;

class ActivityLogController extends Controller
{
    /**
     * Récupère les logs d'activité et les retourne en JSON.
     * Un utilisateur ne voit que ses propres actions ; un admin voit tout.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function index(Request $request)
    {
        $user = $request->user();
        $query = Activity::query();

        if (! $user || ! $user->hasRole('admin')) {
            $query->where('causer_type', User::class)
                ->where('causer_id', $user?->id);
        }

        if ($request->has(['date_debut', 'date_fin'])) {
            $query->whereBetween('created_at', [
                Carbon::parse($request->date_debut),
                Carbon::parse($request->date_fin),
            ]);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('description', 'like', "%{$search}%")
                    ->orWhere('event', 'like', "%{$search}%")
                    ->orWhere('subject_type', 'like', "%{$search}%")
                    ->orWhere('causer_type', 'like', "%{$search}%");
            });
        }

        $logs = $query->latest()->paginate(10);

        return new ActivityLogCollection($logs);
    }
}
