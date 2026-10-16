import { Injectable, NgZone } from '@angular/core';
import Echo from 'laravel-echo';
import { environment } from 'src/environments/environment';
import {
  NotificationResponse,
  Notifications
} from '../interfaces/Notifications';
import {
  BehaviorSubject,
  catchError,
  map,
  Observable,
  of,
  Subject,
  tap,
  throwError
} from 'rxjs';
import { HttpClient } from '@angular/common/http';
import { BackupCompletionNotification } from './BackupService';
import { JobStatus } from '../interfaces/JobStatus';
import { User } from '../interfaces/User';
import { Menu } from '../interfaces/Menu';
interface PresenceUser extends User {
  first_name: string;
}
@Injectable({
  providedIn: 'root'
})
export class WebsocketService {
  private readonly apiUrl = environment.apiUrl;
  private readonly echo: Echo<any>;
  private readonly presenceChannelName = 'presence-online-users';

  private readonly _onlineUsers = new BehaviorSubject<PresenceUser[]>([]);
  readonly onlineUsers$: Observable<PresenceUser[]> = this._onlineUsers.asObservable();
  private _initialLoadDone = false;

  public readonly notificationsSubject = new BehaviorSubject<Notifications[]>([]);
  readonly notificationsSub$ = this.notificationsSubject.asObservable();

  public readonly unreadCountNotificationSubject = new BehaviorSubject<number>(0);
  readonly unreadCountNotification$ = this.unreadCountNotificationSubject.asObservable();

  private readonly _activeJobs = new BehaviorSubject<JobStatus[]>([]);
  readonly activeJobs$: Observable<JobStatus[]> = this._activeJobs.asObservable();

  private readonly _jobFinished = new Subject<JobStatus>();
  readonly jobFinished$ = this._jobFinished.asObservable();

  private readonly _menuUpdated = new Subject<{ menus: Menu[]; action: string }>();
  readonly menuUpdated$ = this._menuUpdated.asObservable();

  private readonly _blockStatusUpdate = new Subject<{ is_blocked: boolean }>();
  readonly blockStatusUpdate$ = this._blockStatusUpdate.asObservable();

  /** Émis à chaque notification reçue en temps réel (canal privé user.{id}). */
  private readonly _newNotification = new Subject<{
    unreadnotificationcount: number;
    recent_unread_list: Notifications[];
  }>();
  readonly newNotification$ = this._newNotification.asObservable();

  /** Utilisateur pour lequel les canaux sont actuellement écoutés. */
  private listenersUserId: number | null = null;

  private readonly STORAGE_KEY = 'resurex_active_jobs';
  private readonly JOB_TIMESTAMP_KEY = 'resurex_jobs_timestamp';
  private readonly JOB_VERIFICATION_DELAY = 3000;
  private readonly JOB_VERIFICATION_TIMEOUT = 10000;
  private readonly MAX_JOB_AGE_MS = 30 * 60 * 1000;

  // Un job actif (queued/executing) dont `updated_at` ne bouge plus pendant ce
  // délai est considéré orphelin : le job s'est terminé côté serveur mais
  // l'event WebSocket terminal n'a pas atteint ce client (ou c'est une entrée
  // localStorage fantôme restaurée). Un vrai job émet une progression
  // régulière, donc 3 min sans update = mort. Sans cette purge,
  // le popup « Document N — En attente 0% » reste affiché indéfiniment.
  private readonly STALE_JOB_MS = 3 * 60 * 1000;
  private readonly PRUNE_INTERVAL_MS = 30 * 1000;
  private pruneTimer: ReturnType<typeof setInterval> | null = null;

