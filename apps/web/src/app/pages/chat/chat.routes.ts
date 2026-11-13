import { Routes } from '@angular/router';
import { ChatStore } from './chat-store.service';

/**
 * Chat (`/index/chat`, every signed-in account): the list of conversations
 * and, as a child route, the open one (`/index/chat/{channel id}`). The
 * ChatStore lives as long as the screen: leaving it closes its realtime
 * subscriptions.
 */
export const chatRoutes: Routes = [
  {
    path: '',
    providers: [ChatStore],
    loadComponent: () => import('./chat.component').then((m) => m.ChatComponent),
    children: [
      {
        path: '',
        pathMatch: 'full',
        loadComponent: () => import('./chat-empty/chat-empty.component').then((m) => m.ChatEmptyComponent)
      },
      {
        path: ':channelId',
        loadComponent: () => import('./chat-conversation/chat-conversation.component').then((m) => m.ChatConversationComponent)
      }
    ]
  }
];

export default chatRoutes;
