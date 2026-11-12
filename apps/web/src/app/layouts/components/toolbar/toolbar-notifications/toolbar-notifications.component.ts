import {
  ChangeDetectionStrategy,
  ChangeDetectorRef,
  Component,
  ElementRef,
  OnInit,
  inject,
  input,
  viewChild
} from '@angular/core';
import { VexPopoverService } from '@vex/components/vex-popover/vex-popover.service';
import { ToolbarNotificationsDropdownComponent } from './toolbar-notifications-dropdown/toolbar-notifications-dropdown.component';
import { MatIconModule } from '@angular/material/icon';
import { MatButtonModule } from '@angular/material/button';
import { Observable, of } from 'rxjs';
import { WebsocketService } from 'src/app/services/websocket.service';
import { DynamicIslandComponent } from './dynamic-island/dynamic-island.component';

@Component({
  selector: 'vex-toolbar-notifications',
  templateUrl: './toolbar-notifications.component.html',
  styleUrls: ['./toolbar-notifications.component.scss'],
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MatButtonModule, MatIconModule, DynamicIslandComponent]
})
export class ToolbarNotificationsComponent implements OnInit {
  private popover = inject(VexPopoverService);
  private cd = inject(ChangeDetectorRef);
  private webservice = inject(WebsocketService);

  readonly originRef = viewChild('originRef', { read: ElementRef });

  dropdownOpen: boolean = false;
  readonly unreadnotificationcount$ = input<Observable<number>>(of(0));

  ngOnInit() {}

  showPopover() {
    this.dropdownOpen = true;
    this.cd.markForCheck();

    const originRef = this.originRef();
    if (!originRef) {
      throw new Error('originRef undefined!');
    }

    // The host element has no size (the pill is position: fixed): anchor the
    // list to the pill itself, centred right under it.
    const island = (originRef.nativeElement as HTMLElement).querySelector<HTMLElement>('#island');

    const popoverRef = this.popover.open({
      content: ToolbarNotificationsDropdownComponent,
      origin: island ? new ElementRef(island) : originRef,
      offsetY: 8,
      position: [
        {
          originX: 'center',
          originY: 'bottom',
          overlayX: 'center',
          overlayY: 'top'
        },
        {
          originX: 'end',
          originY: 'bottom',
          overlayX: 'end',
          overlayY: 'top'
        }
      ]
    });

    popoverRef.afterClosed$.subscribe(() => {
      this.dropdownOpen = false;
      this.cd.markForCheck();
    });
  }
}