  constructor(
    private readonly zone: NgZone,
    private readonly http: HttpClient
  ) {
    const { host, port } = WebsocketService.splitHost(environment.pusher_host);
    this.echo = new Echo({
      broadcaster: 'pusher',
      key: environment.pusher_app_key,
      wsHost: host,
      wsPort: port ?? (environment.production
        ? environment.pusher_port_prod
        : environment.pusher_port_dev),
      // Utilisé quand la page est servie en https (pusher-js bascule en wss).
      wssPort: port ?? environment.pusher_port_prod,
      forceTLS: environment.pusher_force_tls,
      disableStats: true,
      enabledTransports: environment.pusher_force_tls ? ['wss'] : ['ws', 'wss'],
      cluster: environment.cluster,
      authorizer: (channel: any, options: any) => {
        return {
          authorize: (
            socketId: string,
            callback: (error: unknown, authData: unknown) => void
          ) => {
            // Utilise HttpClient pour passer par les interceptors (JwtInterceptor : CSRF + headers + withCredentials)
            this.http
              .post(
                `${environment.apiUrl}/broadcasting/auth`,
                {
                  socket_id: socketId,
                  channel_name: channel.name
                },
                { withCredentials: true }
              )
              .subscribe({
                next: (data) => callback(null, data),
                error: (err) => callback(err, null)
              });
          }
        };
      }
    });
  }

  /**
   * pusher-js construit l'URL `ws://{wsHost}:{wsPort}` : un hôte qui contient
   * déjà le port (« 192.168.1.13:6001 ») donne une URL invalide et la connexion
   * reste « unavailable ». On accepte donc les deux formes.
   */
  private static splitHost(raw: string): { host: string; port?: number } {
    const match = /^(?:wss?:\/\/)?([^/:]+)(?::(\d+))?\/?$/.exec((raw || '').trim());
    if (!match) {
      return { host: raw };
    }
    return { host: match[1], port: match[2] ? Number(match[2]) : undefined };
  }

  /**
   * Abonne l'utilisateur à ses canaux temps réel. authenticate() est appelé à
   * chaque navigation protégée : sans garde, chaque appel empilait un nouveau
   * handler sur les mêmes canaux.
   */
  initListeners(userId: number): void {
    if (this.listenersUserId === userId) {
      return;
    }
    if (this.listenersUserId !== null) {
      this.disconnectListeners(this.listenersUserId);
    }
    this.listenersUserId = userId;

    this.joinOnlineUsersChannel();
    this.restoreJobsFromStorage();
    this.initBlockStatusListener(userId);
    this.listenForJobStatusUpdates(userId);
    this.initMenuUpdates(userId);
    this.listenForUserNotifications(userId);
    this.startJobPruneTimer();
  }

  disconnectListeners(userId: number): void {
    this.echo.leave(this.presenceChannelName);
    this.echo.leave(`App.Models.User.${userId}`);
    this.echo.leave(`user.${userId}`);
    this.echo.leave('menus');
    if (this.listenersUserId === userId) {
      this.listenersUserId = null;
    }
    if (this.pruneTimer !== null) {
      clearInterval(this.pruneTimer);
      this.pruneTimer = null;
    }
  }

  /**
   * Notifications applicatives (diffusées sur private-user.{id} sous le nom
   * « new.user.notification ») : met à jour le compteur et la liste de la
   * cloche, puis prévient les abonnés.
   */
  private listenForUserNotifications(userId: number): void {
    this.echo
      .private(`user.${userId}`)
      .listen(
        '.new.user.notification',
        (data: { unreadnotificationcount?: number; recent_unread_list?: Notifications[] }) => {
          this.zone.run(() => {
            if (!data) {
              return;
            }
            const payload = {
              unreadnotificationcount: Number(data.unreadnotificationcount ?? 0),
              recent_unread_list: data.recent_unread_list ?? []
            };
            this.unreadCountNotificationSubject.next(payload.unreadnotificationcount);
            this.notificationsSubject.next(payload.recent_unread_list);
            this._newNotification.next(payload);
          });
        }
      );
  }

