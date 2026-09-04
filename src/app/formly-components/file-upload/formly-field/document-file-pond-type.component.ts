import {
  Component,
  ViewChild,
  inject,
  ChangeDetectorRef,
  OnInit,
  ChangeDetectionStrategy
} from '@angular/core';
import { FieldType, FieldTypeConfig } from '@ngx-formly/core';
import { FilePondComponent, FilePondModule } from 'ngx-filepond';
import { FilePondOptions } from 'filepond';
import FilePondPluginImageExifOrientation from 'filepond-plugin-image-exif-orientation';
import * as FilePond from 'filepond';
import FilePondPluginFileValidateType from 'filepond-plugin-file-validate-type';
import FilePondPluginImagePreview from 'filepond-plugin-image-preview';
import { FilepondOptionsConfig } from 'src/app/interfaces/FilepondOptionsConfig';
import { TranslateModule, TranslateService } from '@ngx-translate/core';
import { MatSnackBar, MatSnackBarModule } from '@angular/material/snack-bar';
import { NgFor, NgForOf } from '@angular/common';
import { MatIconModule } from '@angular/material/icon';
import { Utils } from 'src/app/classes/Utils';
import { environment } from 'src/environments/environment';

FilePond.registerPlugin(
  FilePondPluginFileValidateType,
  FilePondPluginImagePreview,
  FilePondPluginImageExifOrientation
);
@Component({
  selector: 'vex-document-file-pond-type',
  standalone: true,
  imports: [
    FilePondModule,
    TranslateModule,
    MatSnackBarModule,
    NgForOf,
    NgFor,
    MatIconModule
  ],
  templateUrl: './document-file-pond-type.component.html',
  changeDetection: ChangeDetectionStrategy.OnPush
})
export class DocumentFilePondTypeComponent
  extends FieldType<FieldTypeConfig>
  implements OnInit
{
  @ViewChild('pond') pondComponent?: FilePondComponent;
  private cd = inject(ChangeDetectorRef);

  pondFiles: File[] = [];
  pondOptionsConfig: FilePondOptions = FilepondOptionsConfig;
  // Harmonisé avec la config globale (environment.max_file_size, en bytes)
  maxTotalSize: number = environment.max_file_size;
  fileFields: any[] = []; // Ajouté pour le *ngFor

  constructor(
    private readonly translate: TranslateService,
    private readonly snackbar: MatSnackBar
  ) {
    super();
    this.fileFields = [
      {
        key: 'documentAttachment' // Clé correspondant au champ dans le formulaire
      }
    ];
  }

  ngOnInit() {
    this.getTranslation();
  }

  selectedFiles!: { [key: string]: any[] };

  formatFileSize(octets: number) {
    return Utils.formatFileSize(octets);
  }

  getTotalFileSize(inputId: string): number {
    return this.pondFiles.reduce((total, file) => total + file.size, 0);
  }

  getPondOptionsForField(field: {
    key: string;
    label: string;
  }): FilePondOptions {
    const pondOptions: FilePondOptions = {
      ...this.pondOptionsConfig,
      credits: false,
      allowReorder: true,
      allowReplace: false,
      allowMultiple: true, // Changed to false for single document upload
      allowImagePreview: true,
      imagePreviewHeight: 170
    };
    return pondOptions;
  }

  getTranslation() {
    this.translate
      .get('global.filepond.label_idle')
      .subscribe((translatedLabel) => {
        this.pondOptionsConfig = {
          ...this.pondOptionsConfig,
          labelIdle: translatedLabel
        };
        this.cd.detectChanges();
      });
  }

  onAddFile(event: any): void {
    if (event.error) {
      console.error('Filepond error:', event.error);
      this.formControl.setValue([]);
      this.pondFiles = [];
      return;
    }

    const file = event.file.file;
    const existingFileIndex = this.pondFiles.findIndex(
      (f) => f.name === file.name && f.size === file.size
    );

    if (existingFileIndex !== -1) {
      // Si le fichier existe déjà, on le supprime de FilePond
      // Récupérer tous les fichiers de FilePond
      const pondFiles = this.pondComponent?.['pond']?.getFiles();

      if (pondFiles) {
        // Trouver le fichier qui vient d'être ajouté (le dernier)
        const fileToRemove = pondFiles.find(
          (pondFile: any) => pondFile.file === file
        );

        if (fileToRemove) {
          // Supprimer le fichier de FilePond
          this.pondComponent?.['pond']?.removeFile(fileToRemove.id);
        }
      }

      // Optionnel : afficher un message discret pour informer l'utilisateur
      this.showMessage(
        `Le fichier "${file.name}" existe déjà et n'a pas été ajouté.`
      );
      return;
    }

    // Si le fichier n'existe pas, on l'ajoute normalement
    if (this.props?.['multiple']) {
      this.pondFiles.push(file);
      this.formControl.setValue(this.pondFiles);
    } else {
      this.pondFiles = [file];
      this.formControl.setValue([file]);
    }
  }

  onRemoveFile(event: any): void {
    const fileToRemove = event.file.file;
    this.pondFiles = this.pondFiles.filter((f) => f !== fileToRemove);
    this.formControl.setValue(this.pondFiles);
    this.cd.detectChanges();
  }

  showMessage(params: string | undefined) {
    if (params) {
      this.snackbar.open(params, 'Fermer', { duration: 5000 });
    }
  }
}
