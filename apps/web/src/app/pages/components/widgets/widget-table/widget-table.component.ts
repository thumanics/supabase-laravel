import {
  AfterViewInit,
  Component,
  OnChanges,
  OnInit,
  SimpleChanges,
  ChangeDetectionStrategy,
  input,
  viewChild
} from '@angular/core';
import { MatTableDataSource, MatTableModule } from '@angular/material/table';
import { MatPaginator, MatPaginatorModule } from '@angular/material/paginator';
import { MatSort, MatSortModule } from '@angular/material/sort';
import { TableColumn } from '@vex/interfaces/table-column.interface';
import { MatTooltipModule } from '@angular/material/tooltip';
import { NgClass } from '@angular/common';
import { MatIconModule } from '@angular/material/icon';
import { MatButtonModule } from '@angular/material/button';
import { fadeInUp400ms } from '@vex/animations/fade-in-up.animation';
import { stagger40ms } from '@vex/animations/stagger.animation';
import { TranslateModule } from '@ngx-translate/core';
import { SharedModule } from 'src/app/shared/shared.module';

@Component({
  selector: 'vex-widget-table',
  templateUrl: './widget-table.component.html',
  animations: [fadeInUp400ms, stagger40ms],
  changeDetection: ChangeDetectionStrategy.Eager,
  imports: [
    MatButtonModule,
    MatIconModule,
    MatTableModule,
    MatSortModule,
    NgClass,
    MatTooltipModule,
    MatPaginatorModule,
    SharedModule,
    TranslateModule
  ]
})
export class WidgetTableComponent<T>
  implements OnInit, OnChanges, AfterViewInit
{
  readonly data = input.required<T[]>();
  readonly columns = input.required<TableColumn<T>[]>();
  readonly pageSize = input(6);

  visibleColumns!: Array<keyof T | string>;
  dataSource = new MatTableDataSource<T>();

  readonly paginator = viewChild(MatPaginator);
  readonly sort = viewChild(MatSort);

  constructor() {}

  ngOnInit() {}

  ngOnChanges(changes: SimpleChanges): void {
    if (changes['columns']) {
      this.visibleColumns = this.columns().map((column) => column.property);
    }

    if (changes['data']) {
      this.dataSource.data = this.data();
    }
  }

  ngAfterViewInit() {
    const paginator = this.paginator();
    if (paginator) {
      this.dataSource.paginator = paginator;
    }

    const sort = this.sort();
    if (sort) {
      this.dataSource.sort = sort;
    }
  }
}