  /**
   * Purge périodique des jobs orphelins. Indispensable car la complétion d'un
   * job est sinon détectée UNIQUEMENT par diff entre deux events WebSocket
   * consécutifs : si l'event terminal n'arrive jamais (job fini côté serveur,
   * broadcast manqué, ou entrée localStorage fantôme), le job resterait
   * « actif » à vie. Ce timer retire déterministiquement les jobs stale même
   * en l'absence de tout nouvel event.
   */
  private startJobPruneTimer(): void {
    if (this.pruneTimer !== null) {
      return;
    }
    this.zone.runOutsideAngular(() => {
      this.pruneTimer = setInterval(() => {
        const current = this._activeJobs.getValue();
        if (current.length === 0) {
          return;
        }
        const pruned = this.pruneStaleJobs(current);
        if (pruned.length !== current.length) {
          this.zone.run(() => {
            this._activeJobs.next(pruned);
            if (pruned.length === 0) {
              this.clearJobsStorage();
            } else {
              this.saveJobsToStorage(pruned);
            }
          });
        }
      }, this.PRUNE_INTERVAL_MS);
    });
  }

  /**
   * Garde uniquement les jobs réellement en cours : statut queued/executing,
   * non terminés/échoués, et dont `updated_at` a bougé dans la fenêtre
   * STALE_JOB_MS. Tout le reste est un orphelin à masquer.
   */
  private pruneStaleJobs(jobs: JobStatus[]): JobStatus[] {
    const now = Date.now();

    return (jobs || []).filter((job) => {
      if (!job) {
        return false;
      }
      if (job.is_finished || job.is_failed) {
        return false;
      }
      if (job.status !== 'queued' && job.status !== 'executing') {
        return false;
      }
      // `updated_at` figé au-delà du seuil → job mort/orphelin.
      const ts = Date.parse(job.updated_at || job.created_at || '');
      if (!isNaN(ts) && now - ts > this.STALE_JOB_MS) {
        return false;
      }

      return true;
    });
  }

  listenPrivateWebsocket<T = unknown>(
    eventName: string,
    channelName: string,
    callback: (data: T) => void
  ) {
    this.echo.private(channelName).listen(eventName, (data: T) => {
      callback(data);
    });
  }

  private initBlockStatusListener(userId: number): void {
    const channelName = `App.Models.User.${userId}`;
    const eventName = '.user.block.status.updated';

    this.echo.private(channelName).listen(eventName, (data: { is_blocked: boolean }) => {
      this.zone.run(() => {
        this._blockStatusUpdate.next(data);
      });
    });
  }

  stopBlockStatusListener(userId: number): void {
    const channelName = `App.Models.User.${userId}`;
    this.echo.leave(channelName);
  }

  markAsRead(notificationIds: any): Observable<any> {
    const url = `${this.apiUrl}/read-notification`;
    const params = new URLSearchParams();

    if (Array.isArray(notificationIds)) {
      notificationIds.forEach((id) => params.append('notification_id[]', id));
    } else {
      params.append('notification_id', notificationIds);
    }

    return this.http.put(`${url}?${params.toString()}`, {}).pipe(
      tap(() => {
        const updatedNotifications = this.notificationsSubject.value.filter(
          (n) => {
            if (Array.isArray(notificationIds)) {
              return !notificationIds.includes(n.id);
            } else {
              return n.id !== notificationIds;
            }
          }
        );

        this.notificationsSubject.next(updatedNotifications);

        const removedCount = Array.isArray(notificationIds)
          ? notificationIds.length
          : 1;
        const newCount = Math.max(
          0,
          this.unreadCountNotificationSubject.value - removedCount
        );
        this.unreadCountNotificationSubject.next(newCount);
      }),
      catchError((error) => {
        console.error('[WebSocket Service] Error marking notification as read:', error);
        return throwError(() => error);
      })
    );
  }

