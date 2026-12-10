<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

/** A file (photo, registration card, licence...) attached to a vehicle, driver or guarantor. */
class FleetDocument extends Model
{
    use BelongsToBusiness;

    public const OWNER_TYPES = ['vehicle', 'driver', 'guarantor'];

    public const KINDS_FOR = [
        'vehicle' => ['photo', 'registration_card', 'insurance', 'other'],
        'driver' => ['licence', 'national_id', 'photo', 'other'],
        'guarantor' => ['licence', 'national_id', 'photo', 'other'],
    ];

    protected $fillable = ['owner_type', 'owner_id', 'kind', 'original_name', 'mime', 'size_bytes', 'path', 'uploaded_by'];

    protected function casts(): array
    {
        return ['size_bytes' => 'integer'];
    }
}
