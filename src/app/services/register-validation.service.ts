import { Injectable } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { Observable } from 'rxjs';
import { environment } from 'src/environments/environment';

export interface ValidationResponse {
  statut: boolean;
  first_name?: string[];
  last_name?: string[];
  gender?: string[];
  adresse?: string[];
  coordonee_courriel?: string[];
  coordonee_courriel_confirmation?: string[];
  coordonee_telephone?: string[];
  complement_commentaire?: string[];
}

@Injectable({
  providedIn: 'root'
})
export class RegisterValidationService {
  private apiUrl = environment.apiUrl;

  constructor(private http: HttpClient) {}

  /**
   * Valide l'étape Identité (Step 1)
   * @param data - Données d'identité (first_name, last_name, gender)
   */
  validateIdentity(data: {
    first_name: string;
    last_name: string;
    gender: string;
  }): Observable<ValidationResponse> {
    return this.http.post<ValidationResponse>(
      `${this.apiUrl}/identify-validate`,
      data
    );
  }

  /**
   * Valide l'étape Coordonnées (Step 2)
   * @param data - Données de contact (adresse, email, téléphone)
   */
  validateContact(data: {
    adresse: string;
    coordonee_courriel: string;
    coordonee_courriel_confirmation: string;
    coordonee_telephone: string;
  }): Observable<ValidationResponse> {
    return this.http.post<ValidationResponse>(
      `${this.apiUrl}/contact-validate`,
      data
    );
  }

  /**
   * Valide l'étape Commentaire (Step 3)
   * @param data - Données de commentaire
   */
  validateComment(data: {
    complement_commentaire?: string;
  }): Observable<ValidationResponse> {
    return this.http.post<ValidationResponse>(
      `${this.apiUrl}/comment-validate`,
      data
    );
  }
}