  private joinOnlineUsersChannel(): void {
    if (!this.echo || !this.echo.join) {
      console.error(
        '[WebSocket Service] FATAL: Echo instance or Echo.join method is NOT available in joinOnlineUsersChannel'
      );
      return;
    }
    this.echo
      .join(this.presenceChannelName)
      .subscribed(() => {
        // Successfully subscribed to presence channel
      })
      .here((users: PresenceUser[]) => {
        this.zone.run(() => {
          this._onlineUsers.next(users);
        });
      })
      .joining((user: PresenceUser) => {
        this.zone.run(() => {
          const current = this._onlineUsers.getValue();
          if (!current.find((u) => u.id === user.id))
            this._onlineUsers.next([...current, user]);
        });
      })
      .leaving((user: PresenceUser) => {
        this.zone.run(() => {
          this._onlineUsers.next(
            this._onlineUsers.getValue().filter((u) => u.id !== user.id)
          );
        });
      })
      .error((error: any) => {
        console.error('[WebSocket Service] Presence channel error:', error);
      });
  }

  public isUserOnline(
    userId: string | number | undefined
  ): Observable<boolean> {
    if (userId === undefined || userId === null) {
      return of(false);
    }
    return this.onlineUsers$.pipe(
      map((_onlineUsers) => {
        const isOnline = _onlineUsers.some(
          (_onlineUsers) => String(_onlineUsers.id) === String(userId)
        );
        return isOnline;
      })
    );
  }

  public listenPrivate(
    eventName: string,
    channelName: string,
    callback: (data: any) => void
  ): void {
    this.echo.private(channelName).listen(eventName, (data: any) => {
      callback(data);
    });
  }

  leaveChannel(channelName: string): void {
    this.echo.leave(channelName);
  }

  disconnect(): void {
    this.echo.disconnect();
  }

  public addNotificationToList(notifications: Notifications[]): void {
    this.notificationsSubject.next(notifications);
  }

  get echoInstance() {
    return this.echo;
  }
  get initialLoadDone(): boolean {
    return this._initialLoadDone;
  }
  /**
   * Canal privé (`private-global-backup-status`) : autorisé aux seuls
   * administrateurs par /api/broadcasting/auth (routes/channels.php).
   */
  public listenForBackupCompletion(): Observable<BackupCompletionNotification> {
    const channelName = 'global-backup-status';
    return new Observable<BackupCompletionNotification>((observer) => {
      try {
        this.echo
          .private(channelName)
          .listenToAll((eventName: string, data: any) => {
            this.zone.run(() => {
              observer.next({
                status: data.status as BackupCompletionNotification['status'],
                message: data.message,
                backup_identifier: data.backup_identifier
              });
            });
          })
          // Refused subscription (pusher:subscription_error, e.g. 403 from
          // /api/broadcasting/auth for a non-admin): surface it to the caller
          // instead of leaving the stream silently empty.
          .error((err: unknown) => {
            this.zone.run(() => observer.error(err));
          });
        return () => {
          this.echo.leave(channelName);
        };
      } catch (error) {
        console.error(
          `[WebSocket Service] Error in listenForBackupCompletion for ${channelName}:`,
          error
        );
        observer.error(error);
      }
    });
  }

  loadNotifications(
    page: number,
    unread: boolean = false
  ): Observable<NotificationResponse> {
    const url = `${this.apiUrl}/notifications?page=${page}&unread=${unread}`;
    return this.http.get<NotificationResponse>(url).pipe(
      tap((response) => {
        this.unreadCountNotificationSubject.next(
          response.meta.unreadnotificationcount
        );
        this._initialLoadDone = true;
      })
    );
  }

  private listenForJobStatusUpdates(userId: number): void {
    const channelName = `App.Models.User.${userId}`;
    const eventName = 'user-jobs.status-updated';

    this.echo
      .private(channelName)
      .listen(`.${eventName}`, (event: { active_jobs: JobStatus[] }) => {
        this.zone.run(() => {
          const previousJobs = this._activeJobs.getValue();
          const newActiveJobs: JobStatus[] = event.active_jobs || [];

          previousJobs.forEach((prevJob) => {
            const isStillActive = newActiveJobs.some(
              (newJob) => newJob.id === prevJob.id
            );

            if (
              !isStillActive &&
              (prevJob.status === 'executing' || prevJob.status === 'queued')
            ) {
              this._jobFinished.next({ ...prevJob, status: 'finished' });
            }
          });

          const filteredActiveJobs = this.pruneStaleJobs(newActiveJobs).sort(
            (a, b) =>
              new Date(b.created_at || '').getTime() -
              new Date(a.created_at || '').getTime()
          );

          this._activeJobs.next(filteredActiveJobs);

          if (filteredActiveJobs.length === 0) {
            this.clearJobsStorage();
          } else {
            this.saveJobsToStorage(filteredActiveJobs);
          }
        });
      });
  }

