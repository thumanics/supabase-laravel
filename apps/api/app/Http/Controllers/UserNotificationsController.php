<?php

namespace App\Http\Controllers;

use App\Http\Resources\Collections\NotificationCollection;
use App\Http\Resources\NotificationResource;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class UserNotificationsController extends Controller
{
    /** Largest page GET /api/notifications serves. */
    private const MAX_PER_PAGE = 100;

    /**
     * Query scoped to the notifications that belong to the authenticated user only.
     */
    protected function ownNotifications(User $user): Builder
    {
        return DatabaseNotification::query()
            ->where('notifiable_type', User::class)
            ->where('notifiable_id', $user->id);
    }

    /**
     * Récupère les notifications de l'utilisateur (pour affichage initial ou complet).
     * CECI EST UN ENDPOINT API HTTP, PAS POUR WEBSOCKET.
     */
    public function index(Request $request)
    {
        $user = Auth::user();
        $query = $user->notifications(); // Notifications stockées via le canal 'database'

        if ($request->boolean('unread')) { // Utiliser boolean() pour plus de robustesse
            $query->whereNull('read_at');
        }

        // Bounded: the size comes from the query string.
        $perPage = $request->query('per_page', 10);
        $perPage = is_numeric($perPage) ? min(self::MAX_PER_PAGE, max(1, (int) $perPage)) : 10;

        $notifications = $query->orderBy('created_at', 'desc')
            ->paginate($perPage);

        // Avec une Resource Collection (recommandé pour structurer les réponses API)
        return (new NotificationCollection($notifications))
            ->additional(['meta' => ['unreadnotificationcount' => $user->unreadNotifications()->count()]]);
    }

    /**
     * Marquer des notifications comme lues (uniquement celles de l'utilisateur connecté).
     */
    public function markAsRead(Request $request)
    {
        /** @var User $user */
        $user = $request->user();
        $notificationIds = $request->query('notification_id'); // Récupérer les IDs depuis l'URL

        // Convertir en tableau si c'est une chaîne unique
        $notificationIds = is_string($notificationIds) ? [$notificationIds] : $notificationIds;
        $notificationIds = is_array($notificationIds) ? array_values(array_filter($notificationIds, 'is_string')) : [];

        $query = $this->ownNotifications($user)->whereNull('read_at');

        if (! empty($notificationIds)) {
            $query->whereIn('id', $notificationIds);
        }

        // Sans ID fourni : marquer toutes les notifications non lues DE L'UTILISATEUR comme lues
        $query->update(['read_at' => now()]);

        // Après avoir marqué comme lu, diffuser le nouveau compte
        NotificationService::broadcastUnreadCount($user);

        return response()->json([
            'message' => 'Notifications marquées comme lues.',
            'unreadnotificationcount' => $user->unreadNotifications()->count(),
        ]);
    }

    /**
     * Marquer des notifications de la colonne data qui ont pour contenu notification_type=chat et model_type=0197a78c-929d-72a1-a80d-080f7a8d92b2 de l'utilisateur comme lues.
     */
    public function markAsReadChat(Request $request, $chatId)
    {
        try {
            /** @var User $user */
            $user = $request->user();

            // Récupérer les IDs des notifications avant de les marquer comme lues
            $notificationsToUpdate = $this->ownNotifications($user)
                ->whereNull('read_at')
                ->whereJsonContains('data->notification_type', 'chat')
                ->whereJsonContains('data->model_type', $chatId)
                ->pluck('id')
                ->toArray();

            // Marquer comme lues (toujours dans le périmètre de l'utilisateur)
            if (! empty($notificationsToUpdate)) {
                $this->ownNotifications($user)
                    ->whereIn('id', $notificationsToUpdate)
                    ->update(['read_at' => now()]);
            }

            return $this->getDataNotification($user);
        } catch (\Exception $e) {
            Log::error('Erreur lors de la mise à jour des notifications de chat', [
                'user_id' => $request->user()?->id,
                'chat_id' => $chatId,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la mise à jour des notifications.',
            ], 500);
        }
    }

    public function getDataNotification($user): array
    {
        try {
            // Comptage sécurisé des notifications non lues
            $currentUnreadCount = $this->ownNotifications($user)
                ->whereNull('read_at')
                ->count();

            // Récupération des dernières notifications non lues
            $recentUnread = $this->ownNotifications($user)
                ->whereNull('read_at')
                ->latest()
                ->take(5)
                ->get();

            // Formatage sécurisé des notifications
            $formatted = [];
            if ($recentUnread->isNotEmpty()) {
                try {
                    $formatted = NotificationResource::collection($recentUnread)->toArray(request());
                } catch (\Exception $e) {
                    Log::warning('Erreur lors du formatage des notifications', [
                        'error' => $e->getMessage(),
                    ]);
                    $formatted = [];
                }
            }

            return [
                'unreadnotificationcount' => $currentUnreadCount,
                'recent_unread_list' => $formatted,
            ];
        } catch (\Exception $e) {
            Log::error('Erreur lors de la récupération des notifications', [
                'user_id' => $user->id ?? null,
                'error' => $e->getMessage(),
            ]);

            return [
                'unreadnotificationcount' => 0,
                'recent_unread_list' => [],
                'error' => true,
                'timestamp' => now()->toISOString(),
            ];
        }
    }

    public function listAllReadNotifications()
    {
        $user = Auth::user();

        if (! $user) {
            return response()->json([
                'message' => 'Unauthenticated',
            ], 401);
        }

        $notifications = $user->readNotifications()
            ->orderBy('created_at', 'desc')
            ->paginate(10);

        return (new NotificationCollection($notifications))
            ->additional(['readnotificationcount' => $user->readNotifications()->count()]);
    }

    /**
     * Marquer toutes les notifications reçues par l'utilisateur connecté comme lues.
     */
    public function markReceivedNotificationsAsRead(Request $request)
    {
        /** @var User $user */
        $user = $request->user();

        // Uniquement les notifications dont l'utilisateur connecté EST LE DESTINATAIRE
        $updated = $this->ownNotifications($user)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json([
            'message' => "$updated notifications reçues marquées comme lues",
            'unread_count' => $user->unreadNotifications()->count(),
        ]);
    }
}
