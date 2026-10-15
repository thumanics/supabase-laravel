<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class HistoryDepositResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id ' => $this->id,
            'ref_dossier' => $this->ref_dossier,
            'affaire' => $this->num_affaire,
            'action' => $this->action,
            'action_details' => $this->action_details,
            'date_depot' => $this->date_depot,
            'updated_at' => $this->updated_at,
        ];
    }
}