  private saveJobsToStorage(jobs: JobStatus[]): void {
    try {
      const timestamp = Date.now();
      localStorage.setItem(this.STORAGE_KEY, JSON.stringify(jobs));
      localStorage.setItem(this.JOB_TIMESTAMP_KEY, timestamp.toString());
    } catch (error) {
      console.error('[WebSocket Service] Error saving jobs to localStorage:', error);
    }
  }

  private restoreJobsFromStorage(): void {
    try {
      const storedJobs = localStorage.getItem(this.STORAGE_KEY);
      const storedTimestamp = localStorage.getItem(this.JOB_TIMESTAMP_KEY);

      if (!storedJobs || !storedTimestamp) {
        return;
      }

      const timestamp = parseInt(storedTimestamp);
      const now = Date.now();

      if (now - timestamp > this.MAX_JOB_AGE_MS) {
        this.clearJobsStorage();
        return;
      }

      const jobs: JobStatus[] = JSON.parse(storedJobs);

      // Ne restaure que les jobs réellement en cours (pas les orphelins stale
      // d'une session précédente — sinon le popup « En attente » revient à
      // chaque rechargement alors que le travail est terminé).
      const activeJobs = this.pruneStaleJobs(jobs);

      if (activeJobs.length > 0) {
        this._activeJobs.next(activeJobs);

        setTimeout(() => {
          this.verifyStoredJobs();
        }, this.JOB_VERIFICATION_DELAY);
      } else {
        this.clearJobsStorage();
      }
    } catch (error) {
      this.clearJobsStorage();
    }
  }

  private verifyStoredJobs(): void {
    const currentJobs = this._activeJobs.getValue();

    if (currentJobs.length === 0) return;

    setTimeout(() => {
      const timestamp = localStorage.getItem(this.JOB_TIMESTAMP_KEY);
      if (!timestamp) return;

      const storedTime = parseInt(timestamp);
      const now = Date.now();

      if (now - storedTime > this.JOB_VERIFICATION_TIMEOUT) {
        this._activeJobs.next([]);
        this.clearJobsStorage();
      }
    }, this.JOB_VERIFICATION_TIMEOUT);
  }

  private clearJobsStorage(): void {
    try {
      localStorage.removeItem(this.STORAGE_KEY);
      localStorage.removeItem(this.JOB_TIMESTAMP_KEY);
    } catch (error) {
      console.error('[WebSocket Service] Error clearing jobs storage:', error);
    }
  }

  public clearJobsCache(): void {
    this.clearJobsStorage();
    this._activeJobs.next([]);
  }

  /** Canal privé (`private-menus`) : tout compte vérifié, voir routes/channels.php. */
  private initMenuUpdates(userId: number): void {
    const channelName = 'menus';
    const eventName = 'menus.updated';

    this.echo
      .private(channelName)
      .listen(
        `.${eventName}`,
        (event: {
          menus: Menu[];
          action: string;
          exclude_user_id: number;
          timestamp: string;
        }) => {
          this.zone.run(() => {
            if (userId && event.exclude_user_id === userId) {
              return;
            }

            this._menuUpdated.next({
              menus: event.menus || [],
              action: event.action || 'updated'
            });
          });
        }
      );
  }

  public listenForMenuUpdates(): Observable<{ menus: Menu[]; action: string }> {
    return this.menuUpdated$;
  }
}