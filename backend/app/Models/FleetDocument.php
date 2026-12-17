<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

/** A file (photo, registration card, licence, signed contract...) attached to a vehicle, driver, guarantor or rental agreement. */
class FleetDocument extends Model
{
    use BelongsToBusiness;

    public const OWNER_TYPES = ['vehicle', 'driver', 'guarantor', 'agreement', 'contract'];

    public const KINDS_FOR = [
        'vehicle' => ['photo', 'registration_card', 'insurance', 'other'],
        'driver' => ['licence', 'national_id', 'photo', 'other'],
        'guarantor' => ['licence', 'national_id', 'photo', 'other'],
        'agreement' => ['signed_contract', 'other'],
        'contract' => ['signed_contract', 'other'],
    ];

    protected $fillable = ['owner_type', 'owner_id', 'kind', 'original_name', 'mime', 'size_bytes', 'path', 'uploaded_by'];

    protected function casts(): array
    {
        return ['size_bytes' => 'integer'];
    }
}
