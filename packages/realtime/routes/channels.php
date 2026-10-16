<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Broadcast;
use SupabaseLaravel\Realtime\Channels\RoomChannel;
use SupabaseLaravel\Realtime\Channels\TableChannel;
use SupabaseLaravel\Realtime\Channels\UserChannel;

/*
| Channels of the realtime package, authorised through the application's
| single /broadcasting/auth endpoint (and its middleware). The most specific
| patterns come first: `realtime.{table}` would otherwise never be reached
| for... nothing, since {x} does not match a dot, but order keeps it obvious.
|
|   private-realtime.user.{id}      the user's own changes (row visibility)
|   presence-realtime.room.{room}   presence + messages between clients
|   private-realtime.{table}        changes of a table (table visibility),
|                                   or the subscription of a row-level table
*/
Broadcast::channel((string) config('realtime.channels.user', 'realtime.user.{id}'), UserChannel::class);
Broadcast::channel((string) config('realtime.channels.room', 'realtime.room.{room}'), RoomChannel::class);
Broadcast::channel((string) config('realtime.channels.table', 'realtime.{table}'), TableChannel::class);
